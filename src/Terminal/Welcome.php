<?php

declare(strict_types=1);

namespace HaoCodeCli\Terminal;

use HaoCodeCli\Application;
use HaoCodeCli\Runtime\Session;
use Symfony\Component\Tui\Ansi\AnsiUtils;

final class Welcome
{
    private const LETTERS = [
        'H' => ['██╗  ██╗', '██║  ██║', '███████║', '██╔══██║', '██║  ██║', '╚═╝  ╚═╝'],
        'A' => [' █████╗ ', '██╔══██╗', '███████║', '██╔══██║', '██║  ██║', '╚═╝  ╚═╝'],
        'O' => [' ██████╗ ', '██╔═══██╗', '██║   ██║', '██║   ██║', '╚██████╔╝', ' ╚═════╝ '],
        'C' => [' ██████╗', '██╔════╝', '██║     ', '██║     ', '╚██████╗', ' ╚═════╝'],
        'D' => ['██████╗ ', '██╔══██╗', '██║  ██║', '██║  ██║', '██████╔╝', '╚═════╝ '],
        'E' => ['███████╗', '██╔════╝', '█████╗  ', '██╔══╝  ', '███████╗', '╚══════╝'],
        ' ' => ['    ', '    ', '    ', '    ', '    ', '    '],
    ];

    public static function render(Session $session, int $width, int $height): array
    {
        $lines = [];
        if ($height >= 12 && $width >= 10) {
            $word = $width >= 62 ? 'HAO CODE' : ($width >= 25 ? 'HAO' : 'H');
            foreach ([86, 80, 81, 75, 111, 147] as $i => $color) {
                $row = implode('', array_map(fn ($char) => self::LETTERS[$char][$i], str_split($word)));
                $lines[] = "\033[38;5;".$color.'m'.$row.Ink::RESET;
            }
            $lines[] = '';
        }
        $title = Ink::BOLD.'Hao Code'.Ink::RESET.Ink::MUTED.'  v'.Application::VERSION;
        $key = $session->options->keyName();
        $tips = $session->mode === 'lightweight' ? [
            Ink::LILAC.'轻量对话'.Ink::RESET.'  仅发送对话内容，不加载工作区或工具',
            Ink::SKY.'/model'.Ink::RESET.' 选择模型    '.Ink::SKY.'/resume'.Ink::RESET.' 继续会话',
        ] : [
            Ink::SKY.'@'.Ink::RESET.' 引用工作区文件      '.Ink::SKY.'/'.Ink::RESET.' 查看命令',
            Ink::SKY.'Shift+Tab'.Ink::RESET.' 切换计划模式    '.Ink::SKY.'Alt+M'.Ink::RESET.' 设置权限',
            Ink::SKY.'/resume'.Ink::RESET.' 继续之前的会话  '.Ink::SKY.'/review'.Ink::RESET.' 审查改动',
        ];
        if (!$session->options->hasKey()) {
            array_unshift($tips, Ink::AMBER.'需配置模型密钥  '.Ink::RESET.$key);
        }
        if ($width < 34 || $height - count($lines) < 5) {
            $lines[] = $title.Ink::RESET;
            $lines[] = Ink::SKY.'/help'.Ink::RESET.'  快捷键和命令';
            return $lines;
        }
        $size = min(76, $width);
        $lines[] = Ink::LINE.'╭─ '.$title.Ink::LINE.' '.str_repeat('─', $size - 5 - AnsiUtils::visibleWidth($title)).'╮'.Ink::RESET;
        foreach (array_slice($tips, 0, $height - count($lines) - 1) as $tip) {
            $lines[] = Ink::LINE.'│  '.Ink::RESET.Ink::clip($tip, $size - 6, true).Ink::LINE.'  │'.Ink::RESET;
        }
        $lines[] = Ink::LINE.'╰'.str_repeat('─', $size - 2).'╯'.Ink::RESET;
        return $lines;
    }
}
