<?php

declare(strict_types=1);

namespace HaoCodeCli\Acp;

use HaoCodeCli\Options;
use HaoCodeCli\Runtime\Run;
use HaoCodeCli\Runtime\Session;
use HaoCodeCli\Runtime\StreamWriter;
use Revolt\EventLoop;

/** Line-delimited JSON-RPC. A pending prompt never blocks cancel or permission replies. */
final class Server
{
    private const MAX_LINE_BYTES = 33_554_432;
    private bool $initialized = false;
    private string $buffer = '';
    private bool $closing = false;
    /** @var array<string, Session> */
    private array $sessions = [];
    /** @var array<string, Run> */
    private array $runs = [];
    private array $permissions = [];
    private array $activeTools = [];
    /** @var array<string, array{mode?: string, model?: string, thinking?: string}> */
    private array $pendingConfig = [];
    /** @var array<string, true> */
    private array $initialConfig = [];

    private const COMMANDS = [
        'doctor' => 'Check the model environment offline without showing credentials',
        'goal' => 'Keep working toward a goal, re-checking while tools make progress',
        'context' => 'Show token usage for the previous turn',
        'model' => 'Show the selected model',
        'permission' => 'Show the current permission mode',
        'review' => 'Review the current workspace changes',
    ];

    public function __construct(private readonly Options $options) {}

    public function serve(): int
    {
        ini_set('display_errors', 'stderr');
        stream_set_blocking(STDIN, false);
        $watcher = EventLoop::onReadable(STDIN, function (string $watcher): void {
            $bytes = fread(STDIN, 65536);
            if ($bytes === false || ($bytes === '' && feof(STDIN))) {
                EventLoop::cancel($watcher);
                $this->shutdown();
                return;
            }
            $this->buffer .= $bytes;
            while (($end = strpos($this->buffer, "\n")) !== false) {
                $line = substr($this->buffer, 0, $end);
                $this->buffer = substr($this->buffer, $end + 1);
                if (trim($line) !== '') {
                    $this->line($line);
                }
            }
            if (strlen($this->buffer) > self::MAX_LINE_BYTES) {
                $this->error(null, -32600, 'Message too large.');
                EventLoop::cancel($watcher);
                $this->shutdown();
            }
        });
        if (function_exists('pcntl_signal')) {
            foreach ([SIGTERM, SIGINT] as $signal) {
                EventLoop::unreference(EventLoop::onSignal($signal, function () use ($watcher): void {
                    EventLoop::cancel($watcher);
                    $this->shutdown();
                }));
            }
        }
        try {
            EventLoop::run();
        } finally {
            $this->shutdown();
        }
        return 0;
    }

    private function shutdown(): void
    {
        $this->closing = true;
        foreach ($this->runs as $run) {
            $run->close();
        }
    }

    private function line(string $line): void
    {
        try {
            $rpc = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->error(null, -32700, 'Parse error');
            return;
        }
        $id = $rpc['id'] ?? null;
        if (($rpc['jsonrpc'] ?? null) !== '2.0' || ($id !== null && !is_string($id) && !is_int($id))) {
            $this->error(null, -32600, 'Invalid JSON-RPC request.');
            return;
        }
        if (!isset($rpc['method'])) {
            if ($id !== null && isset($this->permissions[$id])) {
                [$sid, $action] = $this->permissions[$id];
                unset($this->permissions[$id]);
                $outcome = $rpc['result']['outcome'] ?? null;
                $allow = ($outcome['outcome'] ?? '') === 'selected' && ($outcome['optionId'] ?? '') === 'allow_once';
                if (isset($this->runs[$sid])) {
                    $this->runs[$sid]->decide($action, $allow);
                }
                if (!$allow && isset($this->activeTools[$sid][$action])) {
                    $this->completeTool($sid, ['id' => $action, 'error' => true, 'output' => 'Permission declined.']);
                }
            } elseif (!array_key_exists('result', $rpc) && !array_key_exists('error', $rpc)) {
                $this->error(null, -32600, 'Expected a method.');
            }
            return;
        }
        $method = $rpc['method'];
        $params = $rpc['params'] ?? [];
        try {
            if (!is_string($method) || !is_array($params)) {
                throw new \InvalidArgumentException('Expected named parameters.');
            }
            if ($method === 'session/cancel') {
                $sid = $params['sessionId'] ?? '';
                if (is_string($sid) && isset($this->runs[$sid])) {
                    $this->clearPermissions($sid);
                    $this->runs[$sid]->cancel();
                }
                if ($id !== null) {
                    $this->reply($id, []);
                }
                return;
            }
            if ($id === null) {
                return;
            }
            if ($method === 'initialize') {
                if (!is_int($params['protocolVersion'] ?? null)) {
                    throw new \InvalidArgumentException('protocolVersion must be an integer.');
                }
                $this->initialized = true;
                $this->reply($id, Protocol::initialize());
            } elseif (!$this->initialized) {
                $this->error($id, -32002, 'Initialize the connection first.');
            } elseif ($method === 'session/list') {
                $cwd = isset($params['cwd']) ? $this->directory($params) : null;
                $this->reply($id, ['sessions' => Session::listing($cwd, false)]);
            } elseif (in_array($method, ['session/new', 'session/load', 'session/resume'], true)) {
                $this->open($id, $method, $params);
            } elseif (in_array($method, ['session/close', 'session/prompt', 'session/set_mode', 'session/set_model', 'session/set_config_option'], true)) {
                $sid = $params['sessionId'] ?? null;
                if (!is_string($sid) || !isset($this->sessions[$sid])) {
                    $this->error($id, -32001, 'Session not found. Create or load it first.');
                } elseif ($method === 'session/close') {
                    if (isset($this->runs[$sid])) {
                        $this->runs[$sid]->close();
                        unset($this->runs[$sid]);
                    }
                    $this->clearPermissions($sid);
                    $this->interruptTools($sid);
                    unset($this->pendingConfig[$sid], $this->initialConfig[$sid], $this->sessions[$sid]);
                    $this->reply($id, []);
                } elseif (isset($this->runs[$sid])) {
                    if ($method === 'session/prompt') {
                        $this->error($id, -32000, 'Session is busy. Cancel the current turn first.');
                    } else {
                        $this->configure($id, $this->sessions[$sid], $method, $params, defer: true);
                    }
                } elseif ($method === 'session/prompt') {
                    $this->prompt($id, $this->sessions[$sid], Protocol::prompt($params['prompt'] ?? null));
                } else {
                    $this->configure($id, $this->sessions[$sid], $method, $params);
                }
            } else {
                $this->error($id, -32601, 'Method not found.');
            }
        } catch (\InvalidArgumentException $e) {
            $this->error($id, -32602, $e->getMessage());
        } catch (\Throwable $e) {
            $this->error($id, -32603, $e->getMessage());
        }
    }

    private function directory(array $params): string
    {
        $cwd = $params['cwd'] ?? null;
        if (!is_string($cwd) || !str_starts_with($cwd, '/') || !is_dir($cwd) || !($path = realpath($cwd))) {
            throw new \InvalidArgumentException('cwd must be an existing absolute directory.');
        }
        return $path;
    }

    private function open(string|int $id, string $method, array $params): void
    {
        $this->options->reloadConfig();
        $mcpServers = Protocol::mcpServers($params['mcpServers'] ?? []);
        $cwd = $this->directory($params);
        $sid = $method === 'session/new' ? null : ($params['sessionId'] ?? '');
        if ($sid !== null && (!is_string($sid) || !preg_match('/^[a-f0-9]{24}$/D', $sid) || isset($this->runs[$sid]))) {
            throw new \InvalidArgumentException('Invalid or busy session.');
        }
        $session = Session::open($this->options, $cwd, $sid);
        $session->mcpServers = $mcpServers;
        $meta = $params['_meta'] ?? null;
        if (is_array($meta) && is_string($meta['systemPrompt'] ?? null) && trim($meta['systemPrompt']) !== '') {
            $session->systemPrompt = trim($meta['systemPrompt']);
        }
        $this->sessions[$session->id] = $session;
        $sid = $session->id;
        $this->initialConfig[$sid] = true;
        if ($method === 'session/load') {
            foreach ($session->history as $event) {
                $this->event($sid, $event, true);
            }
            $this->interruptTools($sid);
        }
        $this->reply($id, ['sessionId' => $sid] + Protocol::settings($session));
        $commands = [];
        foreach (self::COMMANDS as $name => $description) {
            $command = compact('name', 'description');
            if ($name === 'goal') {
                $command['input'] = ['hint' => 'Describe the goal for this run'];
            }
            $commands[] = $command;
        }
        $this->update($sid, ['sessionUpdate' => 'available_commands_update', 'availableCommands' => $commands]);
    }

    private function configure(string|int $id, Session $session, string $method, array $params, bool $defer = false): void
    {
        $this->options->reloadConfig();
        [$key, $value] = match ($method) {
            'session/set_mode' => ['mode', $params['modeId'] ?? null],
            'session/set_model' => ['model', $params['modelId'] ?? null],
            default => [$params['configId'] ?? '', $params['value'] ?? null],
        };
        $resolved = null;
        if ($key === 'mode' && is_string($value) && isset(Options::MODES[$value])) {
            $resolved = $value;
        } elseif ($key === 'model' && is_string($value) && trim($value) !== '') {
            $candidates = array_values(array_unique([...$this->options->models(), $session->model]));
            if (in_array($value, $candidates, true)) {
                $resolved = $value;
            } else {
                foreach ($candidates as $candidate) {
                    if (strcasecmp($candidate, $value) === 0) {
                        $resolved = $candidate;
                        break;
                    }
                }
            }
            if ($resolved === null && isset($this->initialConfig[$session->id])) {
                $resolved = in_array($session->model, $this->options->models(), true)
                    ? $session->model
                    : $this->options->model;
            }
            if ($resolved === null) {
                throw new \InvalidArgumentException("Unknown model: {$value}.");
            }
        } elseif ($key === 'thinking' && is_string($value)) {
            $lower = strtolower(trim($value));
            if (isset(Options::THINKING_LEVELS[$lower])) {
                $resolved = $lower;
            } else {
                throw new \InvalidArgumentException("Unknown thinking level: {$value}.");
            }
        } else {
            throw new \InvalidArgumentException('Unknown configuration option or value.');
        }

        if ($defer) {
            $this->pendingConfig[$session->id][$key] = $resolved;
        } else {
            $this->applyConfigValue($session, $key, $resolved);
        }
        $overrides = $this->pendingConfig[$session->id] ?? [];
        $config = ['configOptions' => Protocol::settings($session, $overrides)['configOptions']];
        $this->update($session->id, ['sessionUpdate' => 'config_option_update'] + $config);
        $this->reply($id, $method === 'session/set_config_option' ? $config : []);
    }

    private function applyConfigValue(Session $session, string $key, string $value): void
    {
        if ($key === 'mode') {
            $session->mode = $value;
            $this->update($session->id, ['sessionUpdate' => 'current_mode_update', 'currentModeId' => $value]);
        } elseif ($key === 'model') {
            $session->model = $value;
        } elseif ($key === 'thinking') {
            $session->thinking = $value;
        }
    }

    private function flushPendingConfig(Session $session): void
    {
        $pending = $this->pendingConfig[$session->id] ?? [];
        if ($pending === []) {
            return;
        }
        unset($this->pendingConfig[$session->id]);
        foreach ($pending as $key => $value) {
            $this->applyConfigValue($session, $key, $value);
        }
        $this->update($session->id, ['sessionUpdate' => 'config_option_update', 'configOptions' => Protocol::settings($session)['configOptions']]);
    }

    private function prompt(string|int $id, Session $session, array $input): void
    {
        $sid = $session->id;
        unset($this->initialConfig[$sid]);
        $this->flushPendingConfig($session);
        $text = $input['text'];
        $local = match ($input['images'] ? '' : trim($text)) {
            '/doctor' => $this->options->diagnostics($session->model),
            '/goal' => 'Usage: /goal <task to complete and verify>',
            '/context' => $session->summary(),
            '/permission' => $session->mode.' · '.Options::MODES[$session->mode],
            '/model' => $session->model,
            default => null,
        };
        if ($local !== null) {
            $this->update($sid, Protocol::text($local));
            $this->reply($id, ['stopReason' => 'end_turn']);
            return;
        }
        $this->runs[$sid] = new Run($session, $text, function (array $event) use ($id, $sid, $session): void {
            if ($this->closing) {
                return;
            }
            if (in_array($event['type'], ['result', 'error', 'cancelled'], true)) {
                unset($this->runs[$sid]);
                $this->clearPermissions($sid);
                $this->interruptTools($sid);
                $this->flushPendingConfig($session);
                if ($event['type'] === 'error') {
                    $this->error($id, -32603, $event['text']);
                    return;
                }
                $reason = match ($event['reason'] ?? $event['type']) {
                    'turn_limit' => 'max_turn_requests',
                    'cancelled' => 'cancelled',
                    'budget_exhausted' => 'refusal',
                    default => 'end_turn',
                };
                $result = ['stopReason' => $reason];
                if (isset($event['usage'])) {
                    $usage = $event['usage'];
                    $result['usage'] = Protocol::usage($usage);
                    if (($usage['context_window'] ?? 0) > 0 && isset($usage['last_turn_input_tokens'])) {
                        $this->update($sid, [
                            'sessionUpdate' => 'usage_update', 'size' => $usage['context_window'],
                            'used' => $usage['last_turn_input_tokens'],
                        ]);
                    }
                }
                $this->update($sid, ['sessionUpdate' => 'session_info_update', 'updatedAt' => $session->updated]);
                $this->reply($id, $result);
                return;
            }
            $this->event($sid, $event);
        }, $input['images']);
    }

    private function event(string $sid, array $event, bool $replay = false): void
    {
        switch ($event['type']) {
            case 'user':
                if ($replay) {
                    $this->update($sid, Protocol::text($event['text'], 'user_message_chunk'));
                }
                break;
            case 'text': case 'thinking':
                $this->update($sid, Protocol::text($event['text'], $event['type'] === 'text' ? 'agent_message_chunk' : 'agent_thought_chunk'));
                break;
            case 'approval': case 'tool_start':
                $approval = $event['type'] === 'approval';
                $tool = Protocol::tool($event, $approval ? 'pending' : 'in_progress');
                $kind = isset($this->activeTools[$sid][$event['id']]) ? 'tool_call_update' : 'tool_call';
                $this->activeTools[$sid][$event['id']] = true;
                $this->update($sid, ['sessionUpdate' => $kind] + $tool);
                if ($approval) {
                    $id = 'permission-'.bin2hex(random_bytes(8));
                    $this->permissions[$id] = [$sid, $event['id']];
                    $this->send(['id' => $id, 'method' => 'session/request_permission', 'params' => [
                        'sessionId' => $sid, 'toolCall' => $tool,
                        'options' => [
                            ['optionId' => 'allow_once', 'name' => 'Allow once', 'kind' => 'allow_once'],
                            ['optionId' => 'reject_once', 'name' => 'Reject', 'kind' => 'reject_once'],
                        ],
                    ]]);
                }
                break;
            case 'tool_result':
                $this->completeTool($sid, $event);
                break;
            case 'cancelled': case 'error':
                $this->interruptTools($sid);
                break;
        }
    }

    private function interruptTools(string $sid): void
    {
        foreach (array_keys($this->activeTools[$sid] ?? []) as $toolId) {
            $this->completeTool($sid, ['id' => (string) $toolId, 'error' => true, 'output' => 'Interrupted.']);
        }
        unset($this->activeTools[$sid]);
    }

    private function completeTool(string $sid, array $event): void
    {
        unset($this->activeTools[$sid][$event['id']]);
        $this->update($sid, Protocol::result($event));
    }

    private function clearPermissions(string $sid): void
    {
        foreach ($this->permissions as $id => [$sessionId]) {
            if ($sid === $sessionId) {
                unset($this->permissions[$id]);
            }
        }
    }

    private function update(string $sid, array $update): void
    {
        $this->send(['method' => 'session/update', 'params' => ['sessionId' => $sid, 'update' => $update]]);
    }

    private function reply(string|int $id, array $result): void
    {
        $this->send(['id' => $id, 'result' => (object) $result]);
    }

    private function error(string|int|null $id, int $code, string $message): void
    {
        $this->send(['id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    private function send(array $message): void
    {
        $line = json_encode(['jsonrpc' => '2.0'] + $message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        if (!StreamWriter::writeLine(STDOUT, $line)) {
            $this->shutdown();
            exit(1);
        }
    }
}
