<?php

declare(strict_types=1);

namespace HaoCodeCli;

use HaoCodeCli\Acp\Server;
use HaoCodeCli\Runtime\Run;
use HaoCodeCli\Runtime\Session;
use HaoCodeCli\Terminal\Chat;
use HaoCodeCli\Terminal\Ink;
use Revolt\EventLoop;

final class Application
{
    public const VERSION = '0.1.0';

    public static function main(array $args): int
    {
        $options = new Options($args);
        return match ($options->command) {
            'version' => self::print('Hao Code CLI '.self::VERSION),
            'doctor' => self::print(Ink::clean($options->diagnostics())),
            'help' => self::print(<<<'HELP'
Hao Code · terminal coding agent

  hao [prompt]               Open the interactive terminal
  hao exec [--json] [text]   Run one prompt or read it from a pipe
  hao exec review [focus]    Review the tracked Git diff using only read tools
  hao acp                    Serve Agent Client Protocol v1 over stdin/stdout
  hao paseo                  Print the local Paseo provider configuration
  hao doctor                 Check the model environment offline without printing secrets
  hao -c                     Continue the most recent chat in this workspace
  hao --session [id]         Pick a previous chat or open a specific one

  -C, --cwd DIR              Set the workspace
  -m, --model ID             Select a model
      --provider TYPE        deepseek | anthropic | openai | openai_chat
      --mode lightweight     New text-only conversation without workspace tools or context
      --image PATH           Attach a local image (repeatable)
      --permission MODE      ask (default) | auto (allow edits) | full | plan
      --plan                 Read-only planning
      --max-turns N          Model turns per run (default 50)
  -v, --version              Print the CLI version

Set DEEPSEEK_API_KEY, ANTHROPIC_API_KEY or OPENAI_API_KEY for your provider.
DeepSeek uses the official API and defaults to deepseek-flash.
Type /help in chat. Full mode can run shell commands.
HELP),
            'acp' => (new Server($options))->serve(),
            'paseo' => self::print(json_encode(['agents' => ['providers' => ['hao-code' => [
                'extends' => 'acp', 'label' => 'Hao Code',
                'description' => 'Hao Code CLI · PHP coding agent',
                'command' => [dirname(__DIR__).'/bin/hao', 'acp'],
                'options' => ['supportsMcpServers' => false],
            ]]]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'exec' => self::execute($options),
            default => self::chat($options),
        };
    }

    private static function print(string $value): int
    {
        fwrite(STDOUT, $value."\n");
        return 0;
    }

    private static function chat(Options $options): int
    {
        if (!stream_isatty(STDIN) || !stream_isatty(STDOUT)) {
            throw new \RuntimeException('Interactive chat requires a terminal. Use hao exec for pipes or hao acp for editors.');
        }
        return (new Chat($options))->run();
    }

    private static function execute(Options $options): int
    {
        $prompt = $options->prompt;
        if (($prompt === '' || $prompt === '-') && !stream_isatty(STDIN)) {
            $prompt = stream_get_contents(STDIN);
        }
        if ((trim($prompt) === '' && !$options->images) || $options->session === 'pick') {
            throw new \InvalidArgumentException('Usage: hao exec [--session ID] "your prompt"');
        }
        $session = Session::open($options, $options->cwd, $options->session);
        $exit = 0;
        $run = new Run($session, $prompt, static function (array $event) use ($options, $session, &$run, &$exit): void {
            if ($options->json) {
                self::print(json_encode(['sessionId' => $session->id] + $event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            switch ($event['type']) {
                case 'text':
                    if (!$options->json) {
                        fwrite(STDOUT, stream_isatty(STDOUT) ? Ink::clean($event['text']) : $event['text']);
                    }
                    break;
                case 'approval':
                    $allow = false;
                    if (!$options->json && stream_isatty(STDIN) && stream_isatty(STDERR)) {
                        fwrite(STDERR, "\n".$event['name'].' '.json_encode($event['input'], JSON_UNESCAPED_UNICODE)." [y/N] ");
                        $allow = strtolower(trim((string) fgets(STDIN))) === 'y';
                    } else {
                        fwrite(STDERR, "Skipped ".$event['name'].". Interactive confirmation required.\n");
                        $exit = 2;
                    }
                    $run->decide($event['id'], $allow);
                    break;
                case 'error':
                    fwrite(STDERR, Ink::clean($event['text'])."\n");
                    $exit = 1;
                    break;
                case 'cancelled': $exit = 130; break;
                case 'result':
                    if (!$options->json) {
                        fwrite(STDOUT, "\n");
                    }
                    if (!in_array($event['reason'], ['normal', 'plan_ready'], true)) {
                        $exit = $event['reason'] === 'cancelled' ? 130 : 1;
                    }
            }
        }, $options->images);
        if (function_exists('pcntl_signal')) {
            EventLoop::unreference(EventLoop::onSignal(SIGINT, $run->cancel(...)));
        }
        try {
            EventLoop::run();
        } finally {
            $run->close();
        }
        return $exit;
    }
}
