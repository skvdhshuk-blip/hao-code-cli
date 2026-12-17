<?php

declare(strict_types=1);

namespace HaoCodeCli\Runtime;

/** Provider settings for one model ID, resolved from user config and environment. */
final class ModelConnection
{
    /**
     * @param array<string, mixed> $values
     * @return array{provider: string|null, base_url: string|null, api_key_env: string|null}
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

        return [
            'provider' => $string($values['provider'] ?? null),
            'base_url' => $string($values['base_url'] ?? $values['baseUrl'] ?? null),
            'api_key_env' => $string($values['api_key_env'] ?? $values['apiKeyEnv'] ?? null),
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
