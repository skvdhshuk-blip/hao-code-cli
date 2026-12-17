<?php

declare(strict_types=1);

namespace HaoCodeCli\Terminal;

use HaoCodeCli\Runtime\Session;

final class Menu
{
    public const FILE_REFERENCE = '/(?<!\S)@(?:"[^"\r\n]*|[^\s"]*)$/uD';

    private const COMMANDS = [
        'help' => '快捷键和命令', 'model' => '选择模型或输入模型名',
        'permission' => '切换权限模式', 'plan' => '切换只读计划模式',
        'context' => '查看会话和用量', 'review' => '审查本地 Git 改动',
        'doctor' => '离线检查模型环境，不显示密钥',
        'goal' => '按目标持续执行，有进展时继续自检，直到完成或停滞',
        'resume' => '打开工作区会话', 'continue' => '继续最近的会话',
        'new' => '新建会话', 'clear' => '清空界面并开始新会话',
        'steer' => '引导当前任务', 'queue' => '添加后续消息',
        'tasks' => '查看当前任务，取回排队输入', 'retry' => '重试失败或中断的请求',
        'btw' => '临时旁聊，不打断主任务',
        'image' => '为下一条消息附加本地图片',
        'exit' => '退出 Hao Code',
    ];
    private const TITLES = [
        'command' => '命令', 'file' => '工作区', 'resume' => '会话',
        'permission' => '权限', 'model' => '模型', 'history' => '搜索输入历史',
        'confirm' => '允许自动执行命令和修改文件？', 'tasks' => '当前任务与队列',
        'plan' => '计划审阅  ·  Ctrl+O 查看全文',
    ];
    public int $index = 0;
    private array $source;

    /** @param list<array{string,string,string}> $items Label, hint, value */
    public function __construct(public readonly string $kind, public array $items)
    {
        $this->source = $items;
    }

    public function filter(string $query): void
    {
        $this->items = array_values(array_filter($this->source, static fn ($item) =>
            mb_stripos($item[0], $query) !== false || mb_stripos($item[2], $query) !== false));
        $this->index = 0;
    }

    public static function commands(Session $session): array
    {
        if ($session->sideContext !== null) {
            return ['parent' => '返回主会话', 'context' => '旁聊用量', 'retry' => '重试', 'help' => '快捷键'];
        }
        return $session->mode === 'lightweight'
            ? array_diff_key(self::COMMANDS, array_flip(['image', 'permission', 'review', 'plan', 'goal']))
            : self::COMMANDS;
    }

    public static function suggest(string $draft, Session $session): ?self
    {
        $items = [];
        if (preg_match('~^/([a-z]*)$~D', $draft, $match)) {
            foreach (self::commands($session) as $name => $hint) {
                if (str_starts_with($name, $match[1])) {
                    $items[] = ['/'.$name, $hint, '/'.$name];
                }
            }
            return $items ? new self('command', $items) : null;
        }
        if ($session->mode === 'lightweight' || !preg_match(self::FILE_REFERENCE, $draft, $match)) {
            return null;
        }
        $token = ltrim(substr($match[0], 1), '"');
        $cwd = $session->cwd;
        $slash = strrpos($token, '/');
        $dir = $slash === false ? '' : substr($token, 0, $slash + 1);
        if (preg_match('~(^|/)(?:\.|vendor/|node_modules/|/)~', $dir)) {
            return null;
        }
        $path = realpath($cwd.'/'.$dir);
        if (!$path || !is_dir($path) || rtrim($path, '/').'/' !== rtrim($cwd, '/').'/'.$dir) {
            return null;
        }
        foreach (@scandir($path) ?: [] as $name) {
            if ($name[0] === '.' || in_array($name, ['vendor', 'node_modules'], true)
                || str_contains($name, '"') || Ink::one($name) !== $name
                || is_link($path.'/'.$name) || mb_stripos($name, substr($token, strlen($dir))) === false) {
                continue;
            }
            $folder = is_dir($path.'/'.$name);
            $item = $dir.$name.($folder ? '/' : '');
            $items[] = [$item, $folder ? '目录' : '', $item];
            if (count($items) >= 100) {
                break;
            }
        }
        return $items ? new self('file', $items) : null;
    }

    /** @param 'permission'|'confirm'|'model'|'history'|'resume' $kind */
    public static function picker(string $kind, Session $session): self
    {
        $items = match ($kind) {
            'permission' => [
                ['Ask', '修改文件、执行命令前确认', 'ask'],
                ['Auto edit', '自动编辑，执行命令前确认', 'auto'],
                ['Plan', '只开放读取和搜索工具', 'plan'],
                ['Full access', '自动编辑和执行命令', 'full'],
            ],
            'model' => array_values(array_map(fn ($m) => [$m, $session->options->connection($m)['provider'], $m],
                array_unique([$session->model, ...$session->options->models()]))),
            'confirm' => [['取消', '保留当前模式', ''], ['允许', '仅当前会话', 'full']],
            'resume' => array_map(fn ($s) => [$s['title'], date('m-d H:i', strtotime($s['updatedAt'])), $s['sessionId']],
                Session::listing($session->cwd, $session->mode === 'lightweight' ? true : null)),
            'history' => self::prompts($session),
        };
        $menu = new self($kind, $items);
        $current = match ($kind) {
            'model' => $session->model, 'permission' => $session->mode,
            'resume' => $session->id, default => '',
        };
        $menu->index = array_search($current, array_column($items, 2), true) ?: 0;
        return $menu;
    }

    private static function prompts(Session $session): array
    {
        $items = [];
        foreach (array_reverse($session->history) as $event) {
            if ($event['type'] === 'user') {
                $text = $event['text'];
                $items[$text] = [$text, '', $text];
            }
        }
        return array_values($items);
    }

    public function move(int $delta): void
    {
        $size = max(1, count($this->items));
        $this->index = ($this->index + $delta + $size) % $size;
    }

    public function render(int $width, int $height): array
    {
        if ($height < 1) {
            return [];
        }
        $count = count($this->items);
        $size = max(1, min(7, $height - 1));
        $start = max(0, $this->index - $size + 1);
        $hint = $this->kind === 'tasks' ? '↑↓ 选择  ·  Enter 取回排队消息  ·  Esc 关闭' : '↑↓ 选择  ·  Enter 确认  ·  Esc 关闭';
        $lines = [Ink::split(Ink::SKY.self::TITLES[$this->kind].Ink::MUTED.($count ? '  '.($this->index + 1).'/'.$count : ''),
            Ink::MUTED.$hint, $width)];
        if (!$count) {
            $lines[] = Ink::MUTED.'  未找到记录';
        }
        foreach (array_slice($this->items, $start, $size) as $i => [$label, $hint]) {
            $active = $this->index === $start + $i;
            $name = Ink::one($label);
            $hint = Ink::one($hint);
            $line = $hint && $width > 30
                ? Ink::clip($name, min($width - 15, max(14, mb_strwidth($name))), true).($active ? Ink::SELECT : Ink::MUTED).'  '.$hint
                : $name;
            $lines[] = ($active ? Ink::SELECT.' › ' : '   ').Ink::clip($line, $width - 3, $active);
        }
        return $height === 1 ? [$lines[1]] : $lines;
    }
}
