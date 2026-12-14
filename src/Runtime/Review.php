<?php

declare(strict_types=1);

namespace HaoCodeCli\Runtime;

/** Capture tracked changes in the worker, without granting a review turn shell access. */
final class Review
{
    public static function changes(): string
    {
        $diff = '';
        foreach (['Staged' => ['--cached'], 'Unstaged' => []] as $label => $args) {
            $git = proc_open(
                ['git', '--no-pager', 'diff', '--no-color', '--no-ext-diff', '--no-textconv', ...$args, '--'],
                [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes,
            );
            if (!is_resource($git)) {
                throw new \RuntimeException('Unable to run git.');
            }
            $text = stream_get_contents($pipes[1], 32769);
            fclose($pipes[1]);
            $status = proc_close($git);
            if (strlen($text) > 32768) {
                $text = substr($text, 0, 32768)."\n[Diff truncated. Inspect the relevant files.]";
            } elseif ($status !== 0) {
                throw new \RuntimeException('Cannot read the Git diff. Open a Git workspace to use /review.');
            }
            if ($text !== '') {
                $diff .= "\n### ".$label."\n".mb_scrub($text);
            }
        }
        return $diff;
    }
}
