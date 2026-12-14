# hao-code-cli

A terminal coding agent built with PHP, [hao-code](https://github.com/skvdhshuk-blip/hao-code) and Symfony TUI.

Run `hao` in a repository to trace a bug, plan a fix, edit files and run tests.
By default, the agent asks before editing files or running shell commands.
You can steer it while it works, queue a follow-up or resume the conversation
later. Use `hao exec` to run a single task from a script.

[简体中文](README.zh-CN.md) · [CLI reference](docs/CLI.md) · [Model configuration](#models)

## Install

You need macOS or Linux, Git, Composer and PHP 8.4.1 or later in the 8.x series
with `mbstring` and `proc_open`. Interactive chat also uses `stty` and `shell_exec`.

```bash
git clone https://github.com/skvdhshuk-blip/hao-code-cli.git
cd hao-code-cli
composer install
export PATH="$PWD/bin:$PATH"
hao doctor
```

The `PATH` change lasts for this shell. You can also run `./bin/hao` from the
checkout. `hao doctor` checks local settings without calling a model or
printing your key. To try the terminal and tool approvals offline, run
`composer test`. To ask your own question, set [one provider's API key](#models).

## Try it in this repository

Start in read-only mode and ask the agent to trace its own code.

```bash
hao --plan "How does hao exec handle a write when stdin is a pipe? Plan a regression test."
```

1. **Inspect the plan.** The agent can read and search files. Look for the
   approval handling in [`Application::execute()`](src/Application.php) and the
   existing command tests in [`tests/run.php`](tests/run.php). The test should
   verify that `hao exec` exits with `2` without creating the target file.
2. **Decide what to change.** Press `Ctrl+O` to read the full plan
   and `Esc` to return. You can revise it, stay read-only or choose `确认实施`
   to start work in `ask` mode. You still approve each edit and test command.
3. **Review the result.** Type `/review Check the denied write test` to inspect
   the local Git changes with read-only tools.

The terminal menus and key hints are currently in Simplified Chinese.
Run `hao` in any project or use `hao -C /path/to/project` to choose a directory.

## Work in the terminal

| While you work | Use |
| --- | --- |
| Point the agent to a file | Type `@` and press `Tab` to complete the path |
| Give the agent new instructions mid-task | Send a message with `Enter` |
| Save a question for the next turn | `Alt+Enter` to queue it, `Ctrl+T` to inspect the queue |
| Ask a side question without interrupting the task | `/btw What is an exit code?`, then `/parent` to return |
| Inspect tool output or check token usage | `Ctrl+O` or `/context` |
| Stop the current request | `Esc` |
| Reopen a conversation in the same directory | `hao -c` for the latest, `hao --session` to choose |

Type `/help` for commands or see the [keyboard shortcuts](docs/CLI.md#keyboard-shortcuts).

## Run a task from a script

`hao exec` accepts a prompt as an argument or on standard input. It writes the
answer to standard output. Add `--json` for one JSON event per line, including
the session ID, tool calls and final usage.

```bash
hao exec review "Look for changes that could break existing callers."
printf '%s\n' 'Which tests cover session recovery?' | hao exec --plan --json
hao exec --mode lightweight "Explain a MySQL covering index in two sentences."
```

`review` includes staged and unstaged changes to tracked files. Lightweight
chat sends only the conversation, with no workspace context or tools.
In a non-interactive script, `exec` declines actions that require approval.
See [scripting and exit codes](docs/CLI.md#scripting).

## Permissions

| `--permission` | Read and search | Edit files | Run shell commands |
| --- | --- | --- | --- |
| `plan` | Allow | Block | Block |
| `ask` (default) | Allow | Ask | Ask |
| `auto` | Allow | Allow | Ask |
| `full` | Allow | Allow | Allow |

`--plan` is shorthand for `--permission plan`. Use `/permission` in a chat to
change modes. Tools run locally as your user. The working directory and
permission modes do not provide OS-level isolation.

## Models

| API | `--provider` | Key in the process environment |
| --- | --- | --- |
| Anthropic Messages | `anthropic` | `ANTHROPIC_API_KEY` |
| OpenAI Responses | `openai` | `OPENAI_API_KEY` |
| Chat Completions compatible gateway | `openai_chat` | `OPENAI_API_KEY` for that gateway |
| DeepSeek | `deepseek` | `DEEPSEEK_API_KEY` |

Export the key for the API you use, then run `hao doctor` to check the selection.
If you have several keys, select a provider with `--provider` or `HAOCODE_PROVIDER`.
For a gateway, set `--provider openai_chat`, `--model` and `HAOCODE_API_BASE_URL`.
Use `/model` to switch models during a chat. The CLI reads the process environment
and `~/.hao-code-cli/config.json`. It does not load `.env` files.

See [provider defaults and custom endpoints](docs/CLI.md#models-and-credentials).

## Editors and other clients

`hao acp` serves the [Agent Client Protocol](https://agentclientprotocol.com/protocol/v1/overview)
over standard input and output. See the [ACP reference](docs/CLI.md#agent-client-protocol)
for session handling, permissions and an optional [Paseo setup](docs/CLI.md#paseo).

## Related PHP packages

| Project | Use it to |
| --- | --- |
| [hao-code](https://github.com/skvdhshuk-blip/hao-code) | Embed the coding agent, tools, permissions and resumable sessions in a PHP application |
| [hao-agent-core](https://github.com/skvdhshuk-blip/hao-agent-core) | Build an agent loop with your own PHP tools and model |
| [hao-ai](https://github.com/skvdhshuk-blip/hao-ai) | Call models, stream responses and track token usage |

## Development

Run `composer test` for the offline terminal, scripting and ACP tests.
See the [development checks](docs/CLI.md#development) for the full list.

[MIT license](LICENSE).
