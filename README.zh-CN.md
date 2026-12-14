# hao-code-cli

用 PHP 开发的终端编程助手，基于 [hao-code](https://github.com/skvdhshuk-blip/hao-code) 和 Symfony TUI。

在项目目录里运行 `hao`，让它沿着调用链排查问题、拟定修复计划、改代码、跑测试。默认情况下，每次写文件或执行命令前，你都能先查看内容，再决定是否放行。任务执行中可以随时补充要求，把下一个问题放进队列，也可以退出后继续上次的对话。在脚本里用 `hao exec` 就能执行单次任务。

[English](README.md) · [CLI 使用手册](docs/CLI.zh-CN.md) · [模型配置](#模型配置)

## 安装

支持 macOS 和 Linux。需要 Git、Composer、PHP 8.4.1 及以上的 8.x 版本、`mbstring` 扩展和可用的 `proc_open`。交互终端还需要 `stty` 和 `shell_exec`。

```bash
git clone https://github.com/skvdhshuk-blip/hao-code-cli.git
cd hao-code-cli
composer install
export PATH="$PWD/bin:$PATH"
hao doctor
```

这里的 `PATH` 只对当前终端会话生效。你也可以在仓库根目录直接运行 `./bin/hao`。`hao doctor` 只检查本机配置，不调用模型，也不显示密钥。没有密钥也可以运行 `composer test`，离线验证终端交互和工具审批。自己提问前，请先设置[任一提供商的 API 密钥](#模型配置)。

## 在这个仓库试一遍

安装后不用切换目录，可以先让 Hao Code 读自己的源码。

```bash
hao --plan "通过管道给 hao exec 传入任务时，如果需要批准写文件，程序会怎么处理？请设计一个回归测试。"
```

1. **只读分析。** 这时助手只能读取和搜索文件。可以对照 [`Application::execute()` 的审批逻辑](src/Application.php) 和 [`tests/run.php` 的命令行测试](tests/run.php) 检查计划。测试应确认 `hao exec` 返回退出码 `2`，且没有创建目标文件。
2. **决定是否动手。** 按 `Ctrl+O` 阅读完整计划，按 `Esc` 返回。可以补充要求、暂不实施，或选「确认实施」切换到 `ask` 模式。每次修改文件、运行测试仍需你批准。
3. **审查改动。** 在对话里输入 `/review 检查写入被拒绝后，文件是否保持原样`，助手会用只读工具审查本地 Git 改动。

平时在自己的项目目录运行 `hao` 即可。也可以用 `hao -C /path/to/project` 指定工作目录。

## 在终端里协作

| 想做什么 | 操作 |
| --- | --- |
| 让助手关注一个文件 | 输入 `@`，按 `Tab` 补全路径 |
| 调整当前任务 | 在运行中输入新要求，按 `Enter` 发送 |
| 把问题留到下一轮 | `Alt+Enter` 排队，`Ctrl+T` 查看队列 |
| 临时问个问题，不打断主任务 | 输入 `/btw 什么是退出码？`，用 `/parent` 返回 |
| 展开工具执行结果、查看用量 | `Ctrl+O` 展开详情，`/context` 查看用量 |
| 中断当前请求 | `Esc` |
| 继续同一目录的对话 | `hao -c` 继续最近一次，`hao --session` 从列表选择 |

输入 `/help` 查看命令，也可以查阅[完整快捷键](docs/CLI.zh-CN.md#快捷键)。

## 在脚本中运行

`hao exec` 从参数或标准输入接收任务，把回答写到标准输出。加上 `--json` 后，每行输出一个 JSON 事件，包含会话 ID、工具调用或最终用量等信息。

```bash
hao exec review "检查哪些改动可能影响现有调用方。"
printf '%s\n' '哪些测试覆盖了会话恢复？' | hao exec --plan --json
hao exec --mode lightweight "用两句话解释 MySQL 的覆盖索引。"
```

`review` 检查 Git 已跟踪文件的暂存和未暂存改动。轻量模式只发送文字对话，不加载工作区上下文或工具。非交互脚本中，`exec` 会拒绝需要人工审批的操作。详见[脚本调用与退出码](docs/CLI.zh-CN.md#脚本调用)。

## 工具权限

| `--permission` | 读取和搜索 | 修改文件 | 执行命令 |
| --- | --- | --- | --- |
| `plan` | 允许 | 禁止 | 禁止 |
| `ask`（默认） | 允许 | 逐次确认 | 逐次确认 |
| `auto` | 允许 | 自动执行 | 逐次确认 |
| `full` | 允许 | 自动执行 | 自动执行 |

`--plan` 等同于 `--permission plan`。在对话中用 `/permission` 切换权限。工具以本机当前用户的身份执行，工作目录和权限模式都不提供操作系统级隔离。

## 模型配置

| 模型接口 | `--provider` | 环境变量 |
| --- | --- | --- |
| Anthropic Messages | `anthropic` | `ANTHROPIC_API_KEY` |
| OpenAI Responses | `openai` | `OPENAI_API_KEY` |
| Chat Completions 兼容网关 | `openai_chat` | `OPENAI_API_KEY`，填写该网关的密钥 |
| DeepSeek | `deepseek` | `DEEPSEEK_API_KEY` |

在终端里设置对应的环境变量，再运行 `hao doctor` 确认选择。如果同时配置了多家密钥，用 `--provider` 或 `HAOCODE_PROVIDER` 选择提供商。使用兼容网关时，请指定 `--provider openai_chat`、`--model` 和 `HAOCODE_API_BASE_URL`。在对话中用 `/model` 切换模型。CLI 读取进程环境变量和 `~/.hao-code-cli/config.json`，不会自行加载 `.env` 文件。

详见[模型默认值、自定义网关和凭据](docs/CLI.zh-CN.md#模型与凭据)。

## 编辑器和其他客户端

`hao acp` 通过标准输入和输出提供 [Agent Client Protocol](https://agentclientprotocol.com/protocol/v1/overview) 接口。可以在支持该协议的客户端中使用同一套会话和审批机制。详见 [ACP 接入](docs/CLI.zh-CN.md#agent-client-protocol) 和可选的 [Paseo 配置](docs/CLI.zh-CN.md#paseo)。

## 相关 PHP 项目

| 项目 | 适合做什么 |
| --- | --- |
| [hao-code](https://github.com/skvdhshuk-blip/hao-code) | 在 PHP 应用中嵌入编程助手，复用工具、权限和会话恢复能力 |
| [hao-agent-core](https://github.com/skvdhshuk-blip/hao-agent-core) | 用自己的模型和 PHP 工具组装 Agent 循环 |
| [hao-ai](https://github.com/skvdhshuk-blip/hao-ai) | 调用模型、接收流式回复、统计用量 |

## 开发

运行 `composer test` 即可离线测试终端交互、脚本调用和 ACP 协议。完整命令见[开发验证](docs/CLI.zh-CN.md#开发验证)。

[MIT 许可证](LICENSE)。
