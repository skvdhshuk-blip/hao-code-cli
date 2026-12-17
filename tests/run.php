<?php

declare(strict_types=1);

use HaoCodeCli\Options;
use HaoCodeCli\Terminal\Chat;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

require __DIR__.'/../vendor/autoload.php';

function check(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

function terminal(string $workspace): void
{
    $term = new VirtualTerminal(92, 22);
    $screen = new ScreenBuffer(92, 22);
    $ui = new Tui(terminal: $term);
    new Chat(new Options(['-C', $workspace]), $ui);
    $ui->start();
    $draw = static function () use ($term, $ui, $screen): string {
        $ui->requestRender();
        $ui->processRender();
        $screen->write($term->consumeOutput());
        return $screen->getScreen();
    };
    try {
        check(str_contains($draw(), 'Hao Code'), 'Welcome');
        $term->simulateInput("测试");
        $term->simulateInput("\n");
        $term->simulateInput('@RE');
        check(str_contains($draw(), 'README.md'), 'File suggestions');
        $term->simulateInput("\t");
        check($ui->getFocus()->getText() === "测试\n@README.md ", 'Composer preserves the draft');
        $term->simulateInput('@my');
        $term->simulateInput("\t");
        $term->simulateInput("\t");
        check($ui->getFocus()->getText() === "测试\n@README.md @\"my docs/文档 @2.md\" ", 'Nested path with spaces');
        $term->simulateInput("\033[Z");
        check(str_contains($draw(), 'Plan'), 'Plan mode');
        $term->simulateInput("\033[Z");
        check(str_contains($draw(), 'Ask'), 'Previous mode');
        $term->simulateInput("\003");
        $term->simulateInput('/permission full');
        $term->simulateInput("\r");
        check(str_contains($draw(), '允许自动执行'), 'Full access confirmation');
        $term->simulateInput("\r");
        check(str_contains($draw(), 'Ask'), 'Full access is not selected by default');
        $term->simulateInput("\x1f");
        check(str_contains($draw(), '临时旁聊'), 'Open side conversation');
        $term->simulateInput("\x1f");
        check(str_contains($draw(), 'New session'), 'Return to main');
        $term->simulateResize(36, 12);
        $screen = new ScreenBuffer(36, 12);
        $ui->requestRender(true);
        $ui->processRender();
        $screen->write($term->consumeOutput());
        check(str_contains($screen->getScreen(), 'Ask'), 'Narrow viewport');
    } finally {
        $ui->stop();
    }
    echo "OK  Symfony TUI · input, permissions, side view, resize\n";
}

function acp(string $cli, array $env, string $workspace): void
{
    $process = proc_open([PHP_BINARY, $cli, 'acp'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes, $workspace, $env);
    [$in, $out] = $pipes;
    stream_set_timeout($out, 8);
    $send = static function (array $packet) use ($in): void {
        fwrite($in, json_encode(['jsonrpc' => '2.0'] + $packet, JSON_THROW_ON_ERROR)."\n");
    };
    $read = static function () use ($out): array {
        $line = fgets($out);
        check($line !== false, 'ACP timeout or early exit');
        return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    };
    $requests = [];
    $updates = [];
    $allow = false;
    $rpc = static function (string $method, array $params = []) use ($send, $read, &$allow, &$requests, &$updates): array {
        static $id = 0;
        ++$id;
        $updates = [];
        $send(compact('id', 'method', 'params'));
        while (true) {
            $msg = $read();
            if (($msg['method'] ?? '') === 'session/request_permission') {
                $requests[] = $msg['params']['toolCall']['toolCallId'];
                $send(['id' => $msg['id'], 'result' => ['outcome' => [
                    'outcome' => 'selected', 'optionId' => $allow ? 'allow_once' : 'reject_once',
                ]]]);
            } elseif (($msg['method'] ?? '') === 'session/update') {
                $updates[] = $msg['params']['update'];
            } else {
                check(($msg['id'] ?? null) === $id && isset($msg['result']), 'Unexpected response to '.$method.' '.json_encode($msg));
                return $msg['result'];
            }
        }
    };
    try {
        $hello = $rpc('initialize', ['protocolVersion' => 1, 'clientCapabilities' => (object) []]);
        check($hello['agentCapabilities']['loadSession'], 'ACP handshake');
        $params = ['cwd' => $workspace, 'mcpServers' => []];
        $session = $rpc('session/new', $params);
        $sid = ['sessionId' => $session['sessionId']];
        $prompt = static fn (string $text) => $sid + ['prompt' => [['type' => 'text', 'text' => $text]]];
        $rpc('session/set_config_option', $sid + ['configId' => 'mode', 'value' => 'plan']);
        $reply = $rpc('session/prompt', $prompt('tools'));
        $chunks = array_filter($updates, fn ($e) => $e['sessionUpdate'] === 'agent_message_chunk');
        check(array_column(array_column($chunks, 'content'), 'text') === ['Read,Glob,Grep', ' ✓'], 'Plan exposes read tools only');
        check($reply['usage']['inputTokens'] === 11 && in_array('usage_update', array_column($updates, 'sessionUpdate'), true), 'Context usage');
        $rpc('session/set_mode', $sid + ['modeId' => 'ask']);
        $rpc('session/prompt', $prompt('write'));
        check(count($requests) === 1 && !file_exists($workspace.'/result.txt'), 'Reject must prevent the write');
        $allow = true;
        $rpc('session/prompt', $prompt('write'));
        check(count($requests) === 2 && file_get_contents($workspace.'/result.txt') === '已确认', 'Approved write');
        $tool = array_filter($updates, fn ($e) => ($e['toolCallId'] ?? null) === $requests[1]);
        check(array_column($tool, 'status') === ['pending', 'in_progress', 'completed'], 'Tool call identity');
        $rpc('session/close', $sid);
        $rpc('session/load', $sid + $params);
        check(in_array('user_message_chunk', array_column($updates, 'sessionUpdate'), true), 'Transcript replay');
        $send(['id' => 'live', 'method' => 'session/prompt', 'params' => $prompt('slow')]);
        do {
            $msg = $read();
            check(!isset($msg['error']), 'Slow stream');
        } while (($msg['params']['update']['sessionUpdate'] ?? '') !== 'agent_message_chunk');
        $send(['method' => 'session/cancel', 'params' => $sid]);
        do {
            $msg = $read();
        } while (($msg['id'] ?? '') !== 'live');
        check($msg['result']['stopReason'] === 'cancelled', 'Non-blocking cancellation');
        echo "OK  ACP · streaming, permissions, tool events, resume, cancellation\n";
    } finally {
        fclose($in);
        fclose($out);
        proc_close($process);
    }
}

$root = sys_get_temp_dir().'/hao-cli-'.bin2hex(random_bytes(8));
mkdir($root.'/work', 0700, true);
$workspace = realpath($root.'/work');
file_put_contents($workspace.'/README.md', 'example');
file_put_contents($workspace.'/AGENTS.md', 'WORKSPACE_MARKER');
mkdir($workspace.'/my docs');
file_put_contents($workspace.'/my docs/文档 @2.md', 'example');
$cli = realpath(__DIR__.'/../bin/hao');
$server = null;
try {
    putenv('HAOCODE_CLI_HOME='.$root.'/settings');
    putenv('HAOCODE_MODEL');
    putenv('HAOCODE_MODELS');
    putenv('HAOCODE_PROVIDER');
    putenv('DEEPSEEK_API_KEY=offline-fixture');
    mkdir($root.'/settings', 0700);
    file_put_contents($root.'/settings/config.json', '{"provider":"deepseek","deepseekKeychain":true}');
    $deepSeek = new Options(['acp']);
    check($deepSeek->model === 'deepseek-flash' && $deepSeek->models() === ['deepseek-flash', 'deepseek-v4-pro'], 'DeepSeek model list');
    check($deepSeek->keyName() === 'DEEPSEEK_API_KEY' && !str_contains($deepSeek->diagnostics(), 'offline-fixture'), 'Private diagnostics');
    $override = new Options(['--provider', 'openai']);
    check(!$override->deepseekKeychain && $override->keyName() === 'OPENAI_API_KEY', 'Provider override isolates credentials');
    echo "OK  DeepSeek · Flash default, Pro model, isolated credentials\n";
    putenv('HAOCODE_MODELS=gpt-6.1-sol,gpt-6.3-astra');
    putenv('OAUTH_GATEWAY_KEY=gateway-fixture');
    file_put_contents($root.'/settings/config.json', json_encode([
        'provider' => 'deepseek',
        'deepseekKeychain' => true,
        'models' => [
            'gpt-6.1-sol' => ['provider' => 'openai', 'base_url' => 'https://gateway.example', 'api_key_env' => 'OAUTH_GATEWAY_KEY'],
            'gpt-6.3-astra' => ['provider' => 'openai', 'baseUrl' => 'https://gateway.example', 'apiKeyEnv' => 'OAUTH_GATEWAY_KEY'],
        ],
    ], JSON_THROW_ON_ERROR));
    $routed = new Options(['acp']);
    check($routed->models() === ['deepseek-flash', 'deepseek-v4-pro', 'gpt-6.1-sol', 'gpt-6.3-astra'], 'Model list merges configured connections');
    $connection = $routed->connection('gpt-6.1-sol');
    check($connection['provider'] === 'openai' && $connection['base_url'] === 'https://gateway.example'
        && $connection['api_key_env'] === 'OAUTH_GATEWAY_KEY' && $routed->keyName('gpt-6.1-sol') === 'OAUTH_GATEWAY_KEY',
        'Model connection resolves its own provider, endpoint and key env');
    check($routed->connection('deepseek-flash')['provider'] === 'deepseek'
        && $routed->keyName('deepseek-flash') === 'DEEPSEEK_API_KEY',
        'Unconfigured model falls back to the active provider');
    putenv('HAOCODE_MODELS');
    putenv('OAUTH_GATEWAY_KEY');
    echo "OK  Models · per-model provider, endpoint and key env\n";
    terminal($workspace);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $env = ['PATH' => getenv('PATH'), 'HOME' => $root, 'HAOCODE_MODEL' => 'local-fixture',
        'HAOCODE_API_BASE_URL' => 'http://'.$address, 'ANTHROPIC_API_KEY' => 'test-fixture'];
    $server = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-S', $address, __DIR__.'/model.php'], [
        ['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', $root.'/http.log', 'a'],
    ], $pipes, $workspace, $env);
    for ($i = 0; $i < 100 && !($ready = @stream_socket_client('tcp://'.$address)); ++$i) {
        usleep(20000);
    }
    check((bool) $ready, 'Start fixture');
    fclose($ready);
    foreach ([
        [['hello'], '你好 ✓'],
        [['-c', 'second'], 'messages=3 ✓'],
        [['--mode', 'lightweight', 'lightweight'], 'text only ✓'],
        [['-c', 'second'], 'messages=3 ✓'],
        [['--plan', '/goal hello'], 'reviewed ✓'],
    ] as [$args, $expected]) {
        $process = proc_open([PHP_BINARY, $cli, 'exec', ...$args],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR], $pipes, $workspace, $env);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($process) === 0 && trim($output) === $expected, 'Resume via exec');
    }
    echo "OK  exec · isolated lightweight chat and cross-process resume\n";
    acp($cli, $env, $workspace);
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
