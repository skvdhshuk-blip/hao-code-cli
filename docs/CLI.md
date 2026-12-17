# Hao Code CLI reference

[Quick start](../README.md) · [简体中文](CLI.zh-CN.md)

## Commands

| Command | Behavior |
| --- | --- |
| `hao [prompt]` or `hao chat [prompt]` | Open the interactive terminal and optionally send a first message |
| `hao exec [prompt]` | Run one request and exit. Omit the prompt or pass `-` to read a pipe |
| `hao exec review [focus]` | Review tracked Git changes with read-only tools |
| `hao -c` or `hao --continue` | Resume the most recently updated conversation in this directory |
| `hao --session` or `hao --session ID` | Pick a conversation interactively or resume a specific one |
| `hao doctor` | Check the selected model, credential source and PHP worker support offline |
| `hao acp` | Serve ACP v1 over standard input and output |
| `hao --help` or `hao --version` | Show available flags or the installed version |

Use `-C DIR` or `--cwd DIR` to set the workspace. Relative image paths, file
suggestions, Git reviews and session lookup all use that directory.

## Keyboard shortcuts

| Action | Keys or command |
| --- | --- |
| Send a request or steer an active one | `Enter` or `/steer message` |
| Queue a follow-up | `Alt+Enter` or `/queue message` |
| Edit the last queued message | `Alt+↑` or `Shift+←` |
| Inspect tasks and retrieve a queued message | `Ctrl+T` or `/tasks`, then `↑`, `↓` and `Enter` |
| Insert a line break | `Ctrl+J` or `Shift+Enter` on terminals with enhanced keyboard support |
| Edit a draft in an external editor | `Ctrl+G` while the main and side chats are idle. Uses `VISUAL`, `EDITOR` or `vi` |
| Browse commands or paths | Type `/` or `@`, use `↑` and `↓` to select, `Tab` to complete and `Enter` to accept |
| Browse or search previous prompts | `↑`, `↓` or `Ctrl+R` |
| Scroll the transcript or expand tool and thinking details | `PgUp`, `PgDn` or `Ctrl+O` |
| Toggle planning or change permissions | `Shift+Tab` or `/plan`, `Alt+M` or `/permission` |
| Inspect model settings, change the model or check usage | `/doctor`, `/model [ID]` or `/context` |
| Open or leave a temporary side chat | `/btw question` or `/side question`, `Ctrl+/` to switch, `/parent` to return |
| Start fresh or resume | `/new`, `/clear`, `/resume` or `/continue` |
| Retry a failed or interrupted request | `/retry`. If tools ran, verify the restored draft before sending it again |
| Close a panel or stop the current request | `Esc` |
| Clear a draft and attachments | `Ctrl+C` while idle. In an idle, empty side chat this discards the side chat |
| Exit | `Ctrl+D` on empty input or `/exit` |

`@` inserts a path. The agent uses the read tools to fetch the contents.
Press `Tab` on a directory to browse it. The picker skips hidden entries,
symlinks, `vendor` and `node_modules`. Attach images with `/image path` or
repeat `--image path` at startup. Use a model that accepts images.

A side chat receives an excerpt of completed turns from the main conversation.
It uses the same model, consumes additional tokens, has no tools and stays
in memory. Its replies stay out of the main transcript and session list.

## Plans, approvals and reviews

1. Start in `--plan` to allow only read-only and session-safe tools (`Read`,
   `Glob`, `Grep`, `BashOutput`, `Skill`, `TodoWrite`, `WebFetch`, `WebSearch`).
   `/review` stays restricted to local `Read`, `Glob`, and `Grep`. When a plan
   finishes with no pending draft or queued input, the terminal offers to
   keep it, revise it or implement it. Press `Ctrl+O` to read the full plan,
   `Home` or `End` to jump and `Esc` to return.
2. Choose `确认实施` to continue in `ask` mode. Inspect the proposed path, edit
   or command. Use `PgUp` and `PgDn` for long inputs. `Y` allows that one action,
   `N` denies it and the initial selection is deny. Stopping the run leaves
   completed changes in place. See [permission modes](../README.md#permissions).
3. Use `/review [focus]` to inspect changes. The CLI captures up to 32 KiB
   each from `git diff --cached` and `git diff`. Untracked files are excluded.
   The review can read and search files even when the diff is truncated.

`--max-turns N` (or `HAOCODE_MAX_TURNS` / `max_turns` in `config.json`) defaults
to 200 regular turns per request; pass `0` for effectively unlimited (capped at
10,000 inside the worker). `/goal task` defaults to at least 500 turns unless
`--max-turns` or `HAOCODE_MAX_TURNS` is set explicitly, and asks the model to
check its own work once more. Intermediate `/goal` drafts stream as `thinking`
events so clients show live progress without duplicating the final answer. A
`self_reviewed` status in `/context` records this check. Run the relevant
tests to verify the outcome.

## Scripting

```bash
hao exec --plan --json "Find where a session is saved." > events.jsonl
hao exec -c "Which files would I need to back up?"
```

Plain `exec` prints the reply to stdout and diagnostics to stderr. With
`--json`, each stdout line is a JSON object with `sessionId` and `type`.
Use the ID from the stream with `hao exec --session ID "follow-up"` when
you have several conversations in the same workspace.

| Event | Useful fields |
| --- | --- |
| `text` or `thinking` | `text` contains a streamed fragment |
| `tool_start` or `tool_result` | `id` pairs the call and result, `name` identifies the tool |
| `approval` | `name` and `input` describe the proposed action |
| `result` | `reason`, `usage` and `cost` describe the run |
| `error` | `text` explains the failure |

Check the exit status even when the stream ends with `result`. A model can
finish answering after a tool was denied. If stdin or stderr is not a
terminal, or if you pass `--json`, `exec` declines actions that need approval.
Transcripts and event files can contain source code and command output.

| Exit code | Meaning |
| --- | --- |
| `0` | Normal completion |
| `1` | An error or early stop, such as a turn limit |
| `2` | The task completed after `exec` declined an action that needed interactive approval |
| `130` | The request was cancelled |

## Sessions

The default data directory is `~/.hao-code-cli`. Set `HAOCODE_CLI_HOME` to an
absolute directory to change it. `sessions/` stores CLI transcripts and
`storage/` holds SDK data for resuming conversations. Explicit SDK paths
`HAOCODE_STORAGE_PATH` and `HAOCODE_SESSION_PATH` take precedence.

Resume from the original working directory. Only one process can write
a session at a time. Reopen it after a conflicting update. The CLI restores
a saved plan as read-only. It asks for approval again when reopening a
previous `auto` or `full` session unless you specify a permission mode.

For a new text-only conversation, use `hao --mode lightweight` or
`hao exec --mode lightweight "Explain a PHP generator."`. These use
`hao-agent-core` and `hao-ai` directly, without Git context, project
instructions, skills, memory or tools. Omit images, permissions and resume
flags when starting one. Later, use `hao -c` or `hao --session ID` alone.
These sessions keep a local conversation snapshot and are excluded from ACP.

## Models and credentials

For a new chat, command-line flags take precedence over environment variables,
then user preferences in `~/.hao-code-cli/config.json`. Keep credentials out of
this file. The CLI does not mix credentials from the SDK's
`~/.haocode/settings.json`; run `hao doctor` to inspect active config paths,
model routing and installed `sk-wang/hao-code` / `sk-wang/hao-ai` versions. To
use OpenAI Responses by default, save a profile like this.

```json
{
  "provider": "openai",
  "model": "gpt-5.4"
}
```

| Setting | Meaning |
| --- | --- |
| `--provider` or `HAOCODE_PROVIDER` | Select [an API and its key](../README.md#models) |
| `-m`, `--model` or `HAOCODE_MODEL` | Select a model ID. Saved model preferences apply only to the matching provider |
| `HAOCODE_MODELS` | Comma-separated IDs to add to the terminal and ACP model menus |
| `HAOCODE_API_BASE_URL` | Trusted API root for Anthropic, OpenAI or a compatible gateway |
| `HAOCODE_MAX_TURNS` | Override default turns per run (`200`; `0` = unlimited) |
| `models` in `config.json` | Optional per-model `provider`, `base_url`, `api_key_env`, `context_window`, `max_tokens` and `thinking` (`off`/`low`/`medium`/`high`/`max` or boolean) for mixing providers in one model menu. Long-lived ACP servers reload `config.json` automatically when modified |

With no provider preference, the first available key wins in the order
Anthropic, OpenAI, DeepSeek. The fallback is Anthropic. The CLI defaults to
`claude-sonnet-4-6` for Anthropic, `gpt-5.4` for OpenAI and `deepseek-flash`
for DeepSeek. When resuming on the same provider, pass `--model` to override
the session's saved model.

For a Chat Completions gateway, set `HAOCODE_API_BASE_URL` to its root and
`OPENAI_API_KEY` to a key issued for that gateway. Run
`hao --provider openai_chat --model MODEL_ID`. The client appends
`/v1/chat/completions`. The other API paths are `/v1/messages` for Anthropic
and `/v1/responses` for OpenAI Responses.

List gateway models together with your other models and route each one to its
own API and key variable:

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

Models without an entry keep using `HAOCODE_PROVIDER`, `HAOCODE_API_BASE_URL`
and that provider's usual key variable. Keep `api_key_env` as a variable name
and set its value in the process environment.

The `deepseek` preset always uses `https://api.deepseek.com`. Flash accepts
images and text, while `deepseek-v4-pro` accepts text. Thinking is on by
default for this preset. Set `HAOCODE_THINKING=false` to disable it.

On macOS, the optional `"deepseekKeychain": true` preference enables a fallback
when `DEEPSEEK_API_KEY` is absent. Create a generic password in Keychain Access
with service `sk-wang.hao-code-cli.deepseek` and account `DEEPSEEK_API_KEY`.
The model worker reads the password. `doctor` only checks whether the item exists.

## Agent Client Protocol

Launch `["/absolute/path/to/hao-code-cli/bin/hao", "acp"]` from an ACP v1
client. Stdout carries newline-delimited JSON-RPC 2.0. Send `initialize`
first, then `session/new` with an absolute `cwd` and `mcpServers: []`.

| Operation | Supported methods |
| --- | --- |
| Session history | `session/list`, `session/load` with replay, `session/resume` without replay, `session/close` |
| Conversation | `session/prompt`, `session/update`, `session/cancel` |
| Permissions | `session/request_permission` with allow-once and reject-once choices |
| Configuration | `session/set_config_option`, `session/set_mode`, `session/set_model` |

Prompts can include text, resource links, embedded text or Base64 images.
Keep each message under 32 MiB. PNG, JPEG, GIF and WebP images can be up
to 5 MiB each before encoding. `session/set_config_option` also exposes a
`thinking` (`thought_level`) selector, and config changes sent while a turn is
running are queued for the next turn. ACP `mcpServers` entries (`stdio`, `http`,
`sse`) and `_meta.systemPrompt` are forwarded to the SDK (inline `mcpServers`
requires `sk-wang/hao-code` with inline MCP support). Audio and delegating file
or terminal operations to the client are unsupported. Available chat commands
include `/doctor`, `/model`, `/permission`, `/context`, `/review` and `/goal`.

## Paseo

Choose one registration for `hao-code`. Both require PHP on the daemon's
`PATH` and credentials available to its user. A desktop app may have a
different environment from your shell. Keep the original registration if
you need to reopen existing generic ACP sessions on Paseo 0.20.3, which
stores plugin sessions in a different format.

### Generic ACP

1. Run `hao paseo` on the daemon machine to print [a configuration snippet](../examples/paseo.json)
   with the local executable path.
2. Merge `agents.providers.hao-code` into `$PASEO_HOME/config.json` (usually
   `~/.paseo/config.json`). Keep `options.supportsMcpServers` set to `false`.
3. Run `paseo reload`, then `paseo provider diagnostic hao-code` and
   `paseo provider models hao-code`. Send `/doctor` to check the CLI's settings.

### Optional provider icon

The [provider plugin](../paseo/index.server.ts) adds an H icon. It runs on
the daemon with access to its files, processes, credentials and network.
Review the plugin source before enabling plugins.

1. Use Paseo 0.20.3 or later on the daemon and client. From the checkout,
   run `npm --prefix paseo ci --legacy-peer-deps --ignore-scripts` followed
   by `npm --prefix paseo run typecheck`.
2. Merge [the plugin settings](../examples/paseo-plugin.json) into the daemon
   config. Set the absolute CLI path, remove `extends` from the `hao-code`
   entry and keep `paseoTools.enabled` false to avoid MCP injection.
3. From the checkout, run the following commands. Keep the directory in
   place because Paseo loads the plugin from it.

```bash
paseo reload
paseo plugin install "$PWD/paseo"
paseo plugin ls
paseo provider diagnostic hao-code
paseo provider models hao-code
```

The plugin should report `running`. A `Ready` diagnostic confirms the ACP
handshake. The first model request checks authentication. Check Paseo's
Auto Accept setting if you expect to approve each action yourself.

## Development

```bash
composer validate --strict
composer run lint
composer test
composer audit --format=plain
```

The tests use a Symfony virtual terminal and a local model fixture.
The CLI runs model calls in a PHP worker so the UI can accept input,
approvals and cancellation while a reply streams. Enable `pcntl` and
`posix` for signal handling and process group cleanup.
