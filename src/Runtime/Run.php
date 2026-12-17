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
    private ?float $cancelledAt = null;
    private ?array $terminal = null;
    private ?string $watcher = null;
    private ?string $pending = null;
    private bool $hasOutput = false;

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
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'w']],
            $this->pipes, $session->cwd,
        );
        if (!is_resource($this->process)) {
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
            'deepseekKeychain' => $options->deepseekKeychain,
            'maxTurns' => $options->maxTurns, 'mode' => $session->mode,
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
        $this->incoming .= stream_get_contents($this->pipes[3], 262144);
        $offset = 0;
        while (($end = strpos($this->incoming, "\n", $offset)) !== false) {
            $event = json_decode(substr($this->incoming, $offset, $end - $offset), true, 512, JSON_THROW_ON_ERROR);
            $offset = $end + 1;
            if ($this->cancelledAt !== null) {
                continue;
            }
            if ($event['type'] === 'snapshot') {
                $this->session->snapshot = $event['data'];
                continue;
            }
            if (in_array($event['type'], ['result', 'error'], true)) {
                $this->terminal = $event;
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
        if ($this->cancelledAt !== null && microtime(true) - $this->cancelledAt > 0.8) {
            $this->kill($status);
        } elseif ($status['running'] || !feof($this->pipes[3])) {
            return;
        }
        $this->finish();
    }

    private function deliver(array $event): void
    {
        $this->session->record($event);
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
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        $status = proc_close($this->process);
        $event = $this->cancelledAt !== null
            ? ['type' => 'cancelled']
            : ($this->terminal ?? ['type' => 'error', 'text' => "PHP worker exited without a reply ($status)."]);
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
