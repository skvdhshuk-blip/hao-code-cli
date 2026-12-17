<?php

declare(strict_types=1);

namespace HaoCodeCli\Acp;

use HaoCode\Sdk\ImageContentBlock;
use HaoCodeCli\Application;
use HaoCodeCli\Options;
use HaoCodeCli\Runtime\Session;

/** Wire formats for Agent Client Protocol v1. */
final class Protocol
{
    public static function initialize(): array
    {
        return [
            'protocolVersion' => 1,
            'agentInfo' => ['name' => 'hao-code', 'title' => 'Hao Code', 'version' => Application::VERSION],
            'agentCapabilities' => [
                'loadSession' => true,
                'mcpCapabilities' => ['http' => true, 'sse' => true],
                'sessionCapabilities' => ['list' => (object) [], 'resume' => (object) [], 'close' => (object) []],
                'promptCapabilities' => ['embeddedContext' => true, 'image' => true, 'audio' => false],
            ],
            'authMethods' => [],
        ];
    }

    /** @param array{mode?: string, model?: string, thinking?: string} $overrides */
    public static function settings(Session $session, array $overrides = []): array
    {
        $currentMode = $overrides['mode'] ?? $session->mode;
        $currentModel = $overrides['model'] ?? $session->model;
        $currentThinking = $overrides['thinking'] ?? $session->thinking;
        $modes = $models = [];
        $modeOptions = $modelOptions = $thinkingOptions = [];
        foreach (Options::MODES as $id => $description) {
            $name = ucfirst($id);
            $modes[] = compact('id', 'name', 'description');
            $modeOptions[] = ['value' => $id, 'name' => $name, 'description' => $description];
        }
        foreach (array_unique([...$session->options->models(), $currentModel]) as $model) {
            $models[] = ['modelId' => $model, 'name' => $model];
            $modelOptions[] = ['value' => $model, 'name' => $model];
        }
        foreach (Options::THINKING_LEVELS as $value => $spec) {
            $thinkingOptions[] = ['value' => $value, 'name' => $spec['name'], 'description' => $spec['description']];
        }
        return [
            'modes' => ['currentModeId' => $currentMode, 'availableModes' => $modes],
            'models' => ['currentModelId' => $currentModel, 'availableModels' => $models],
            'configOptions' => [
                ['id' => 'mode', 'category' => 'mode', 'type' => 'select', 'name' => 'Permissions', 'currentValue' => $currentMode, 'options' => $modeOptions],
                ['id' => 'model', 'category' => 'model', 'type' => 'select', 'name' => 'Model', 'currentValue' => $currentModel, 'options' => $modelOptions],
                ['id' => 'thinking', 'category' => 'thought_level', 'type' => 'select', 'name' => 'Thinking', 'currentValue' => $currentThinking, 'options' => $thinkingOptions],
            ],
        ];
    }

    /**
     * Normalize ACP mcpServers entries into the SDK's keyed server map.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function mcpServers(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('mcpServers must be an array.');
        }
        $pairs = static function (mixed $items): array {
            if (!is_array($items)) {
                return [];
            }
            $map = [];
            foreach ($items as $k => $v) {
                if (is_array($v) && is_string($v['name'] ?? null) && is_string($v['value'] ?? null)) {
                    $map[$v['name']] = $v['value'];
                } elseif (is_string($k) && is_string($v)) {
                    $map[$k] = $v;
                }
            }
            return $map;
        };
        $servers = [];
        foreach ($raw as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || trim($entry['name']) === '') {
                continue;
            }
            $name = trim($entry['name']);
            if (is_string($entry['command'] ?? null) && trim($entry['command']) !== '') {
                $servers[$name] = [
                    'transport' => 'stdio',
                    'command' => $entry['command'],
                    'args' => array_values(array_filter(is_array($entry['args'] ?? null) ? $entry['args'] : [], 'is_string')),
                    'env' => $pairs($entry['env'] ?? []),
                    'enabled' => true,
                ];
            } elseif (is_string($entry['url'] ?? null) && trim($entry['url']) !== '') {
                $type = is_string($entry['type'] ?? null) ? strtolower(trim($entry['type'])) : 'http';
                $servers[$name] = [
                    'transport' => in_array($type, ['http', 'sse'], true) ? $type : 'http',
                    'url' => $entry['url'],
                    'headers' => $pairs($entry['headers'] ?? []),
                    'enabled' => true,
                ];
            }
        }
        return $servers;
    }

    /** @return array{text:string, images:list<array>} */
    public static function prompt(mixed $blocks): array
    {
        if (!is_array($blocks) || !array_is_list($blocks)) {
            throw new \InvalidArgumentException('prompt must be a list of content blocks.');
        }
        $parts = [];
        $images = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? '') === 'image' && is_string($block['mimeType'] ?? null) && is_string($block['data'] ?? null)) {
                $images[] = ImageContentBlock::from('data:'.$block['mimeType'].';base64,'.$block['data']);
                continue;
            }
            $part = match ($block['type'] ?? null) {
                'text' => $block['text'] ?? null,
                'resource_link' => $block['uri'] ?? null,
                'resource' => isset($block['resource']['text']) && is_string($block['resource']['text'])
                    ? ($block['resource']['uri'] ?? 'context')."\n".$block['resource']['text'] : null,
                default => null,
            };
            if (!is_string($part)) {
                throw new \InvalidArgumentException('Expected text, an image, a resource link or an embedded text resource.');
            }
            $parts[] = $part;
        }
        $prompt = implode("\n", $parts);
        if (trim($prompt) === '' && !$images) {
            throw new \InvalidArgumentException('Prompt is empty.');
        }
        return ['text' => $prompt, 'images' => $images];
    }

    public static function usage(array $usage): array
    {
        $counts = [
            'inputTokens' => (int) ($usage['input_tokens'] ?? 0),
            'outputTokens' => (int) ($usage['output_tokens'] ?? 0),
            'cachedReadTokens' => (int) ($usage['cache_read_tokens'] ?? 0),
            'cachedWriteTokens' => (int) ($usage['cache_creation_tokens'] ?? 0),
        ];
        return ['totalTokens' => array_sum($counts)] + $counts;
    }

    public static function text(string $text, string $kind = 'agent_message_chunk'): array
    {
        return ['sessionUpdate' => $kind, 'content' => ['type' => 'text', 'text' => $text]];
    }

    public static function tool(array $event, string $status): array
    {
        $input = $event['input'];
        $name = $event['name'];
        $path = $input['file_path'] ?? $input['path'] ?? null;
        $hint = $input['command'] ?? $path ?? $input['pattern'] ?? '';
        $title = trim($name.' '.(is_string($hint) ? mb_strimwidth($hint, 0, 125, '…') : ''));
        $call = [
            'toolCallId' => $event['id'], 'title' => $title, 'name' => $name, 'status' => $status,
            'kind' => match ($name) {
                'Read' => 'read',
                'Glob', 'Grep' => 'search',
                'Bash', 'BashOutput' => 'execute',
                'Write', 'Edit', 'apply_patch' => 'edit',
                'WebFetch', 'WebSearch' => 'fetch',
                'TodoWrite' => 'think',
                default => 'other',
            },
            'rawInput' => (object) $input,
        ];
        if (is_string($path) && str_starts_with($path, '/')) {
            $call['locations'] = [['path' => $path]];
        }
        return $call;
    }

    public static function result(array $event): array
    {
        return [
            'sessionUpdate' => 'tool_call_update',
            'toolCallId' => $event['id'],
            'status' => $event['error'] ? 'failed' : 'completed',
            'rawOutput' => $event['output'],
            'content' => [['type' => 'content', 'content' => ['type' => 'text', 'text' => $event['output']]]],
        ];
    }
}
