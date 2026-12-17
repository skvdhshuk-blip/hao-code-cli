<?php

declare(strict_types=1);

// Local Anthropic SSE fixture. Start it through tests/run.php, with an isolated HOME.
if (PHP_SAPI !== 'cli-server' || $_SERVER['REQUEST_URI'] !== '/v1/messages') {
    http_response_code(404);
    return;
}

$body = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
$messages = $body['messages'];
$last = $messages[array_key_last($messages)]['content'];
$last = is_array($last) ? $last[array_key_last($last)] : ['type' => 'text', 'text' => $last];
$id = bin2hex(random_bytes(5));
$promptText = $last['text'] ?? '';
$useTool = in_array($promptText, ['write', 'bg'], true);
$block = match (true) {
    $promptText === 'write' => ['type' => 'tool_use', 'id' => 'write-'.$id, 'name' => 'Write', 'input' => ['file_path' => 'result.txt', 'content' => '已确认']],
    $promptText === 'bg' => ['type' => 'tool_use', 'id' => 'bg-'.$id, 'name' => 'Bash', 'input' => ['command' => 'sleep 5 >/dev/null 2>&1 & echo bg-started']],
    default => ['type' => 'text', 'text' => ''],
};
header('Content-Type: text/event-stream');
function sendEvent(string $name, array $data): void
{
    echo "event: $name\ndata: ".json_encode(['type' => $name] + $data, JSON_THROW_ON_ERROR)."\n\n";
    flush();
}
sendEvent('message_start', ['message' => ['id' => $id, 'model' => $body['model'], 'usage' => ['input_tokens' => 11]]]);
sendEvent('content_block_start', ['index' => 0, 'content_block' => $block]);
if (!$useTool) {
    $response = match ($last['text'] ?? $last['type']) {
        'tools' => implode(',', array_column($body['tools'] ?? [], 'name')),
        'lightweight' => empty($body['tools']) && !str_contains(json_encode($body), 'WORKSPACE_MARKER')
            ? 'text only' : 'context leak',
        'second' => 'messages='.count($messages),
        'tool_result' => 'tool result',
        'image' => $last['source']['media_type'],
        'sys' => str_contains(json_encode($body['system'] ?? ''), 'Be terse.') ? 'sys-ok' : 'sys-missing',
        'big' => str_repeat('Z', 300000),
        default => str_contains($last['text'] ?? '', '# Goal check') ? 'reviewed' : '你好',
    };
    foreach ([$response, ' ✓'] as $chunk) {
        sendEvent('content_block_delta', ['index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $chunk]]);
        if (($last['text'] ?? '') === 'slow' && $chunk === $response) {
            // Keep the socket active while waiting for cancellation.
            for ($i = 0; $i < 60 && !connection_aborted(); ++$i) {
                echo ": waiting\n\n";
                flush();
                usleep(50000);
            }
        }
    }
}
sendEvent('content_block_stop', ['index' => 0]);
sendEvent('message_delta', ['delta' => ['stop_reason' => $useTool ? 'tool_use' : 'end_turn'], 'usage' => ['output_tokens' => 4]]);
sendEvent('message_stop', []);
