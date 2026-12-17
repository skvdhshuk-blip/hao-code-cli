<?php

declare(strict_types=1);

namespace HaoCodeCli\Runtime;

/** Provider settings for one model ID, resolved from user config and environment. */
final class ModelConnection
{
    /**
     * @param array<string, mixed> $values
     * @return array{
     *     provider: string|null,
     *     base_url: string|null,
     *     api_key_env: string|null,
     *     context_window: int|null,
     *     max_tokens: int|null,
     *     thinking: string|bool|null
     * }
     */
    public static function normalize(array $values): array
    {
        $string = static function (mixed $value): ?string {
            if (!is_string($value)) {
                return null;
            }
            $value = trim($value);
            return $value !== '' ? $value : null;
        };
        $positiveInt = static function (mixed $value): ?int {
            if (is_int($value) && $value > 0) {
                return $value;
            }
            if (is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0) {
                return (int) trim($value);
            }
            return null;
        };
        $rawThinking = $values['thinking'] ?? null;
        $thinking = match (true) {
            is_bool($rawThinking) => $rawThinking,
            is_string($rawThinking) && trim($rawThinking) !== '' => strtolower(trim($rawThinking)),
            default => null,
        };

        return [
            'provider' => $string($values['provider'] ?? null),
            'base_url' => $string($values['base_url'] ?? $values['baseUrl'] ?? null),
            'api_key_env' => $string($values['api_key_env'] ?? $values['apiKeyEnv'] ?? null),
            'context_window' => $positiveInt($values['context_window'] ?? $values['contextWindow'] ?? null),
            'max_tokens' => $positiveInt($values['max_tokens'] ?? $values['maxTokens'] ?? null),
            'thinking' => $thinking,
        ];
    }

    public static function variable(string $provider, ?string $apiKeyEnv = null): string
    {
        if ($apiKeyEnv !== null) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $apiKeyEnv)) {
                throw new \InvalidArgumentException('apiKeyEnv must be an environment variable name.');
            }
            return $apiKeyEnv;
        }

        return Credentials::variable($provider);
    }

    public static function baseUrl(string $provider, ?string $baseUrl): string
    {
        if ($provider === 'deepseek') {
            return \HaoAi\Model\DeepSeek::BASE_URL;
        }
        if ($baseUrl !== null) {
            return $baseUrl;
        }

        return $provider === 'anthropic' ? 'https://api.anthropic.com' : 'https://api.openai.com';
    }
}
