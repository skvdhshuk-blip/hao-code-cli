# Hao Code CLI

在终端里运行 [Hao Code](https://github.com/skvdhshuk-blip/hao-code) 编程助手，也可以在 Paseo 和其他支持 [Agent Client Protocol](https://agentclientprotocol.com/protocol/v1/overview) 的工具里使用。三个入口共享同一套模型、工具权限和工作区会话。

| 入口 | 用法 |
| --- | --- |
| `hao` | Symfony TUI 交互终端，支持边生成边输入、代码高亮、审批和临时旁聊 |
| `hao exec` | 在脚本中执行一条任务，支持管道和逐行 JSON 事件 |
| `hao acp` | 通过标准输入和输出连接 ACP v1 客户端 |

## 在本地运行

需要 macOS 或 Linux、PHP 8.4.1 以上的 8.x、Composer 和 `mbstring`。交互终端需要 `stty` 和可用的 `shell_exec`，任务执行需要 `proc_open`。建议启用 `pcntl` 和 `posix` 以支持窗口缩放、信号和进程组清理。项目独立依赖 `symfony/tui` 和 `sk-wang/hao-code`，无需检出 SDK 源码。

```bash
git clone https://github.com/skvdhshuk-blip/hao-code-cli.git
cd hao-code-cli
composer install
```

1. 给启动进程配置下表中对应的模型密钥。执行 `./bin/hao doctor` 检查进程能否读到密钥。诊断不会输出密钥或网关地址，也不会调用模型。
2. 运行 `./bin/hao -C /path/to/project`。后面的示例使用 `hao` 简写，在仓库内可用 `./bin/hao`，也可以从任意目录通过绝对路径调用。

| 模型接口 | `HAOCODE_PROVIDER` | 凭据 |
| --- | --- | --- |
| [DeepSeek 官方 API](https://api-docs.deepseek.com/zh-cn/) | `deepseek` | `DEEPSEEK_API_KEY` |
| Anthropic Messages | `anthropic` | `ANTHROPIC_API_KEY` |
| OpenAI Responses | `openai` | `OPENAI_API_KEY` |
| OpenAI Chat Completions 兼容网关 | `openai_chat` | `OPENAI_API_KEY` |

命令行参数优先于环境变量，其次使用个人配置。未指定提供商时，CLI 依次检查 Anthropic、OpenAI 和 DeepSeek 的环境变量，找不到密钥时默认选择 Anthropic。`HAOCODE_MODEL` 指定模型，`HAOCODE_MODELS` 用英文逗号补充可选的模型 ID。CLI 不自动读取 `.env`。

### 使用官方 DeepSeek

1. 在启动进程的环境里设置 `DEEPSEEK_API_KEY`。只设置这一项密钥时，CLI 自动选择 Flash。
2. 运行 `./bin/hao doctor --provider deepseek`，确认显示 `deepseek-flash` 和凭据状态。
3. 运行 `./bin/hao --provider deepseek`。在终端用 `/model` 或通过 Paseo 的模型菜单切换 Flash 和 Pro。

| 模型 | 输入 | 启动参数 |
| --- | --- | --- |
| Flash（默认） | 文字、图片 | `--provider deepseek` |
| Pro | 文字 | `--provider deepseek --model deepseek-v4-pro` |

标准和轻量模式都直连 `https://api.deepseek.com`，忽略 `HAOCODE_API_BASE_URL`。默认开启思考，可用 `HAOCODE_THINKING=false` 关闭。轻量模式只发送文字。自有兼容网关请用 `openai_chat`、网关自己的 `OPENAI_API_KEY` 和 `HAOCODE_API_BASE_URL`，SDK 会在网关根路径后追加 `/v1/chat/completions`。

想让终端和桌面版 Paseo 使用相同默认值，可以在用户目录创建 `~/.hao-code-cli/config.json`。设置了 `HAOCODE_CLI_HOME` 时，在该目录下创建 `config.json`。只写偏好，密钥另存。

```json
{
  "provider": "deepseek",
  "model": "deepseek-flash",
  "deepseekKeychain": true
}
```

macOS 用户可在“钥匙串访问”中创建通用密码，项目名称填 `sk-wang.hao-code-cli.deepseek`，账户填 `DEEPSEEK_API_KEY`，密码填自己的 API 密钥。只有启用 `deepseekKeychain` 且缺少环境密钥时，DeepSeek 请求才会从钥匙串读取密码。`doctor` 只检查项目是否存在。其他平台使用环境变量即可。

## 常用命令

```bash
# 在当前仓库开始会话
hao "先梳理项目的目录和运行方式"

# 只读规划，或继续当前工作区最近的对话
hao --plan "分析订单模块，给出修改计划"
hao -c

# 纯文字对话，无需读取代码库
hao --mode lightweight "解释 MySQL 的联合索引"
hao exec --mode lightweight "举一个 Vue 计算属性的例子"

# 只执行一条请求，或将结果交给其他程序
hao exec -C /path/to/project "概括 README 的安装步骤"
printf '解释订单创建流程' | hao exec --json
hao exec --image ./screen.png "描述截图中出现的问题"
hao exec review "重点检查兼容性"

# 使用已配置的兼容网关
hao --provider openai_chat --model my-model
```

## 键盘操作

| 操作 | 快捷键或命令 |
| --- | --- |
| 发送消息，任务运行时插入新的指导 | Enter 或 `/steer 内容` |
| 等当前任务结束再发送，按提交顺序处理 | Alt+Enter 或 `/queue 内容` |
| 取回最后一条排队消息继续编辑 | Alt+↑ 或 Shift+← |
| 查看任务、从队列选择一条消息编辑 | Ctrl+T 或 `/tasks`，用 ↑↓ 选择，Enter 取回 |
| 重试失败或中断的请求 | `/retry`。若已调用工具，先把原请求放回输入框，核对后再发送 |
| 换行、编辑长草稿 | Ctrl+J，支持增强键盘协议的终端也可用 Shift+Enter。主会话空闲时 Ctrl+G 使用 `VISUAL` 或 `EDITOR`，默认 `vi` |
| 选择命令、引用文件或目录 | 输入 `/` 或 `@`，用 ↑↓ 选择，Tab 补全，Enter 确认。对目录按 Tab 可继续浏览 |
| 附加本地图片 | `/image 路径` 或启动参数 `--image 路径`，可重复。Ctrl+C 清空草稿和附件 |
| 历史输入、搜索 | ↑↓ 和 Ctrl+R |
| 翻页、展开工具结果和思考片段 | PgUp / PgDn 和 Ctrl+O |
| 切换只读计划或权限 | Shift+Tab 切换计划，Alt+M 轮换权限，切到 Full 前需要确认。可用 `/plan`、`/permission` 打开对应功能 |
| 审阅计划 | 计划完成后用 Ctrl+O 查看全文，↑↓、PgUp / PgDn、Home / End 滚动，Esc 返回。默认暂不实施，可补充要求或确认实施 |
| 检查模型环境、切换模型、查看上轮用量 | `/doctor`、`/model`、`/model 模型ID` 和 `/context` |
| 只读审查 Git 改动 | `/review` 或 `hao exec review` 可附带关注点。已暂存和未暂存差异分别最多提取 32 KiB，不含未跟踪文件 |
| 带目标执行与自检 | `/goal 任务描述` 仅对本次请求生效，使用当前权限。工具调用实时显示，正文只展示最终答案 |
| 临时提问 | `/btw 问题` 或 `/side 问题`，Ctrl+/ 切换，`/parent` 回到主会话。旁聊空闲且输入框为空时 Ctrl+C 丢弃旁聊 |
| 新建、切换、继续会话 | `/new`、`/clear`、`/resume`、`/continue` 或启动参数 `--session [ID]`、`-c`。选择器支持按标题或 ID 搜索 |
| 退出面板、中断、退出程序 | Esc 关闭面板或中断当前请求，空输入时 Ctrl+D 退出，另可用 `/exit` |

`@` 插入工作区路径，模型按需调用读取工具。文件选择器跳过隐藏项、符号链接、`vendor` 和 `node_modules`。旁聊会截取最近已完成的主会话内容以及自己的上下文，独立请求同一个模型，使用额外的模型额度。旁聊无工具，不写入主会话或会话列表。

## 轻量对话

`--mode lightweight` 直接使用 `sk-wang/hao-agent-core` 和 `sk-wang/hao-ai`，只发送文字会话。不会加载 Git 状态、项目指令、技能、记忆或工具定义。

轻量模式仅适用于新建的 `hao` 和 `hao exec` 会话，不能与图片、权限选项或恢复参数同时使用。再打开时仅使用 `hao -c` 或 `hao --session ID`，会话会保持原模式。轻量会话使用内核的对话快照保存在本地，不出现在 ACP 列表里。临时旁聊同样使用轻量内核，快照只保留在内存中。

## 工具和权限

| `--permission` | 文件读取与搜索 | 文件写入和补丁 | Shell 命令 |
| --- | --- | --- | --- |
| `ask`（默认） | 开放 | 逐次确认 | 逐次确认 |
| `auto` | 开放 | 自动 | 逐次确认 |
| `plan` | 开放 | 关闭 | 关闭 |
| `full` | 开放 | 自动 | 自动 |

审批时可以查看路径、命令和内容，长输入可用 PgUp / PgDn 翻页。按 Y 只允许这一次，N 拒绝，默认选中拒绝。非交互 `exec` 和 `--json` 会拒绝需要人工确认的操作，退出码为 2。

交互终端在只读计划结束且没有待发消息或草稿时展示审阅菜单。「确认实施」会切换到 `ask`，在原会话开始下一轮，仍需逐次审批。其他选项保留只读权限。

`--max-turns` 限制一次任务的常规轮数，默认 50。`/goal` 使用 SDK 的目标检查，会额外请求模型自检一次，即使 `--max-turns 1` 也可能发出两次请求。`/context` 中的 `self_reviewed` 仅表示模型完成自检，实际效果还需用测试或其他证据核实。

工具在本机以当前用户身份执行。工作目录与权限模式都不提供操作系统级隔离。运行前请确认仓库和模型服务可信。使用 `full` 时模型能直接运行 Shell 命令。中断可以停止后续执行，已完成的文件修改不会自动撤销。

会话默认保存在 `~/.hao-code-cli`。可用 `HAOCODE_CLI_HOME` 指定绝对路径，`sessions/` 保存界面记录，`storage/` 保存 SDK 续聊所需的内容。SDK 的 `HAOCODE_STORAGE_PATH` 和 `HAOCODE_SESSION_PATH` 如已单独指定则优先。记录可能含有源代码、命令和输出，请按私有数据保管。跨进程续聊要求工作目录匹配，默认不会继承以前的 `auto` 或 `full` 权限。两个客户端不能同时写入一个会话，遇到版本冲突时需重新打开。

## 接入 Paseo

选择下列一种方式。带 H 图标的插件沿用提供商 ID `hao-code`。Paseo 0.20.3 对通用 ACP 和插件使用不同的恢复格式。已有通用 ACP 会话需要继续使用时，请保留原接入方式。

### H 图标插件

[提供商插件](https://paseo.sh/docs/plugins/providers.md)只在服务端注册 Hao Code，模型和文件工具仍由 PHP CLI 执行。Paseo 插件在服务上运行，拥有当前账户的文件、进程、凭据和网络访问权限。请先确认信任插件源码。这里使用本地目录安装，不需要向 npm 发布包。

1. 确认服务端 Paseo 和客户端都在 0.20.3 或更高版本。安装好上述 PHP 依赖后，在仓库根目录执行 `npm --prefix paseo ci --legacy-peer-deps --ignore-scripts` 和 `npm --prefix paseo run typecheck`。
2. 将 [插件配置示例](examples/paseo-plugin.json) 合并进服务端 `~/.paseo/config.json`，替换为本机 `bin/hao` 绝对路径。保留其他提供商，删除同名条目的 `extends`。设置 `paseoTools.enabled` 为 `false`，避免注入 CLI 暂不支持的外部 MCP 服务器。
3. 在仓库根目录执行以下命令。Paseo 直接从这个目录加载插件，安装后请保留目录。

```bash
paseo reload
paseo plugin install "$PWD/paseo"
paseo plugin ls
paseo provider diagnostic hao-code
paseo provider models hao-code
```

插件状态应为 `running`。在 Paseo 的提供商菜单选择带 H 图标的 **Hao Code**，发送 `/doctor` 检查模型和凭据来源。

### 通用 ACP

1. 在运行 Paseo 服务的机器执行 `./bin/hao paseo`，得到带当前安装路径的配置片段。此命令只打印 JSON。
2. 将 `agents.providers.hao-code` 合并到 Paseo 的 `$PASEO_HOME/config.json`（通常是 `~/.paseo/config.json`），保留其他提供商。确保该服务能通过 `PATH` 找到 PHP，且能访问对应密钥与模型环境变量。桌面应用的环境与新开的 shell 可能不同。
3. 用 `paseo reload` 热加载，再运行 `paseo provider diagnostic hao-code` 和 `paseo provider models hao-code` 检查。`Ready` 表示启动、握手和新建会话通过，模型凭据会在实际发送消息时验证。
4. 在 Paseo 选择 **Hao Code**，发送 `/doctor` 检查服务进程读到的模型配置。也可执行 `paseo run --provider hao-code --mode plan "介绍项目结构"`。

示例见 [examples/paseo.json](examples/paseo.json)。移动项目后需更新绝对路径。遵循 [Paseo 自定义 ACP 提供商说明](https://paseo.sh/docs/custom-providers.md#adding-a-generic-acp-provider)，首版关闭了 Paseo 自动注入的 MCP 服务器。请留意 Paseo 另有 Auto Accept 选项，它可以代替用户批准权限请求。

## 给其他 ACP 客户端

以参数数组 `["/absolute/path/to/bin/hao", "acp"]` 启动。标准输出只传输逐行 JSON-RPC 2.0，标准错误用于诊断。客户端应在 `session/new` 中传绝对路径 `cwd` 和空的 `mcpServers` 数组。

| 范围 | 已实现 |
| --- | --- |
| 生命周期 | `initialize`、`session/new`、`session/list`、`session/load`（回放）、`session/resume`、`session/close` |
| 消息 | `session/prompt`、`session/update`、`session/cancel`，支持文本、资源链接、内嵌文本和 Base64 图片 |
| 工具 | 工具状态、参数、结果、位置、`session/request_permission` 的允许一次和拒绝一次 |
| 配置 | `session/set_config_option`，兼容 `session/set_mode` 和 `session/set_model` |
| 命令 | `/doctor`、`/model`、`/permission`、`/context`、`/review`、`/goal` |

ACP 单行消息限制约 8 MiB，图片支持 PNG、JPEG、GIF 和 WebP，单张原始图片最多 5 MiB，需模型支持。音频、外部 MCP 注入、向客户端委派文件或终端操作暂未实现。终端对话支持本地会话和项目指令，未接入 MiniMax 账号、云端同步或插件市场。

## 开发验证

```bash
composer validate --strict
composer run lint
composer test
composer audit --format=plain
```

测试通过 Symfony 虚拟终端和只监听回环地址的模型服务运行，不访问真实模型。主进程负责界面或协议，单轮 SDK 在独立 PHP 子进程中运行。这样模型等待网络时仍可以接收键盘输入、处理审批和取消请求。
