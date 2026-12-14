<?php

declare(strict_types=1);

namespace HaoCodeCli\Terminal;

use HaoCodeCli\Runtime\Session;
use Symfony\Component\Tui\Ansi\TextWrapper;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

final class Transcript extends AbstractWidget implements VerticallyExpandableInterface
{
    private bool $expanded = true;
    private array $items = [];
    private array $tools = [];
    private array $rendered = [];
    private int $lastWidth = 0;
    private int $offset = 0;
    private ?int $planOffset = null;
    private bool $details = false;
    private MarkdownWidget $markdown;

    public function __construct(private Session $session)
    {
        $this->markdown = new MarkdownWidget();
        $this->load($session);
    }

    public function load(Session $session): void
    {
        $this->session = $session;
        $this->items = $this->tools = $this->rendered = [];
        $this->offset = 0;
        foreach ($session->history as $event) {
            $this->append($event);
        }
        $this->endTools();
        $this->invalidate();
    }

    public function expandVertically(bool $expand): static
    {
        $this->expanded = $expand;
        $this->invalidate();
        return $this;
    }

    public function isVerticallyExpanded(): bool
    {
        return $this->expanded;
    }

    public function scroll(int $rows): void
    {
        if ($this->planOffset !== null) {
            $this->planOffset = max(0, min(count($this->rendered['plan'] ?? []), $this->planOffset - $rows));
        } else {
            $this->offset = max(0, $this->offset + $rows);
        }
        $this->invalidate();
    }

    public function readingPlan(): bool
    {
        return $this->planOffset !== null;
    }

    public function togglePlanView(): void
    {
        $this->planOffset = $this->readingPlan() ? null : 0;
        unset($this->rendered['plan']);
        $this->invalidate();
    }

    public function toggleDetails(): bool
    {
        $this->details = !$this->details;
        $this->rendered = [];
        $this->invalidate();
        return $this->details;
    }

    public function notice(string $text, bool $error = false): void
    {
        $this->append(['type' => $error ? 'error' : 'notice', 'text' => $text]);
    }

    public function append(array $event): void
    {
        $last = array_key_last($this->items);
        switch ($event['type']) {
            case 'text': case 'thinking':
                if ($last !== null && $this->items[$last]['type'] === $event['type']) {
                    $this->items[$last]['text'] .= $event['text'];
                    unset($this->rendered[$last]);
                    $this->invalidate();
                    return;
                }
                break;
            case 'tool_start':
                $this->tools[$event['id']] = count($this->items);
                break;
            case 'tool_result':
                $i = $this->tools[$event['id']] ?? null;
                if ($i !== null) {
                    $this->items[$i]['result'] = $event;
                    unset($this->rendered[$i], $this->tools[$event['id']]);
                    $this->invalidate();
                }
                return;
            case 'user': case 'notice':
                $this->offset = 0;
                break;
            case 'error': case 'cancelled': case 'result':
                $this->endTools();
                if ($event['type'] === 'result') {
                    return;
                }
                break;
            default: return;
        }
        $this->items[] = $event;
        $this->invalidate();
    }

    private function endTools(): void
    {
        foreach ($this->tools as $i) {
            $this->items[$i]['result'] = ['error' => true, 'output' => '已中断'];
            unset($this->rendered[$i]);
        }
        $this->tools = [];
        $this->invalidate();
    }

    public function render(RenderContext $context): array
    {
        $rows = $context->getRows();
        $columns = $context->getColumns();
        if ($rows < 1 || $columns < 1) {
            return [];
        }
        $margin = $columns >= 88 ? 3 : ($columns >= 36 ? 1 : 0);
        $width = $columns - $margin * 2;
        if ($width !== $this->lastWidth) {
            $this->rendered = [];
            $this->lastWidth = $width;
        }
        if ($this->planOffset !== null) {
            $plan = $this->session->history[array_key_last($this->session->history)];
            $lines = $this->rendered['plan'] ??= $this->block($plan, $context->withColumns(max(2, $width - 2)));
            $page = max(1, $rows - 1);
            $this->planOffset = min($this->planOffset, max(0, count($lines) - $page));
            $title = Ink::split(Ink::LILAC.'计划全文  ·  '.($this->planOffset + 1).'/'.count($lines),
                Ink::MUTED.'↑↓ 移动  ·  PgUp/PgDn 翻页  ·  Esc 返回审阅', $width);
            $lines = [$title, ...array_slice($lines, $this->planOffset, $page)];
        } elseif (!$this->items) {
            $lines = Welcome::render($this->session, $width, $rows);
            if ($rows > count($lines) + 1) {
                array_unshift($lines, '');
            }
        } else {
            // Only materialize the visible tail. Completed Markdown stays cached while streaming.
            $lines = [''];
            for ($i = count($this->items) - 1; $i >= 0 && count($lines) < $rows + $this->offset; --$i) {
                $block = $this->rendered[$i] ??= $this->block($this->items[$i], $context->withColumns(max(2, $width - 2)));
                $lines = [...$block, ...$lines];
            }
            $this->offset = min($this->offset, max(0, count($lines) - $rows));
            $lines = array_slice($lines, max(0, count($lines) - $rows - $this->offset), $rows);
            if ($this->offset > 0) {
                $lines[$rows - 1] = Ink::SKY.'↓  '.$this->offset.' 行  ·  PgDn 返回下方';
            }
        }
        $pad = str_repeat(' ', $margin);
        $out = array_map(static fn ($line) => $pad.Ink::clip($line, $width), array_slice($lines, 0, $rows));
        return array_pad($out, $rows, '');
    }

    private function block(array $event, RenderContext $context): array
    {
        $width = $context->getColumns();
        $text = Ink::clean($event['text'] ?? '');
        if ($event['type'] === 'tool_start') {
            return $this->tool($event, $width);
        }
        [$prefix, $color] = match ($event['type']) {
            'user' => [Ink::SKY.'› ', Ink::BOLD],
            'text' => [Ink::RESET.'● ', ''],
            'thinking' => [Ink::LILAC.'✧ ', Ink::MUTED],
            'error' => [Ink::RED.'× ', Ink::RED],
            'cancelled' => [Ink::AMBER.'■ ', Ink::MUTED],
            default => [Ink::SKY.'◇ ', ''],
        };
        if ($event['type'] === 'cancelled') {
            $text = '已中断';
        }
        if (!$this->details && $event['type'] === 'thinking') {
            $text = '思考  ·  '.Ink::clip(Ink::one($text), max(1, $width - 10));
        }
        if ($event['type'] === 'text' && $width > 8) {
            try {
                $body = $this->markdown->setText($text)->render($context);
            } catch (\Throwable) {
                // An unfinished table or code span must not break a streaming turn.
                $body = TextWrapper::wrapTextWithAnsi($text, $width);
            }
        } else {
            $body = TextWrapper::wrapTextWithAnsi($text, $width);
        }
        $lines = [''];
        foreach ($body as $i => $line) {
            $lines[] = ($i === 0 ? $prefix.Ink::RESET : '  ').$color.$line.Ink::RESET;
        }
        return $lines;
    }

    private function tool(array $event, int $width): array
    {
        $input = $event['input'];
        $result = $event['result'] ?? null;
        $color = !$result ? Ink::AMBER : ($result['error'] ? Ink::RED : Ink::MINT);
        $path = $input['file_path'] ?? $input['path'] ?? '';
        $hint = $input['command'] ?? $input['pattern'] ?? $path;
        $hint = is_string($hint) ? str_replace($this->session->cwd.'/', '', Ink::one($hint)) : '';
        $time = isset($result['ms']) ? '  ·  '.$result['ms'].' ms' : '';
        $lines = [Ink::LINE.'└ '.$color.'• '.Ink::RESET.Ink::BOLD.Ink::one($event['name']).Ink::RESET.'  '.Ink::MUTED.$hint.$time];
        $max = $this->details ? 180 : 6;
        $detail = [];
        if ($result && !$result['error']) {
            foreach (['old_string' => '-', 'new_string' => '+', 'content' => '+', 'patch' => ''] as $key => $prefix) {
                if (!is_string($input[$key] ?? null)) {
                    continue;
                }
                foreach (explode("\n", rtrim(Ink::clean($input[$key])), $max + 1) as $line) {
                    $line = $prefix.$line;
                    $shade = match ($line[0] ?? '') {
                        '+' => "\033[48;5;22;38;5;157m",
                        '-' => "\033[48;5;52;38;5;217m",
                        default => Ink::MUTED,
                    };
                    $detail[] = $shade.Ink::clip($line, max(1, $width - 2), true);
                }
            }
        }
        if ($result && ($this->details || $result['error'] || $event['name'] === 'Bash')) {
            foreach (explode("\n", trim(Ink::clean($result['output'])), $max + 1) as $line) {
                $detail[] = ($result['error'] ? Ink::RED : Ink::MUTED).$line;
            }
        }
        foreach (array_slice($detail, 0, $max) as $line) {
            $lines[] = Ink::LINE.'  │ '.$line;
        }
        if (count($detail) > $max) {
            $lines[] = Ink::MUTED.($this->details ? '  ╰ … 预览已截断' : '  ╰ … Ctrl+O 展开');
        }
        return $lines;
    }
}
