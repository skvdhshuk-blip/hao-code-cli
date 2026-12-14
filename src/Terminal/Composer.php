<?php

declare(strict_types=1);

namespace HaoCodeCli\Terminal;

use HaoCodeCli\Runtime\Session;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\TextWrapper;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\EditorWidget;

final class Composer extends EditorWidget
{
    public Session $session;
    public ?Menu $menu = null;
    public ?array $approval = null;
    public int $approvalOffset = 0;
    public bool $allow = false;
    public string $status = '';
    public ?float $started = null;
    public int $pending = 0;
    public array $images = [];
    public int $turn = 0;

    /** Called with the terminal restored to normal mode. */
    public function editExternally(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'hao-draft-');
        if ($path === false) {
            $this->status = '无法创建临时草稿';
            return;
        }
        try {
            $editor = getenv('VISUAL') ?: getenv('EDITOR') ?: 'vi';
            $argv = is_executable($editor) ? [$editor] : array_values(array_filter(str_getcsv($editor, ' ', '"', '')));
            if (file_put_contents($path, $this->getText()) === false) {
                $this->status = '无法写入临时草稿';
                return;
            }
            $proc = proc_open([...$argv, $path], [STDIN, STDOUT, STDERR], $pipes, $this->session->cwd);
            if (!is_resource($proc) || proc_close($proc) !== 0 || ($draft = @file_get_contents($path)) === false) {
                $this->status = '编辑器未保存，已保留原稿';
                return;
            }
            $this->draft(rtrim($draft, "\r\n"));
            $this->status = '';
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function draft(string $text): void
    {
        $this->setText($text);
        if ($text !== '') {
            // Symfony resets the cursor to the beginning on setText().
            for ($i = substr_count($text, "\n"); $i > 0; --$i) {
                parent::handleInput("\033[B");
            }
            parent::handleInput("\005");
        }
    }

    public function render(RenderContext $context): array
    {
        $columns = $context->getColumns();
        $height = max(1, $this->getContext()?->getTerminalRows() ?? $context->getRows());
        if ($columns < 4) {
            return [Ink::clip('›', $columns)];
        }
        $margin = $columns >= 88 ? 3 : ($columns >= 36 ? 1 : 0);
        $width = $columns - 2 * $margin;
        $pad = str_repeat(' ', $margin);
        $inner = $width - 2;
        if ($this->approval) {
            $rows = $this->permissionRows($width, max(1, $height - 3));
        } else {
            $this->setMaxVisibleLines(max(1, min(7, intdiv($height, 4))));
            $editor = parent::render($context->withColumns($inner));
            $rows = [];
            if ($this->menu) {
                $rows = $this->menu->render($width, max(1, $height - count($editor) - 5));
            } elseif ($height >= 7) {
                $rows[] = '  '.$this->hint($inner);
            }
            if ($this->getText() === '' && $this->isFocused()) {
                $placeholder = match ($this->menu?->kind) {
                    'history' => '输入关键词查找历史…',
                    'resume' => '按标题或会话 ID 查找…',
                    default => $this->started ? '继续补充要求，Alt+Enter 加入队列' : 'Ask Hao Code to do anything',
                };
                $editor[1] = AnsiUtils::cursorMarker().Ink::MUTED.Ink::clip($placeholder, $inner);
            }
            foreach ($editor as $i => $line) {
                if ($i === 0 || $i === count($editor) - 1) {
                    if ($height > 4) {
                        $rows[] = '  '.Ink::LINE.$line;
                    }
                } else {
                    $rows[] = ($i === 1 ? Ink::SKY.'› '.Ink::RESET : '  ').$line;
                }
            }
        }
        if ($height >= 12 && count($rows) < $height - 5 && !$this->menu) {
            $rows[] = '';
        }
        if (count($rows) < $height - 1) {
            $rows[] = $this->footer($width);
        }
        $rows = array_slice($rows, -$height);
        return array_map(static fn ($line) => $pad.Ink::clip($line, $width), $rows);
    }

    private function hint(int $width): string
    {
        if ($this->status !== '') {
            return Ink::AMBER.$this->status;
        }
        if ($this->images) {
            $names = implode(', ', array_map('basename', $this->images));
            return Ink::SKY.'附件 × '.count($this->images).Ink::MUTED.'  ·  Ctrl+C 移除  ·  '.Ink::one($names);
        }
        if ($this->started !== null) {
            $elapsed = microtime(true) - $this->started;
            $spinner = mb_substr('⠋⠙⠹⠸⠼⠴⠦⠧⠇⠏', (int) ($elapsed * 10) % 10, 1);
            $left = Ink::SKY.$spinner.' Working'.Ink::MUTED.'  '.(int) $elapsed.'s  ·  第 '.max(1, $this->turn).' 轮';
            if ($this->pending) {
                $left .= Ink::AMBER.'  ·  等待 '.$this->pending;
            }
            return Ink::split($left, Ink::MUTED.'Enter 引导  ·  Alt+Enter 排队  ·  Esc 中断', $width);
        }
        if ($this->session->sideContext !== null) {
            return Ink::LILAC.'临时旁聊  ·  Ctrl+/ 返回主会话  ·  Ctrl+C 关闭';
        }
        $left = Ink::SKY.Ink::BOLD.'Message'.Ink::RESET.Ink::MUTED.'  ·  Enter 发送  ·  Ctrl+J 换行';
        $right = $this->session->mode === 'lightweight'
            ? '输入 / 查看命令  ·  Ctrl+R 搜索历史'
            : ($this->session->history ? 'Ctrl+O 工具详情  ·  PgUp 历史' : '输入 / 查看命令  ·  @ 引用文件');
        return Ink::split($left, Ink::MUTED.$right, $width);
    }

    private function permissionRows(int $width, int $height): array
    {
        $event = $this->approval;
        $lines = [Ink::AMBER.'◆  允许执行 '.Ink::BOLD.Ink::one($event['name']).Ink::RESET.Ink::AMBER.'？'];
        $body = [];
        foreach ($event['input'] as $key => $value) {
            $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $color = match ($key) {
                'old_string' => Ink::RED, 'new_string', 'content' => Ink::MINT, default => Ink::RESET,
            };
            $row = Ink::MUTED.Ink::one((string) $key).'  '.$color.Ink::clean($text);
            array_push($body, ...TextWrapper::wrapTextWithAnsi($row, max(2, $width - 2)));
        }
        $limit = min(14, max(1, $height - 3));
        $this->approvalOffset = max(0, min($this->approvalOffset, count($body) - $limit));
        foreach (array_slice($body, $this->approvalOffset, $limit) as $line) {
            $lines[] = '  '.$line;
        }
        if (count($body) > $limit) {
            $lines[] = Ink::MUTED.'  PgUp/PgDn  '.($this->approvalOffset + 1).'–'.($this->approvalOffset + $limit).'/'.count($body);
        }
        $lines[] = ($this->allow ? Ink::SELECT : '').' Y 允许一次 '.Ink::RESET.'  '
            .(!$this->allow ? Ink::SELECT : '').' N 拒绝 '.Ink::RESET.Ink::MUTED.'    ← → 选择  ·  Enter 确认  ·  Esc 中断';
        return $lines;
    }

    private function footer(int $width): string
    {
        $mode = $this->session->sideContext === null ? Ink::mode($this->session->mode) : Ink::LILAC.'Side · 无工具'.Ink::RESET;
        $divider = Ink::LINE.' │ '.Ink::RESET;
        $model = Ink::SKY.'✦ '.Ink::one($this->session->model).Ink::RESET;
        $repo = Ink::MUTED.Ink::clip(Ink::one(basename($this->session->cwd)), min(22, max(5, intdiv($width, 4))));
        $context = $this->session->usage['last_turn_input_tokens'] ?? 0;
        $remaining = $width - AnsiUtils::visibleWidth($repo.$divider.$divider.$divider.$model.$mode) - 2;
        $title = $this->session->title ?: 'New session';
        $chat = $remaining >= 10 ? $divider.Ink::SKY.'◇ '.Ink::MUTED.Ink::clip(Ink::one($title), min(32, $remaining)) : '';
        $left = ($width >= 35 ? $repo.$chat.$divider : '').$mode.$divider.$model;
        return Ink::split($left, $context ? Ink::MUTED.number_format($context).' tokens' : '', $width);
    }
}
