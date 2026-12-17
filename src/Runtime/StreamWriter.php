<?php

declare(strict_types=1);

namespace HaoCodeCli\Runtime;

/** Reliable framed writes for pipes that may return short writes or EAGAIN. */
final class StreamWriter
{
    /** @param resource $stream */
    public static function writeLine($stream, string $line, float $timeoutSeconds = 5.0): bool
    {
        $length = strlen($line);
        $offset = 0;
        $deadline = microtime(true) + $timeoutSeconds;
        while ($offset < $length) {
            $written = @fwrite($stream, $offset === 0 ? $line : substr($line, $offset));
            if ($written === false) {
                return false;
            }
            if ($written > 0) {
                $offset += $written;
                continue;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return false;
            }
            $read = $except = null;
            $write = [$stream];
            $sec = (int) floor($remaining);
            $usec = (int) (($remaining - $sec) * 1_000_000);
            if (@stream_select($read, $write, $except, $sec, $usec) === false) {
                return false;
            }
        }

        return true;
    }
}
