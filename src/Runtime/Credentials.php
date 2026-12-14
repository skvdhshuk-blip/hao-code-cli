<?php

declare(strict_types=1);

namespace HaoCodeCli\Runtime;

final class Credentials
{
    public static function variable(string $provider): string
    {
        return match ($provider) {
            'anthropic' => 'ANTHROPIC_API_KEY',
            'deepseek' => 'DEEPSEEK_API_KEY',
            default => 'OPENAI_API_KEY',
        };
    }

    public static function hasDeepSeekKey(): bool
    {
        static $present;
        return $present ??= self::keychain(false) !== null;
    }

    /** Only the model worker requests the password. The UI checks the item metadata. */
    public static function deepSeekKey(): ?string
    {
        return self::keychain(true);
    }

    private static function keychain(bool $read): ?string
    {
        if (PHP_OS_FAMILY !== 'Darwin' || !function_exists('proc_open')) {
            return null;
        }
        $command = ['/usr/bin/security', 'find-generic-password',
            '-s', 'sk-wang.hao-code-cli.deepseek', '-a', 'DEEPSEEK_API_KEY'];
        if ($read) {
            $command[] = '-w';
        }
        $process = proc_open($command, [
            ['file', '/dev/null', 'r'], $read ? ['pipe', 'w'] : ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $value = '';
        if ($read) {
            $value = rtrim((string) stream_get_contents($pipes[1]), "\r\n");
            fclose($pipes[1]);
        }
        return proc_close($process) === 0 ? $value : null;
    }
}
