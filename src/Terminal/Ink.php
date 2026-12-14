<?php

declare(strict_types=1);

namespace HaoCodeCli\Terminal;

use Symfony\Component\Tui\Ansi\AnsiUtils;

final class Ink
{
    public const RESET = "\033[0m";
    public const BOLD = "\033[1m";
    public const SKY = "\033[38;5;81m";
    public const LILAC = "\033[38;5;147m";
    public const MINT = "\033[38;5;78m";
    public const AMBER = "\033[38;5;221m";
    public const RED = "\033[38;5;203m";
    public const MUTED = "\033[38;5;246m";
    public const LINE = "\033[38;5;240m";
    public const SELECT = "\033[48;5;24;38;5;231m";

    public static function clean(string $text): string
    {
        $text = mb_scrub($text);
        $text = preg_replace('/[\x00-\x09\x0b-\x1f\x7f-\x{009f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', str_replace("\t", '    ', $text));
        return $text ?? '';
    }

    public static function one(string $text): string
    {
        return str_replace("\n", ' ', self::clean($text));
    }

    public static function clip(string $text, int $width, bool $pad = false): string
    {
        if ($width <= 0) {
            return '';
        }
        return AnsiUtils::truncateToWidth($text, $width, '…', $pad).self::RESET;
    }

    public static function split(string $left, string $right, int $width): string
    {
        $space = $width - AnsiUtils::visibleWidth($left) - AnsiUtils::visibleWidth($right);
        return $space >= 2 ? $left.str_repeat(' ', $space).$right.self::RESET : self::clip($left, $width);
    }

    public static function mode(string $mode): string
    {
        return match ($mode) {
            'auto' => self::AMBER.'Auto edit',
            'plan' => self::LILAC.'Plan',
            'lightweight' => self::LILAC.'Lightweight',
            'full' => self::RED.'Full access',
            default => self::MINT.'Ask',
        }.self::RESET;
    }
}
