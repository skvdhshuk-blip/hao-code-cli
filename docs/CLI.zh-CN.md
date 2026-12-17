# Hao Code CLI 使用手册

[快速开始](../README.zh-CN.md) · [English](CLI.md)

## 命令

| 命令 | 用法 |
| --- | --- |
| `hao [问题]` 或 `hao chat [问题]` | 打开交互终端，可直接带上第一条消息 |
| `hao exec [问题]` | 执行一次请求后退出。省略问题或传入 `-` 时可以从管道读取 |
| `hao exec review [关注点]` | 用只读工具审查 Git 已跟踪文件的改动 |
| `hao -c` 或 `hao --continue` | 继续当前目录最近更新的会话 |
| `hao --session` 或 `hao --session ID` | 从列表选择会话，或直接打开指定会话 |
| `hao doctor` | 离线检查模型、凭据来源和 PHP 子进程支持 |
| `hao acp` | 通过标准输入和输出提供 ACP v1 接口 |
| `hao --help` 或 `hao --version` | 查看启动参数或当前版本 |

用 `-C 目录` 或 `--cwd 目录` 指定工作区。图片相对路径、文件补全、Git 审查和会话查找都以该目录为准。

## 快捷键

| 操作 | 快捷键或命令 |
| --- | --- |
| 发送消息或在运行中补充要求 | `Enter` 或 `/steer 内容` |
| 把消息排到当前任务之后 | `Alt+Enter` 或 `/queue 内容` |
| 取回最后一条排队消息重新编辑 | `Alt+↑` 或 `Shift+←` |
| 查看任务，取回指定的排队消息 | `Ctrl+T` 或 `/tasks`，用 `↑`、`↓` 选择，按 `Enter` 取回 |
| 换行 | `Ctrl+J`，支持增强键盘协议的终端也可以用 `Shift+Enter` |
| 在外部编辑器中修改草稿 | 主会话和旁聊都空闲时在主会话按 `Ctrl+G`，依次查找 `VISUAL`、`EDITOR`、`vi` |
| 浏览命令或文件路径 | 输入 `/` 或 `@`，用 `↑`、`↓` 选择，按 `Tab` 补全、`Enter` 确认 |
| 浏览或搜索之前的输入 | `↑`、`↓` 或 `Ctrl+R` |
| 翻页、展开工具结果和思考片段 | `PgUp`、`PgDn` 或 `Ctrl+O` |
| 切换只读计划、调整权限 | `Shift+Tab` 或 `/plan`，`Alt+M` 或 `/permission` |
| 检查模型配置、切换模型、查看用量 | `/doctor`、`/model [模型 ID]`、`/context` |
| 临时提问、切换旁聊、返回主会话 | `/btw 问题` 或 `/side 问题`，`Ctrl+/` 切换，`/parent` 返回 |
| 新建或继续会话 | `/new`、`/clear`、`/resume`、`/continue` |
| 重试失败或中断的请求 | `/retry`。若上次调用过工具，原请求会回到输入框，核对后再发送 |
| 关闭面板或中断当前请求 | `Esc` |
| 清空草稿和附件 | 空闲时按 `Ctrl+C`。在输入为空的空闲旁聊中，这会丢弃旁聊 |
| 退出 | 输入为空时按 `Ctrl+D`，或输入 `/exit` |

`@` 插入文件路径，助手按需调用工具读取内容。在目录上按 `Tab` 可继续浏览。文件选择器会跳过隐藏项、符号链接、`vendor` 和 `node_modules`。使用支持图片的模型时，可以用 `/image 路径` 附加图片，也可以在启动时多次传入 `--image 路径`。

旁聊会带上主会话最近已完成的部分对话，使用相同模型并额外消耗额度。旁聊没有工具，只保存在内存中，回复不会写入主会话或会话列表。

## 计划、审批和审查

1. 用 `--plan` 开始只读分析，助手只能使用只读/会话内工具（`Read`、`Glob`、`Grep`、`BashOutput`、`Skill`、`TodoWrite`、`WebFetch`、`WebSearch`）；`/review` 保持仅限本地 `Read`、`Glob`、`Grep`。计划完成且没有待发消息或草稿时，终端会显示审阅菜单。按 `Ctrl+O` 阅读全文，`Home` 和 `End` 跳到开头和结尾，`Esc` 返回。
2. 选择「确认实施」后，当前会话切换到 `ask` 模式。审批时可以查看路径、修改内容和命令，用 `PgUp` 和 `PgDn` 翻页。按 `Y` 仅允许这一次，按 `N` 拒绝，默认选中拒绝。中断后，已经完成的修改会保留。详见[工具权限](../README.zh-CN.md#工具权限)。
3. 用 `/review [关注点]` 检查本地改动。CLI 分别从 `git diff --cached` 和 `git diff` 读取最多 32 KiB 差异，未跟踪文件不包含在内。差异被截断时，助手仍可以读取和搜索相关文件。

`--max-turns N`（或 `HAOCODE_MAX_TURNS` / `config.json` 中的 `max_turns`）默认限制每次任务的常规轮数为 200，设为 `0` 表示不限制（worker 内上限 10,000）。`/goal 任务` 在未显式指定 `--max-turns` 或 `HAOCODE_MAX_TURNS` 时默认至少 500 轮，并会额外请求模型自检一次；中间草稿会以 `thinking` 事件实时流式输出，避免黑盒等待或重复展示最终正文。`/context` 中的 `self_reviewed` 只表示模型完成了自检，实际效果还要用测试验证。

## 脚本调用

```bash
hao exec --plan --json "找出会话存储的位置。" > events.jsonl
hao exec -c "如果要备份会话，需要保留哪些文件？"
```

普通 `exec` 把回答写到标准输出，诊断信息写到标准错误。加上 `--json` 后，标准输出的每一行都是一个 JSON 对象，带有 `sessionId` 和 `type`。同一目录下有多个会话时，可以从事件里取出会话 ID，用 `hao exec --session ID "后续问题"` 继续指定对话。

| 事件 | 字段 |
| --- | --- |
| `text`、`thinking` | `text` 是当前收到的文本片段 |
| `tool_start`、`tool_result` | `id` 用来匹配调用和结果，`name` 是工具名称 |
| `approval` | `name` 和 `input` 描述待审批的操作 |
| `result` | `reason`、`usage` 和 `cost` 记录本轮执行情况 |
| `error` | `text` 说明错误原因 |

工具被拒绝后，模型仍可能给出回答。因此，即使最后一个事件是 `result`，脚本也要检查退出码。标准输入或标准错误没有连接终端，或者启用 `--json` 时，`exec` 会拒绝需要人工确认的操作。会话和事件文件可能包含源代码、命令及输出，请妥善保管。

| 退出码 | 含义 |
| --- | --- |
| `0` | 正常完成 |
| `1` | 执行出错或提前结束，例如达到轮数上限 |
| `2` | 无法进行交互审批，拒绝操作后任务完成 |
| `130` | 请求被取消 |

## 会话

默认数据目录是 `~/.hao-code-cli`，可用 `HAOCODE_CLI_HOME` 指定其他绝对路径。`sessions/` 保存界面记录，`storage/` 保存 SDK 续聊数据。单独设置的 `HAOCODE_STORAGE_PATH` 和 `HAOCODE_SESSION_PATH` 优先。

续聊时要回到原工作目录。一个会话同一时间只能由一个进程写入，遇到版本冲突时请重新打开。恢复会话时，之前的只读计划仍为只读。之前的 `auto` 和 `full` 会恢复为需要审批的模式，除非启动时明确指定权限。

只想问一个文字问题时，可以用 `hao --mode lightweight` 或 `hao exec --mode lightweight "解释 PHP 生成器。"`。轻量模式直接使用 `hao-agent-core` 和 `hao-ai`，不加载 Git 状态、项目指令、技能、记忆或工具。新建时不能同时传入图片、权限或恢复参数。之后只需用 `hao -c` 或 `hao --session ID` 恢复。轻量会话以快照形式保存在本机，不出现在 ACP 列表中。

## 模型与凭据

新建会话时，命令行参数优先于环境变量，其次是用户目录中的 `~/.hao-code-cli/config.json`。配置文件只保存偏好，密钥另存。CLI 不会混用 SDK 的 `~/.haocode/settings.json` 中的凭据；执行 `hao doctor` 可查看当前生效的配置路径、模型路由及已安装的 `sk-wang/hao-code` / `sk-wang/hao-ai` 版本。以下示例选用 OpenAI Responses。

```json
{
  "provider": "openai",
  "model": "gpt-5.4"
}
```

| 选项 | 用途 |
| --- | --- |
| `--provider` 或 `HAOCODE_PROVIDER` | 选择[接口和对应的密钥](../README.zh-CN.md#模型配置) |
| `-m`、`--model` 或 `HAOCODE_MODEL` | 指定模型 ID。用户配置中的模型只对匹配的提供商生效 |
| `HAOCODE_MODELS` | 用英文逗号分隔，向终端和 ACP 的模型菜单添加选项 |
| `HAOCODE_API_BASE_URL` | 为 Anthropic、OpenAI 或兼容网关指定可信的 API 根地址 |
| `HAOCODE_MAX_TURNS` | 覆盖单次运行默认轮数上限（默认 `200`，`0` 表示不限制） |
| `config.json` 中的 `models` | 可选的模型级 `provider`、`base_url`、`api_key_env`、`context_window`、`max_tokens` 与 `thinking`（`off`/`low`/`medium`/`high`/`max` 或布尔值），用于在同一个模型菜单里混用多个接口；常驻 ACP 服务会在文件修改后自动热加载 |

未指定提供商时，CLI 依次检查 Anthropic、OpenAI 和 DeepSeek 的环境密钥，找不到时默认选择 Anthropic。Anthropic、OpenAI 和 DeepSeek 的默认模型分别是 `claude-sonnet-4-6`、`gpt-5.4` 和 `deepseek-flash`。使用同一提供商续聊时，可以用 `--model` 覆盖会话记录的模型。

使用 Chat Completions 兼容网关时，把 `HAOCODE_API_BASE_URL` 设为网关根地址，`OPENAI_API_KEY` 设为该网关签发的密钥，运行 `hao --provider openai_chat --model 模型ID`。客户端会追加 `/v1/chat/completions`。Anthropic 和 OpenAI Responses 分别追加 `/v1/messages` 和 `/v1/responses`。

把网关模型和其他模型并列时，可以在 `config.json` 的 `models` 里为每个模型指定接口、地址和密钥变量：

```json
{
  "provider": "openai_chat",
  "model": "DeepSeek-Flash",
  "models": {
    "gpt-6.1-sol": {
      "provider": "openai",
      "base_url": "https://gateway.example",
      "api_key_env": "GATEWAY_API_KEY"
    }
  }
}
```

没有单独条目的模型继续使用 `HAOCODE_PROVIDER`、`HAOCODE_API_BASE_URL` 和当前提供商默认的密钥变量。`api_key_env` 只写环境变量名，不要写密钥本身。

`deepseek` 固定直连 `https://api.deepseek.com`。Flash 支持文字和图片，`deepseek-v4-pro` 支持文字。这个预设默认开启思考，可用 `HAOCODE_THINKING=false` 关闭。

macOS 用户可以在个人配置里增加 `"deepseekKeychain": true`。在「钥匙串访问」中新建通用密码，服务名填 `sk-wang.hao-code-cli.deepseek`，账户填 `DEEPSEEK_API_KEY`。环境中缺少该密钥时，模型请求会读取钥匙串密码。`doctor` 只检查这个项目是否存在。

## Agent Client Protocol

在支持 ACP v1 的客户端中以参数数组 `["/absolute/path/to/hao-code-cli/bin/hao", "acp"]` 启动。标准输出使用逐行 JSON-RPC 2.0。先发送 `initialize`，再用 `session/new` 创建会话，传入绝对路径 `cwd` 和空数组 `mcpServers: []`。

| 功能 | 支持的方法 |
| --- | --- |
| 会话历史 | `session/list`、`session/load`（回放）、`session/resume`（不回放）、`session/close` |
| 对话 | `session/prompt`、`session/update`、`session/cancel` |
| 审批 | `session/request_permission` 支持允许一次或拒绝一次 |
| 配置 | `session/set_config_option`、`session/set_mode`、`session/set_model` |

消息支持文字、资源链接、内嵌文本和 Base64 图片。每条消息请控制在 32 MiB 以内，PNG、JPEG、GIF 和 WebP 图片在编码前每张最大 5 MiB。`session/set_config_option` 额外暴露 `thinking`（`thought_level`）选项；运行期间收到的配置变更会排队到下一轮生效。ACP 传入的 `mcpServers`（`stdio`/`http`/`sse`）与 `_meta.systemPrompt` 会透传给 SDK（内联 `mcpServers` 需要支持该字段的 `sk-wang/hao-code` 版本）。暂不支持音频以及委派客户端操作文件或终端。可用命令包括 `/doctor`、`/model`、`/permission`、`/context`、`/review` 和 `/goal`。

## Paseo

为 `hao-code` 选择一种接入方式。两种方式都需要 Paseo 服务能通过 `PATH` 找到 PHP，且服务用户能访问模型凭据。桌面应用的环境变量可能和终端不同。Paseo 0.20.3 为通用 ACP 和插件保存的会话格式不同，如果还要继续已有的通用 ACP 会话，请保留原接入方式。

### 通用 ACP

1. 在运行 Paseo 服务的机器执行 `hao paseo`，打印带本机安装路径的[配置片段](../examples/paseo.json)。
2. 把 `agents.providers.hao-code` 合并到 `$PASEO_HOME/config.json`（通常是 `~/.paseo/config.json`），保持 `options.supportsMcpServers` 为 `false`。
3. 执行 `paseo reload`，再运行 `paseo provider diagnostic hao-code` 和 `paseo provider models hao-code`。在对话中发送 `/doctor` 检查 CLI 配置。

### 可选的 H 图标

[提供商插件](../paseo/index.server.ts)会显示 H 图标。插件在服务端运行，能访问当前账户的文件、进程、凭据和网络，请先确认信任插件源码。

1. 服务端和客户端都需要 Paseo 0.20.3 或更高版本。在仓库根目录依次执行 `npm --prefix paseo ci --legacy-peer-deps --ignore-scripts` 和 `npm --prefix paseo run typecheck`。
2. 将[插件配置示例](../examples/paseo-plugin.json)合并到服务端配置，填入 CLI 的绝对路径，移除 `hao-code` 条目的 `extends`。保持 `paseoTools.enabled` 为 `false`，避免注入外部 MCP 服务器。
3. 在仓库根目录运行以下命令。Paseo 从本地目录加载插件，安装后请保留该目录。

```bash
paseo reload
paseo plugin install "$PWD/paseo"
paseo plugin ls
paseo provider diagnostic hao-code
paseo provider models hao-code
```

插件状态应为 `running`。`Ready` 表示 ACP 握手成功，模型认证要等首次实际请求时才会验证。如需自己审批每个操作，请同时检查 Paseo 的 Auto Accept 选项。

## 开发验证

```bash
composer validate --strict
composer run lint
composer test
composer audit --format=plain
```

测试使用 Symfony 虚拟终端和只监听本机的模拟模型服务。CLI 在独立 PHP 子进程中调用模型，所以等待回复时仍能接收输入、处理审批和取消请求。建议启用 `pcntl` 和 `posix` 以支持信号处理和进程组清理。
