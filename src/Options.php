<?php

declare(strict_types=1);

namespace HaoCodeCli;

use HaoAi\Model\DeepSeek;
use HaoCodeCli\Runtime\Credentials;
use HaoCodeCli\Runtime\ModelConnection;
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
    public int $maxTurns = 200;
    public bool $explicitMaxTurns = false;
    public ?string $session = null;
    public bool $json = false;
    public bool $explicitModel = false;
    public bool $explicitMode = false;
    public bool $lightweight = false;
    public readonly bool $deepseekKeychain;
    private ?string $configPath = null;
    private string $configSignature = '';
    /** @var array<string, array{provider: string|null, base_url: string|null, api_key_env: string|null, context_window: int|null, max_tokens: int|null, thinking: string|bool|null}> */
    private array $modelConnections = [];

    public const THINKING_LEVELS = [
        'default' => ['name' => 'Default', 'description' => 'Use the provider or model default', 'enabled' => null, 'budget' => null],
        'off' => ['name' => 'Off', 'description' => 'Disable extended thinking', 'enabled' => false, 'budget' => null],
        'low' => ['name' => 'Low', 'description' => 'Brief reasoning (2,048 tokens)', 'enabled' => true, 'budget' => 2048],
        'medium' => ['name' => 'Medium', 'description' => 'Balanced reasoning (8,192 tokens)', 'enabled' => true, 'budget' => 8192],
        'high' => ['name' => 'High', 'description' => 'Deep reasoning (16,384 tokens)', 'enabled' => true, 'budget' => 16384],
        'max' => ['name' => 'Max', 'description' => 'Maximum reasoning (32,768 tokens)', 'enabled' => true, 'budget' => 32768],
    ];

    public function __construct(array $argv)
    {
        $this->cwd = getcwd() ?: throw new \RuntimeException('Working directory is unavailable.');
        $config = [];
        if (getenv('HAOCODE_CLI_HOME') || getenv('HOME')) {
            $path = Session::home().'/config.json';
            $this->configPath = $path;
            $this->configSignature = $this->fileSignature($path);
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
        $this->modelConnections = $this->loadModelConnections($config);
        $configuredTurns = $config['max_turns'] ?? $config['maxTurns'] ?? null;
        if (is_int($configuredTurns) && $configuredTurns >= 0) {
            $this->maxTurns = $configuredTurns;
        }
        $envTurns = getenv('HAOCODE_MAX_TURNS');
        if ($envTurns !== false && trim($envTurns) !== '' && ctype_digit(trim($envTurns))) {
            $this->maxTurns = (int) trim($envTurns);
            $this->explicitMaxTurns = true;
        }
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
                    if (!ctype_digit($value)) {
                        throw new \InvalidArgumentException('--max-turns must be a non-negative integer (0 = unlimited).');
                    }
                    $this->maxTurns = (int) $value;
                    $this->explicitMaxTurns = true;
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
        $connectionProvider = $this->modelConnections[$this->model]['provider'] ?? null;
        if ($connectionProvider !== null && !in_array($connectionProvider, ['anthropic', 'openai', 'openai_chat', 'deepseek'], true)) {
            throw new \InvalidArgumentException("Unsupported provider for model {$this->model}: {$connectionProvider}");
        }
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

    public function keyName(?string $model = null): string
    {
        $connection = $this->connection($model);

        return ModelConnection::variable($connection['provider'], $connection['api_key_env']);
    }

    public function hasKey(?string $model = null): bool
    {
        $connection = $this->connection($model);

        return (bool) getenv($this->keyName($model))
            || ($connection['provider'] === 'deepseek' && $this->deepseekKeychain && Credentials::hasDeepSeekKey());
    }

    public function diagnostics(?string $model = null): string
    {
        $connection = $this->connection($model);
        $key = $this->keyName($model);
        $baseUrl = $connection['base_url'] ?? getenv('HAOCODE_API_BASE_URL') ?: null;

        $versions = [];
        if (class_exists(\Composer\InstalledVersions::class)) {
            foreach (['sk-wang/hao-code', 'sk-wang/hao-ai'] as $pkg) {
                if (\Composer\InstalledVersions::isInstalled($pkg)) {
                    $versions[] = $pkg.' '.\Composer\InstalledVersions::getPrettyVersion($pkg);
                }
            }
        }
        $configNote = $this->configPath !== null
            ? $this->configPath.'  '.(is_file($this->configPath) ? '已加载' : '未创建')
            : '未设置 HOME/HAOCODE_CLI_HOME';
        $turnsNote = $this->maxTurns === 0 ? 'unlimited' : (string) $this->maxTurns;
        $lines = [
            'Hao Code CLI '.Application::VERSION.' · PHP '.PHP_VERSION.($versions ? ' · '.implode(' · ', $versions) : ''),
            $connection['provider'].' · '.($model ?? $this->model).' · max_turns '.$turnsNote,
            $key.'  '.(getenv($key) ? '已设置' : ($this->hasKey($model) ? 'macOS 钥匙串' : '未设置')),
            $connection['provider'] === 'deepseek' ? 'DeepSeek  '.DeepSeek::BASE_URL
                : 'HAOCODE_API_BASE_URL  '.($baseUrl !== null ? '自定义地址' : '默认地址'),
            'CLI config  '.$configNote.' (SDK ~/.haocode/settings.json 凭据不混入 CLI)',
            'proc_open  '.(function_exists('proc_open') ? '可用' : '不可用'),
        ];
        if ($this->modelConnections !== []) {
            $routes = [];
            foreach ($this->modelConnections as $id => $entry) {
                $routes[] = $id.' → '.($entry['provider'] ?? $this->provider);
            }
            $lines[] = 'Models  '.implode(', ', $routes);
        }
        $lines[] = '仅检查本机配置，未向模型发送请求。';

        return implode("\n", $lines);
    }

    /**
     * Re-read config.json if its mtime/size changed so long-lived ACP servers
     * pick up added/updated models without a restart. Invalid JSON is ignored.
     */
    public function reloadConfig(): void
    {
        if ($this->configPath === null) {
            return;
        }
        $signature = $this->fileSignature($this->configPath);
        if ($signature === $this->configSignature) {
            return;
        }
        $config = [];
        if (is_file($this->configPath)) {
            $raw = @file_get_contents($this->configPath);
            if ($raw === false) {
                return;
            }
            try {
                $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $config = $decoded;
                }
            } catch (\JsonException) {
                return;
            }
        }
        $this->configSignature = $signature;
        $this->modelConnections = $this->loadModelConnections($config);
        if (!$this->explicitMaxTurns) {
            $configuredTurns = $config['max_turns'] ?? $config['maxTurns'] ?? null;
            if (is_int($configuredTurns) && $configuredTurns >= 0) {
                $this->maxTurns = $configuredTurns;
            }
        }
    }

    private function fileSignature(string $path): string
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return 'missing';
        }

        return (@filemtime($path) ?: 0).':'.(@filesize($path) ?: 0);
    }

    /**
     * Provider settings resolved from a per-model user config entry, falling back
     * to the active provider, HAOCODE_API_BASE_URL, and the provider's key env.
     *
     * @return array{provider: string, base_url: string|null, api_key_env: string|null, context_window: int|null, max_tokens: int|null, thinking: string|bool|null}
     */
    public function connection(?string $model = null): array
    {
        $model ??= $this->model;
        $entry = $this->modelConnections[$model] ?? null;
        if ($entry === null) {
            foreach ($this->modelConnections as $candidate => $values) {
                if (strcasecmp($candidate, $model) === 0) {
                    $entry = $values;
                    break;
                }
            }
        }
        $entry ??= ['provider' => null, 'base_url' => null, 'api_key_env' => null, 'context_window' => null, 'max_tokens' => null, 'thinking' => null];
        $provider = $entry['provider'] ?? $this->provider;

        return [
            'provider' => $provider,
            'base_url' => $entry['base_url'] ?? (getenv('HAOCODE_API_BASE_URL') ?: null),
            'api_key_env' => $entry['api_key_env'],
            'context_window' => $entry['context_window'],
            'max_tokens' => $entry['max_tokens'],
            'thinking' => $entry['thinking'],
        ];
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
            ...array_map(static fn (string $model): string => trim($model), explode(',', getenv('HAOCODE_MODELS') ?: '')),
            ...array_keys($this->modelConnections),
        ])));
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, array{provider: string|null, base_url: string|null, api_key_env: string|null, context_window: int|null, max_tokens: int|null, thinking: string|bool|null}>
     */
    private function loadModelConnections(array $config): array
    {
        $raw = $config['models'] ?? $config['model_connections'] ?? $config['modelConnections'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $connections = [];
        foreach ($raw as $model => $values) {
            if (!is_string($model) || trim($model) === '' || !is_array($values)) {
                continue;
            }
            $connections[trim($model)] = ModelConnection::normalize($values);
        }

        return $connections;
    }
}
