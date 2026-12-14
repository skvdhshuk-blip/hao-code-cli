<?php

declare(strict_types=1);

namespace HaoCodeCli\Terminal;

use HaoCodeCli\Options;
use HaoCodeCli\Runtime\Run;
use HaoCodeCli\Runtime\Session;
use Revolt\EventLoop;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Input\KeyParser;
use Symfony\Component\Tui\Tui;

final class Chat
{
    private Session $session;
    private Composer $editor;
    private Transcript $transcript;
    private KeyParser $keys;
    private ?Run $run = null;
    private string $previousMode = 'ask';
    private array $steering = [];
    private array $queued = [];
    private string $draft = '';
    private ?int $historyIndex = null;
    private float $lastInterrupt = 0;
    private ?string $spinner = null;
    private ?self $side = null;
    private int $completed = 0;
    private bool $editDraft = false;
    private ?array $request = null;

    public function __construct(
        private readonly Options $options,
        private readonly Tui $ui = new Tui(),
        private readonly ?self $parent = null,
    ) {
        $this->session = $parent ? $parent->session->side($parent->completed)
            : Session::open($options, $options->cwd, $options->session);
        $this->completed = count($this->session->history);
        $this->editor = new Composer();
        $this->editor->session = $this->session;
        $this->editor->images = $parent ? [] : $options->images;
        $this->transcript = new Transcript($this->session);
        $this->keys = new KeyParser();
        if (!$parent) {
            $this->show();
            $ui->addListener($this->onInput(...), 100);
        } else {
            $this->transcript->notice('临时旁聊  ·  主会话独立运行，回答仅保留在这里。');
        }
        $this->editor->onChange(function (): void {
            $this->historyIndex = null;
            $this->editor->status = '';
            $text = $this->editor->getText();
            if (in_array($this->editor->menu?->kind, ['history', 'resume'], true)) {
                $this->editor->menu->filter($text);
            } else {
                $this->editor->menu = Menu::suggest($text, $this->session);
            }
        });
        if (!$parent && $options->session === 'pick') {
            $this->picker('resume');
        }
    }

    public function run(): int
    {
        $signals = [];
        if (function_exists('pcntl_signal')) {
            foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
                $signals[] = EventLoop::onSignal($signal, $this->ui->stop(...));
            }
        }
        try {
            if (trim($this->options->prompt) !== '') {
                EventLoop::defer(function (): void {
                    try {
                        $this->submit($this->options->prompt);
                    } catch (\Throwable $error) {
                        $this->transcript->notice($error->getMessage(), true);
                    }
                    $this->refresh();
                });
            }
            $this->ui->run();
            while ($this->editDraft) {
                $this->editDraft = false;
                $this->editor->editExternally();
                $this->ui->requestRender(true);
                $this->ui->run();
            }
        } finally {
            foreach ($signals as $id) {
                EventLoop::cancel($id);
            }
            $this->side?->run?->close();
            $this->steering = $this->queued = [];
            $this->run?->close();
        }
        return 0;
    }

    private function show(): void
    {
        $this->ui->clear()->add($this->transcript)->add($this->editor)->setFocus($this->editor);
        $this->refresh();
    }

    private function showSide(string $question = ''): void
    {
        $this->side ??= new self($this->options, $this->ui, $this);
        $this->side->show();
        if ($question !== '') {
            $this->side->submit($question);
        }
    }

    private function refresh(): void
    {
        if ($this->editor->menu?->kind === 'tasks') {
            $this->tasks($this->editor->menu->index);
        }
        $this->editor->invalidate();
        $this->ui->requestRender();
    }

    private function onInput(InputEvent $event): void
    {
        if ($this->side && $this->ui->getFocus() === $this->side->editor) {
            $this->side->onInput($event);
            return;
        }
        $data = $event->getData();
        $this->keys->setKittyProtocolActive($this->ui->getTerminal()->isKittyProtocolActive());
        if ($this->keys->isKeyRelease($data)) {
            $event->stopPropagation();
            return;
        }
        $key = match ($data) {
            "\n" => 'ctrl+j',
            "\x1f" => 'ctrl+/',
            default => $this->keys->parse($data)['key'] ?? '',
        };
        try {
            if (!$this->key($key)) {
                return;
            }
        } catch (\Throwable $error) {
            $this->transcript->notice($error->getMessage(), true);
        }
        $event->stopPropagation();
        if ($this->ui->isRunning()) {
            $this->refresh();
        }
    }

    private function key(string $key): bool
    {
        $input = $this->editor;
        $menu = $input->menu;
        $text = $input->getText();
        if ($this->transcript->readingPlan()) {
            $page = max(1, $this->ui->getTerminal()->getRows() - 2);
            match ($key) {
                'escape', 'ctrl+o', 'ctrl+c', 'enter' => $this->togglePlanView(),
                'up', 'k' => $this->transcript->scroll(1),
                'down', 'j' => $this->transcript->scroll(-1),
                'page_up', 'home' => $this->transcript->scroll($key === 'home' ? PHP_INT_MAX : $page),
                'page_down', 'end' => $this->transcript->scroll($key === 'end' ? -PHP_INT_MAX : -$page),
                default => null,
            };
            return true;
        }
        if ($key === 'ctrl+c') {
            if ($this->run) {
                $this->cancel();
            } elseif ($this->parent && $text === '') {
                $this->parent->side = null;
                $this->parent->show();
            } elseif (microtime(true) - $this->lastInterrupt < 1.5) {
                $this->ui->stop();
            } else {
                $input->menu = null;
                $input->images = [];
                $input->draft('');
                $this->lastInterrupt = microtime(true);
                $input->status = '再按一次 Ctrl+C 退出';
            }
            return true;
        }
        $this->lastInterrupt = 0;
        if ($input->approval !== null) {
            switch ($key) {
                case 'left': case 'right': case 'up': case 'down': case 'tab':
                    $input->allow = !$input->allow;
                    break;
                case 'page_up': $input->approvalOffset -= 5; break;
                case 'page_down': $input->approvalOffset += 5; break;
                case 'escape': $this->cancel(); break;
                case 'y': case 'Y': case 'n': case 'N': case 'enter':
                    $allow = $key === 'enter' ? $input->allow : strtolower($key) === 'y';
                    $this->run->decide($input->approval['id'], $allow);
                    if (!$allow) {
                        $this->transcript->notice('已拒绝 '.$input->approval['name']);
                    }
                    $input->approval = null;
            }
            return true;
        }
        if ($key === 'ctrl+t' && (!$menu || $menu->kind === 'tasks')) {
            if ($menu) {
                $input->menu = null;
            } else {
                $this->tasks();
            }
            return true;
        }
        if ($menu?->kind === 'plan') {
            if ($key === 'ctrl+o') {
                $this->togglePlanView();
                return true;
            }
            if ($key === 'tab') {
                $menu->move(1);
                return true;
            }
            if (!in_array($key, ['up', 'down', 'escape', 'enter'], true)) {
                $input->menu = $menu = null;
            }
        }
        if ($menu) {
            switch ($key) {
                case 'escape':
                    $input->menu = null;
                    if ($menu->kind === 'history') {
                        $input->draft($this->draft);
                    } elseif ($menu->kind === 'resume') {
                        $input->draft('');
                    }
                    return true;
                case 'up': case 'down':
                    $menu->move($key === 'up' ? -1 : 1);
                    return true;
                case 'enter': case 'tab':
                    $this->choose($menu, $key === 'tab');
                    return true;
            }
            if (!in_array($menu->kind, ['file', 'command', 'history', 'resume'], true)) {
                return true;
            }
            if (in_array($menu->kind, ['history', 'resume'], true)) {
                return $key === 'alt+enter';
            }
        }
        switch ($key) {
            case 'ctrl+d':
                if ($text !== '') {
                    return false;
                }
                $this->parent ? $this->parent->show() : $this->ui->stop();
                break;
            case 'ctrl+/':
                $this->parent ? $this->parent->show() : $this->showSide();
                break;
            case 'escape':
                if ($this->run) {
                    $this->cancel();
                } else {
                    $this->transcript->scroll(-PHP_INT_MAX);
                    $input->status = '';
                }
                break;
            case 'enter': case 'alt+enter':
                if (trim($text) !== '' || $input->images) {
                    $this->submit($text, $key === 'alt+enter');
                }
                break;
            case 'page_up': case 'page_down':
                $page = max(1, $this->ui->getTerminal()->getRows() - 8);
                $this->transcript->scroll($key === 'page_up' ? $page : -$page);
                break;
            case 'ctrl+o':
                $input->status = $this->transcript->toggleDetails() ? '已展开工具和思考详情' : '已折叠详情';
                break;
            case 'alt+up': case 'shift+left':
                if ($this->queued) {
                    $this->takeBack(array_key_last($this->queued));
                }
                break;
            case 'ctrl+r':
                $this->draft = $text;
                $input->draft('');
                $this->picker('history');
                break;
            case 'ctrl+g':
                if ($this->parent || $this->run || $this->side?->run) {
                    $input->status = '请在主会话空闲时打开外部编辑器';
                } else {
                    $this->editor->menu = null;
                    $this->editDraft = true;
                    $this->ui->stop();
                }
                break;
            case 'alt+m': case 'shift+tab':
                if ($this->session->mode === 'lightweight') {
                    $input->status = '当前是纯文字对话，不调用工具';
                } elseif ($this->run) {
                    $input->status = '请等待当前任务结束后再调整权限';
                } elseif ($key === 'alt+m') {
                    $this->permission(match ($this->session->mode) {
                        'ask' => 'auto', 'auto' => 'full', default => 'ask',
                    });
                } else {
                    $this->togglePlan();
                }
                break;
            case 'up': case 'down':
                if (str_contains($text, "\n") && $this->historyIndex === null) {
                    return false;
                }
                $this->history($key === 'up' ? -1 : 1);
                break;
            case 'tab': break;
            default: return false;
        }
        return true;
    }

    private function history(int $delta): void
    {
        $history = array_column(array_filter($this->session->history, fn ($e) => $e['type'] === 'user'), 'text');
        if ($this->historyIndex === null) {
            $this->draft = $this->editor->getText();
            $this->historyIndex = count($history);
        }
        $this->historyIndex = max(0, min(count($history), $this->historyIndex + $delta));
        $this->editor->draft($history[$this->historyIndex] ?? $this->draft);
    }

    /** @param 'permission'|'confirm'|'model'|'history'|'resume' $kind */
    private function picker(string $kind): void
    {
        $this->editor->menu = Menu::picker($kind, $this->session);
    }

    private function tasks(int $selected = 0): void
    {
        $active = $this->run !== null;
        $items = [[$active ? $this->request['text'] : '当前没有运行中的任务', $active ? '运行中' : '空闲', 'active']];
        foreach ($this->steering as $text) {
            $items[] = [$text, '等待引导', 'steering'];
        }
        foreach ($this->queued as $i => $text) {
            $items[] = [$text, '排队 #'.($i + 1), (string) $i];
        }
        if ($this->side) {
            $items[] = [$this->side->session->title ?: '临时旁聊', $this->side->run ? '旁聊运行中' : '进入旁聊', 'side'];
        }
        $this->editor->menu = new Menu('tasks', $items);
        $this->editor->menu->index = min($selected, count($items) - 1);
    }

    private function takeBack(int $i): void
    {
        [$text] = array_splice($this->queued, $i, 1);
        $this->editor->draft(trim($text."\n".$this->editor->getText()));
        $this->updatePending();
    }

    private function choose(Menu $menu, bool $tab): void
    {
        $value = $menu->items[$menu->index][2] ?? null;
        $this->editor->menu = null;
        if ($menu->kind === 'resume') {
            $this->editor->draft('');
        }
        if ($value === null) {
            if ($menu->kind === 'history') {
                $this->editor->draft($this->draft);
            }
            return;
        }
        switch ($menu->kind) {
            case 'tasks':
                if ($value === 'side') {
                    $this->showSide();
                } elseif (ctype_digit($value) && isset($this->queued[$value])) {
                    $this->takeBack((int) $value);
                }
                break;
            case 'command':
                if ($tab || in_array($value, ['/steer', '/queue', '/image', '/goal'], true)) {
                    $this->editor->draft($value.' ');
                } else {
                    $this->submit($value);
                }
                break;
            case 'file':
                $text = $this->editor->getText();
                $before = preg_replace(Menu::FILE_REFERENCE, '', $text);
                $complete = $tab && str_ends_with($value, '/');
                $path = preg_match('/\s/u', $value) ? '"'.$value.($complete ? '' : '"') : $value;
                $this->editor->draft($before.'@'.$path.($complete ? '' : ' '));
                if ($complete) {
                    $this->editor->menu = Menu::suggest($this->editor->getText(), $this->session);
                }
                break;
            case 'resume': $this->open($value); break;
            case 'history': $this->editor->draft($value); break;
            case 'model': $this->session->model = $value; break;
            case 'plan':
                if ($value === 'apply') {
                    $this->permission('ask');
                    $this->start('请按照刚才确认的计划开始实施。');
                } elseif ($value === 'revise') {
                    $this->editor->draft('请调整计划，');
                }
                break;
            case 'permission': $this->permission($value); break;
            case 'confirm':
                if ($value === 'full') {
                    $this->session->mode = 'full';
                }
        }
    }

    private function open(?string $id): void
    {
        $options = clone $this->options;
        $options->lightweight = $this->session->mode === 'lightweight';
        $options->images = [];
        $this->session = Session::open($options, $options->cwd, $id);
        $this->request = null;
        $this->completed = count($this->session->history);
        $this->side?->run?->close();
        $this->side = null;
        $this->previousMode = 'ask';
        $this->editor->session = $this->session;
        $this->editor->images = [];
        $this->transcript->load($this->session);
        $this->historyIndex = null;
    }

    private function permission(string $mode): void
    {
        if (!isset(Options::MODES[$mode])) {
            throw new \InvalidArgumentException('可选权限  ask / auto / plan / full');
        }
        if ($mode === 'full' && $this->session->mode !== 'full') {
            $this->picker('confirm');
            return;
        }
        if ($mode === 'plan' && $this->session->mode !== 'plan') {
            $this->previousMode = $this->session->mode;
        }
        $this->session->mode = $mode;
    }

    private function togglePlan(): void
    {
        $this->permission($this->session->mode === 'plan' ? $this->previousMode : 'plan');
    }

    private function togglePlanView(): void
    {
        $this->transcript->togglePlanView();
        if ($this->transcript->readingPlan()) {
            $this->ui->clear()->add($this->transcript);
        } else {
            $this->show();
        }
    }

    private function submit(string $text, bool $queue = false): void
    {
        $this->editor->status = '';
        $this->editor->menu = null;
        $this->historyIndex = null;
        $this->editor->draft('');
        if (preg_match('~^/([a-z]+)(?:\s+(.*))?$~suD', trim($text), $match)) {
            $command = $match[1];
            $arg = trim($match[2] ?? '');
            if ($this->session->mode === 'lightweight' && in_array($command, ['image', 'permission', 'review', 'plan', 'goal'], true)) {
                $this->editor->status = '当前是纯文字对话，不调用工具';
                return;
            }
            if ($this->parent && !in_array($command, ['context', 'steer', 'queue', 'retry', 'tasks'], true)) {
                if ($command === 'parent') {
                    $this->parent->show();
                } else {
                    $this->transcript->notice('/parent 返回主会话  ·  /context 查看用量  ·  Ctrl+C 关闭旁聊');
                }
                return;
            }
            if (in_array($command, ['btw', 'side'], true)) {
                $this->showSide($arg);
                return;
            }
            if ($this->run && !in_array($command, ['help', 'context', 'doctor', 'steer', 'queue', 'tasks', 'exit'], true)) {
                $this->editor->status = '任务运行中，按 Esc 中断';
                $this->editor->draft($text);
                return;
            }
            switch ($command) {
                case 'exit': case 'quit': $this->ui->stop(); return;
                case 'tasks': $this->tasks(); return;
                case 'retry':
                    if (!$this->request) {
                        $this->editor->status = '没有需要重试的请求';
                    } elseif ($this->request['tool']) {
                        $this->editor->draft($this->request['text']);
                        $this->editor->images = $this->request['images'];
                        $this->editor->status = '上次运行已调用工具，请先核对再发送';
                    } elseif ($this->request['recorded'] && $this->session->sdkId !== null) {
                        // The SDK persists user input before the model request. Continue that
                        // message instead of replaying its text and attachments a second time.
                        $this->start('请继续完成上一条未完成的请求，沿用原来的输入和要求。');
                    } else {
                        $this->editor->images = $this->request['images'];
                        $this->start($this->request['text']);
                    }
                    return;
                case 'help':
                    $commands = Menu::commands($this->session);
                    $this->transcript->notice("Enter 发送或引导  ·  Alt+Enter 排队  ·  Alt+↑ 撤回排队  ·  Ctrl+J 换行\n"
                        ."↑↓ 输入历史  ·  Ctrl+R 搜索  ·  Ctrl+G 编辑  ·  Ctrl+/ 旁聊\n"
                        .($this->session->mode === 'lightweight' ? '' : "Shift+Tab 计划  ·  Alt+M 权限  ·  Ctrl+O 详情  ·  @ 引用  ·  Tab 补全\n")
                        ."Ctrl+T 任务  ·  PgUp/PgDn 滚动  ·  Esc 关闭或中断  ·  Ctrl+D 退出\n\n"
                        .implode("\n", array_map(fn ($k, $v) => str_pad('/'.$k, 14).$v, array_keys($commands), $commands)));
                    return;
                case 'new': case 'clear': $this->open(null); return;
                case 'continue': $this->open('latest'); return;
                case 'session': case 'resume':
                    $arg === '' ? $this->picker('resume') : $this->open($arg);
                    return;
                case 'model':
                    if ($arg === '') {
                        $this->picker('model');
                    } else {
                        $this->session->model = $arg;
                    }
                    return;
                case 'image':
                    if ($arg === '') {
                        $this->editor->draft('/image ');
                    } else {
                        $this->editor->images[] = $this->options->image(trim(ltrim($arg, '@'), "\"'"));
                    }
                    return;
                case 'permission':
                    $arg === '' ? $this->picker('permission') : $this->permission($arg);
                    return;
                case 'plan': $this->togglePlan(); return;
                case 'doctor':
                    $this->transcript->notice($this->options->diagnostics($this->session->model));
                    return;
                case 'context':
                    $this->transcript->notice($this->session->summary()."\nSession  ".$this->session->id);
                    return;
                case 'review': break;
                case 'goal':
                    if ($arg === '') {
                        $this->editor->draft('/goal ');
                        return;
                    }
                    break;
                case 'steer': case 'queue':
                    if ($arg === '') {
                        $this->editor->draft('/'.$command.' ');
                        return;
                    }
                    $text = $arg;
                    $queue = $command === 'queue';
                    break;
                default:
                    $this->editor->status = '未知命令，输入 /help 查看可用命令';
                    return;
            }
        }
        if ($this->run) {
            if ($queue) {
                $this->queued[] = $text;
            } else {
                $this->steering[] = $text;
                $this->run->steer($text);
            }
            $this->updatePending();
            return;
        }
        $this->start($text);
    }

    private function updatePending(): void
    {
        $this->editor->pending = count($this->steering) + count($this->queued);
    }

    private function start(string $text): void
    {
        $this->request = ['text' => $text, 'images' => $this->editor->images, 'tool' => false, 'recorded' => false];
        try {
            $this->run = new Run($this->session, $text, $this->receive(...), $this->editor->images);
        } catch (\Throwable $error) {
            $this->transcript->notice($error->getMessage(), true);
            $this->editor->draft(trim(implode("\n\n", [$text, ...$this->queued, $this->editor->getText()])));
            $this->queued = [];
            $this->updatePending();
            return;
        }
        $this->editor->images = [];
        $this->editor->started = microtime(true);
        $this->editor->turn = 0;
        $this->spinner = $this->ui->scheduleInterval($this->refresh(...), 0.1);
    }

    private function cancel(): void
    {
        $this->editor->approval = null;
        $this->editor->status = '正在中断…';
        $this->run->cancel();
    }

    private function receive(array $event): void
    {
        $this->transcript->append($event);
        switch ($event['type']) {
            case 'user':
                if (isset($event['kind'])) {
                    $this->request['text'] = $event['text'];
                    $this->request['images'] = [];
                    array_shift($this->steering);
                    $this->updatePending();
                }
                break;
            case 'tool_start':
                $this->request['tool'] = true;
                break;
            case 'turn':
                $this->request['recorded'] = true;
                $this->editor->turn = $event['number'];
                break;
            case 'approval':
                if ($this->side) {
                    $this->show();
                }
                $this->editor->approval = $event;
                $this->editor->allow = false;
                $this->editor->approvalOffset = 0;
                break;
            case 'result': case 'error': case 'cancelled':
                if ($event['type'] === 'result') {
                    $this->completed = count($this->session->history);
                }
                $complete = $event['type'] === 'result' && in_array($event['reason'], ['normal', 'plan_ready'], true);
                $reviewPlan = $complete && $this->session->mode === 'plan'
                    && !str_starts_with(trim($this->request['text']), '/review')
                    && ($this->session->history[$this->completed - 1]['type'] ?? '') === 'text';
                if ($complete) {
                    $this->request = null;
                    if (($event['usage']['goal_status'] ?? '') === 'self_reviewed') {
                        $this->transcript->notice('目标已由模型自检，请核对结果');
                    }
                } elseif ($event['type'] === 'result') {
                    $this->transcript->notice('本轮停止  ·  '.$event['reason'], true);
                }
                $this->run = null;
                $this->editor->started = $this->editor->approval = null;
                $this->editor->status = $complete ? '' : '输入 /retry 重试，或直接发送新消息';
                $this->ui->cancelInterval($this->spinner);
                // Preserve any guidance that arrived after the final SDK poll.
                $this->queued = [...$this->steering, ...$this->queued];
                $this->steering = [];
                if ($this->queued) {
                    if ($event['type'] === 'result' && $event['reason'] === 'normal') {
                        $this->start(array_shift($this->queued));
                    } else {
                        $this->editor->draft(trim(implode("\n\n", $this->queued)."\n".$this->editor->getText()));
                        $this->queued = [];
                    }
                } elseif ($reviewPlan && !$this->editor->menu && $this->editor->getText() === '' && !$this->editor->images) {
                    $this->editor->menu = new Menu('plan', [
                        ['暂不实施', '保留只读模式', 'skip'],
                        ['补充要求', '继续调整计划', 'revise'],
                        ['确认实施', '切换 Ask，修改和命令仍需审批', 'apply'],
                    ]);
                }
                $this->updatePending();
                break;
        }
        $this->refresh();
    }
}
