<?php

declare(strict_types=1);

namespace HaoCodeCli;

use HaoAi\Model\DeepSeek;
use HaoCodeCli\Runtime\Credentials;
use HaoCodeCli\Runtime\Session;

final class Options
{
    public string $command = 'chat';
    public string $prompt = '';
    public array $images = [];
    public string $cwd;
    public string $provider;
    public string $model;
    public string $mode = 'ask';
    public int $maxTurns = 50;
    public ?string $session = null;
    public bool $json = false;
    public bool $explicitModel = false;
    public bool $explicitMode = false;
    public bool $lightweight = false;
    public readonly bool $deepseekKeychain;

    public function __construct(array $argv)
    {
        $this->cwd = getcwd() ?: throw new \RuntimeException('Working directory is unavailable.');
        $config = [];
        if (getenv('HAOCODE_CLI_HOME') || getenv('HOME')) {
            $path = Session::home().'/config.json';
            if (is_file($path)) {
                $config = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            }
        }
        $this->provider = getenv('HAOCODE_PROVIDER') ?: ($config['provider'] ?? match (true) {
            (bool) getenv('ANTHROPIC_API_KEY') => 'anthropic',
            (bool) getenv('OPENAI_API_KEY') => 'openai',
            (bool) getenv('DEEPSEEK_API_KEY') => 'deepseek',
            default => 'anthropic',
        });
        if (in_array($argv[0] ?? '', ['exec', 'acp', 'chat', 'paseo', 'doctor', 'help', 'version'], true)) {
            $this->command = array_shift($argv);
        }
        $words = [];
        while ($argv) {
            $arg = array_shift($argv);
            if ($arg === '--') {
                array_push($words, ...$argv);
                break;
            }
            if (!str_starts_with($arg, '-') || $arg === '-') {
                $words[] = $arg;
                continue;
            }
            [$key, $value] = array_pad(explode('=', $arg, 2), 2, null);
            if (in_array($key, ['--cwd', '-C', '--model', '-m', '--provider', '--permission', '--max-turns', '--image', '--mode'], true)) {
                $value ??= array_shift($argv);
                if (empty(trim((string) $value)) || str_starts_with($value, '-')) {
                    throw new \InvalidArgumentException("Missing value for $key");
                }
            }
            switch ($key) {
                case '-h': case '--help': $this->command = 'help'; break;
                case '-v': case '-V': case '--version': $this->command = 'version'; break;
                case '--acp': $this->command = 'acp'; break;
                case '--json': $this->json = true; break;
                case '-C': case '--cwd': $this->cwd = $value; break;
                case '--provider': $this->provider = $value; break;
                case '--mode':
                    if (!in_array($value, ['standard', 'lightweight'], true)) {
                        throw new \InvalidArgumentException('Use --mode standard or --mode lightweight.');
                    }
                    $this->lightweight = $value === 'lightweight';
                    break;
                case '--image': $this->images[] = $value; break;
                case '--model': case '-m': $this->model = $value; $this->explicitModel = true; break;
                case '--max-turns':
                    if (!ctype_digit($value) || (int) $value < 1) {
                        throw new \InvalidArgumentException('--max-turns must be a positive integer.');
                    }
                    $this->maxTurns = (int) $value;
                    break;
                case '--permission': case '--plan':
                    $this->mode = $key === '--plan' ? 'plan' : $value;
                    $this->explicitMode = true;
                    break;
                case '-c': case '--continue': $this->session = 'latest'; break;
                case '-s': case '--session':
                    $this->session = $value ?? (isset($argv[0]) && !str_starts_with($argv[0], '-') ? array_shift($argv) : 'pick');
                    break;
                default: throw new \InvalidArgumentException("Unknown option $key. Try hao --help.");
            }
        }
        if ($this->command === 'exec' && !$this->lightweight && ($words[0] ?? '') === 'review') {
            $words[0] = '/review';
        }
        $this->prompt = implode(' ', $words);
        $this->cwd = realpath($this->cwd) ?: throw new \InvalidArgumentException('Directory not found.');
        if (!is_dir($this->cwd)) {
            throw new \InvalidArgumentException('Expected a directory.');
        }
        if ($this->images && !in_array($this->command, ['exec', 'chat'], true)) {
            throw new \InvalidArgumentException('--image is for chat or exec. ACP sends images as content blocks.');
        }
        foreach ($this->images as &$path) {
            $path = $this->image($path);
        }
        unset($path);
        if (!in_array($this->provider, ['anthropic', 'openai', 'openai_chat', 'deepseek'], true)) {
            throw new \InvalidArgumentException('Use anthropic, openai, openai_chat or deepseek.');
        }
        $this->deepseekKeychain = $this->provider === 'deepseek' && ($config['deepseekKeychain'] ?? false) === true;
        $saved = ($config['provider'] ?? null) === $this->provider ? ($config['model'] ?? null) : null;
        $this->model ??= getenv('HAOCODE_MODEL') ?: ($saved ?? match ($this->provider) {
            'anthropic' => 'claude-sonnet-4-6',
            'deepseek' => DeepSeek::FLASH,
            default => 'gpt-5.4',
        });
        if (!isset(self::MODES[$this->mode])) {
            throw new \InvalidArgumentException('Use ask, auto, full or plan.');
        }
        if ($this->lightweight && ($this->explicitMode || $this->session !== null || $this->images || $this->command === 'acp')) {
            throw new \InvalidArgumentException('Lightweight mode starts a new text-only chat. Omit --mode when resuming.');
        }
    }

    public const MODES = [
        'ask' => 'Ask before edits and commands',
        'auto' => 'Allow edits, ask before shell commands',
        'plan' => 'Read-only exploration and planning',
        'full' => 'Allow edits and shell commands without confirmation',
    ];

    public function keyName(): string
    {
        return Credentials::variable($this->provider);
    }

    public function hasKey(): bool
    {
        return (bool) getenv($this->keyName()) || ($this->deepseekKeychain && Credentials::hasDeepSeekKey());
    }

    public function diagnostics(?string $model = null): string
    {
        $key = $this->keyName();
        return implode("\n", [
            'Hao Code CLI '.Application::VERSION.' · PHP '.PHP_VERSION,
            $this->provider.' · '.($model ?? $this->model),
            $key.'  '.(getenv($key) ? '已设置' : ($this->hasKey() ? 'macOS 钥匙串' : '未设置')),
            $this->provider === 'deepseek' ? 'DeepSeek  '.DeepSeek::BASE_URL
                : 'HAOCODE_API_BASE_URL  '.(getenv('HAOCODE_API_BASE_URL') ? '自定义地址' : '默认地址'),
            'proc_open  '.(function_exists('proc_open') ? '可用' : '不可用'),
            '仅检查本机配置，未向模型发送请求。',
        ]);
    }

    public function image(string $name): string
    {
        $path = realpath(str_starts_with($name, '/') ? $name : $this->cwd.'/'.$name);
        if (!$path || !is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException('Image file not found or not readable.');
        }
        return $path;
    }

    /** @return list<string> */
    public function models(): array
    {
        return array_values(array_unique(array_filter([
            $this->model,
            ...($this->provider === 'deepseek' ? [DeepSeek::FLASH, DeepSeek::PRO] : []),
            ...array_map('trim', explode(',', getenv('HAOCODE_MODELS') ?: '')),
        ])));
    }
}
