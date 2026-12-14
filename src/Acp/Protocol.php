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
                'sessionCapabilities' => ['list' => (object) [], 'resume' => (object) [], 'close' => (object) []],
                'promptCapabilities' => ['embeddedContext' => true, 'image' => true, 'audio' => false],
            ],
            'authMethods' => [],
        ];
    }

    public static function settings(Session $session): array
    {
        $modes = $models = [];
        $modeOptions = $modelOptions = [];
        foreach (Options::MODES as $id => $description) {
            $name = ucfirst($id);
            $modes[] = compact('id', 'name', 'description');
            $modeOptions[] = ['value' => $id, 'name' => $name, 'description' => $description];
        }
        foreach (array_unique([...$session->options->models(), $session->model]) as $model) {
            $models[] = ['modelId' => $model, 'name' => $model];
            $modelOptions[] = ['value' => $model, 'name' => $model];
        }
        return [
            'modes' => ['currentModeId' => $session->mode, 'availableModes' => $modes],
            'models' => ['currentModelId' => $session->model, 'availableModels' => $models],
            'configOptions' => [
                ['id' => 'mode', 'category' => 'mode', 'type' => 'select', 'name' => 'Permissions', 'currentValue' => $session->mode, 'options' => $modeOptions],
                ['id' => 'model', 'category' => 'model', 'type' => 'select', 'name' => 'Model', 'currentValue' => $session->model, 'options' => $modelOptions],
            ],
        ];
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
                'Bash' => 'execute',
                'Write', 'Edit', 'apply_patch' => 'edit',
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
