<?php

declare(strict_types=1);

namespace HaoCodeCli\Runtime;

use Revolt\EventLoop;

/** Drive the blocking SDK in a child so the terminal and ACP remain responsive. */
final class Run
{
    private $process;
    private $lock;
    private array $pipes = [];
    private string $outgoing = '';
    private string $incoming = '';
    private string $stderr = '';
    private ?float $cancelledAt = null;
    private ?float $exitedAt = null;
    private ?int $exitCode = null;
    private float $lastSavedAt = 0.0;
    private ?array $terminal = null;
    private ?string $watcher = null;
    private ?string $pending = null;
    private bool $hasOutput = false;
    private const STDERR_MAX_BYTES = 8192;
    private const SAVE_INTERVAL_SECONDS = 2.0;

    /** @param \Closure(array):void $receive */
    public function __construct(
        private readonly Session $session,
        string $prompt,
        private readonly \Closure $receive,
        array $images = [],
    ) {
        $this->lock = $session->sideContext === null ? $session->lock() : null;
        $options = $session->options;
        $this->process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/../../bin/worker.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'w']],
            $this->pipes, $session->cwd,
        );
        if (!is_resource($this->process)) {
            if ($this->lock) {
                fclose($this->lock);
                $this->lock = null;
            }
            throw new \RuntimeException('Unable to start the PHP worker.');
        }
        foreach ($this->pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $connection = $options->connection($session->model);
        $this->send([
            'cwd' => $session->cwd, 'sdkId' => $session->sdkId, 'prompt' => $session->prompt($prompt), 'images' => $images,
            'snapshot' => $session->snapshot,
            'provider' => $connection['provider'], 'model' => $session->model,
            'baseUrl' => $connection['base_url'],
            'apiKeyEnv' => $connection['api_key_env'],
            'contextWindow' => $connection['context_window'],
            'maxTokens' => $connection['max_tokens'],
            'modelThinking' => $connection['thinking'],
            'thinking' => $session->thinking,
            'systemPrompt' => $session->systemPrompt,
            'mcpServers' => $session->mcpServers,
            'deepseekKeychain' => $options->deepseekKeychain,
            'maxTurns' => $options->maxTurns,
            'explicitMaxTurns' => $options->explicitMaxTurns,
            'mode' => $session->mode,
        ]);
        $this->watcher = EventLoop::repeat(0.016, $this->pump(...));
        $this->deliver(['type' => 'user', 'text' => $prompt.($images ? "\n[".count($images).' image(s)]' : '')]);
    }

    public function steer(string $text): void
    {
        $this->send(['op' => 'steer', 'text' => $text]);
    }

    public function decide(string $id, bool $approve): void
    {
        if ($id === $this->pending && $this->cancelledAt === null) {
            $this->pending = null;
            $this->send(['op' => 'decision', 'id' => $id, 'value' => $approve ? 'approve' : 'reject']);
        }
    }

    public function cancel(): void
    {
        if ($this->cancelledAt !== null || !$this->watcher) {
            return;
        }
        $this->cancelledAt = microtime(true);
        $this->send(['op' => 'cancel']);
        if (function_exists('pcntl_async_signals') && defined('SIGUSR1')) {
            @proc_terminate($this->process, SIGUSR1);
        }
    }

    private function send(array $command): void
    {
        $this->outgoing .= json_encode($command, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)."\n";
    }

    private function pump(): void
    {
        if ($this->outgoing !== '') {
            $bytes = @fwrite($this->pipes[0], $this->outgoing);
            $this->outgoing = $bytes === false ? '' : substr($this->outgoing, $bytes);
        }
        $this->drainStderr();
        $readBytes = 0;
        while ($readBytes < 4_194_304 && is_resource($this->pipes[3])) {
            $chunk = @fread($this->pipes[3], 262144);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $this->incoming .= $chunk;
            $readBytes += strlen($chunk);
        }
        $offset = 0;
        while (($end = strpos($this->incoming, "\n", $offset)) !== false) {
            try {
                $event = json_decode(substr($this->incoming, $offset, $end - $offset), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                $this->terminal = ['type' => 'error', 'text' => 'Malformed worker event: '.$e->getMessage()];
                $this->kill(proc_get_status($this->process));
                $this->finish();
                return;
            }
            $offset = $end + 1;
            if (!is_array($event) || !isset($event['type'])) {
                continue;
            }
            if (in_array($event['type'], ['result', 'error'], true)) {
                $this->terminal = $event;
                continue;
            }
            if ($this->cancelledAt !== null) {
                continue;
            }
            if ($event['type'] === 'snapshot') {
                $this->session->snapshot = $event['data'];
                continue;
            }
            if ($event['type'] === 'approval') {
                $this->pending = $event['id'];
            }
            if (in_array($event['type'], ['text', 'tool_start', 'approval'], true)) {
                $this->hasOutput = true;
            }
            $this->deliver($event);
        }
        $this->incoming = substr($this->incoming, $offset);
        $status = proc_get_status($this->process);
        if (!$status['running'] && $this->exitedAt === null) {
            $this->exitedAt = microtime(true);
            $this->exitCode = !empty($status['signaled'])
                ? 128 + (int) ($status['termsig'] ?? 0)
                : (int) ($status['exitcode'] ?? -1);
        }
        if ($this->cancelledAt !== null && microtime(true) - $this->cancelledAt > 0.8) {
            $this->kill($status);
        } elseif ($status['running']) {
            return;
        } elseif (!feof($this->pipes[3]) && $readBytes > 0) {
            return;
        } elseif (!feof($this->pipes[3]) && $this->terminal === null && $this->exitedAt !== null && microtime(true) - $this->exitedAt < 0.1) {
            return;
        }
        $this->finish();
    }

    private function drainStderr(): void
    {
        if (!isset($this->pipes[2]) || !is_resource($this->pipes[2])) {
            return;
        }
        while (true) {
            $chunk = @fread($this->pipes[2], 8192);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $this->stderr .= $chunk;
            if (strlen($this->stderr) > self::STDERR_MAX_BYTES) {
                $this->stderr = substr($this->stderr, -self::STDERR_MAX_BYTES);
            }
        }
    }

    private function sanitizeStderr(string $stderr): string
    {
        $stderr = trim($stderr);
        if ($stderr === '') {
            return '';
        }
        $keyName = $this->session->options->keyName($this->session->model);
        foreach ([$keyName, 'DEEPSEEK_API_KEY', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY'] as $var) {
            $secret = getenv($var);
            if (is_string($secret) && $secret !== '') {
                $stderr = str_replace($secret, '[redacted]', $stderr);
            }
        }
        $stderr = (string) preg_replace('#\bBearer\s+[A-Za-z0-9._~+/-]+=*#i', 'Bearer [redacted]', $stderr);
        $stderr = (string) preg_replace('~\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}(?:\.[A-Za-z0-9_-]+)?\b~', '[redacted]', $stderr);
        $stderr = (string) preg_replace('~\b(?:sk|cr)[-_][A-Za-z0-9_-]{12,}\b~', '[redacted]', $stderr);

        return mb_strimwidth($stderr, 0, 1500, '…');
    }

    private function deliver(array $event): void
    {
        $this->session->record($event);
        if ($this->lock !== null
            && ($this->session->sdkId !== null || $this->session->snapshot !== null)
            && in_array($event['type'], ['session', 'tool_result', 'text'], true)
            && ($event['type'] === 'session' || microtime(true) - $this->lastSavedAt >= self::SAVE_INTERVAL_SECONDS)) {
            try {
                $this->session->save();
                $this->lastSavedAt = microtime(true);
            } catch (\Throwable) {
                // Authoritative save happens in finish().
            }
        }
        ($this->receive)($event);
    }

    private function kill(array $status): void
    {
        if (!$status['running']) {
            return;
        }
        // Only kill a group created by the worker itself.
        $pid = $status['pid'];
        if (function_exists('posix_getpgid') && function_exists('posix_kill') && posix_getpgid($pid) === $pid) {
            @posix_kill(-$pid, 9);
        } else {
            @proc_terminate($this->process, 9);
        }
    }

    public function close(): void
    {
        if ($this->watcher !== null) {
            $this->cancelledAt = microtime(true);
            $this->kill(proc_get_status($this->process));
            $this->finish();
        }
    }

    private function finish(): void
    {
        EventLoop::cancel($this->watcher);
        $this->watcher = null;
        $this->drainStderr();
        $finalStatus = proc_get_status($this->process);
        if (!$finalStatus['running'] && $this->exitCode === null) {
            $this->exitCode = !empty($finalStatus['signaled'])
                ? 128 + (int) ($finalStatus['termsig'] ?? 0)
                : (int) ($finalStatus['exitcode'] ?? -1);
        }
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $closed = proc_close($this->process);
        $status = ($this->exitCode !== null && $this->exitCode >= 0) ? $this->exitCode : $closed;
        if ($this->terminal !== null) {
            $event = $this->terminal;
        } elseif ($this->cancelledAt !== null) {
            $event = ['type' => 'cancelled'];
        } else {
            $detail = $this->sanitizeStderr($this->stderr);
            $event = [
                'type' => 'error',
                'text' => "PHP worker exited without a reply ($status).".($detail !== '' ? "\n".$detail : ''),
            ];
        }
        // A failed first request can leave an SDK history containing only the prompt.
        if ($event['type'] === 'error' && $this->session->updated === '' && $this->session->snapshot === null && !$this->hasOutput) {
            $this->session->sdkId = null;
            $this->session->history = [];
            $this->session->title = '';
        } else {
            $this->session->record($event);
        }
        try {
            if ($this->lock) {
                $this->session->save();
            }
        } catch (\Throwable $error) {
            $event = ['type' => 'error', 'text' => $error->getMessage()];
        } finally {
            if ($this->lock) {
                fclose($this->lock);
            }
        }
        ($this->receive)($event);
    }
}
