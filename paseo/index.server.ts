import { createHash } from "node:crypto";
import { existsSync, statSync } from "node:fs";
import { homedir } from "node:os";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import type { PluginServerContext } from "@getpaseo/plugin/server";
import { runAcpProvider } from "@getpaseo/plugin/server/acp";

function resolveCommand(): [string, ...string[]] {
  try {
    const bundled = fileURLToPath(new URL("../bin/hao", import.meta.url));
    if (existsSync(bundled)) {
      return [bundled, "acp"];
    }
  } catch {
    // Fall back to PATH lookup if loaded without a file-backed import.meta.url.
  }
  return ["hao", "acp"];
}

function configFingerprint(): string {
  const cliHome = process.env.HAOCODE_CLI_HOME || join(homedir(), ".hao-code-cli");
  const configPath = join(cliHome, "config.json");
  try {
    const stat = statSync(configPath);
    return `${configPath}:${stat.mtimeMs}:${stat.size}`;
  } catch {
    return `${configPath}:missing`;
  }
}

export default function contribute(server: PluginServerContext) {
  const registration = runAcpProvider({
    id: "hao-code",
    label: "Hao Code",
    description: "Hao Code CLI · PHP coding agent",
    icon: "icon.svg",
    command: resolveCommand(),
    acpOptions: {
      waitForInitialCommands: true,
    },
    transformers: [
      {
        sessionOpen({ systemPrompt }) {
          if (typeof systemPrompt === "string" && systemPrompt.trim() !== "") {
            return { metadata: { systemPrompt: systemPrompt.trim() } };
          }
          return {};
        },
      },
    ],
  });

  const baseKey = registration.getCatalogCacheKey?.bind(registration);
  server.registerProvider({
    ...registration,
    async getCatalogCacheKey(options) {
      const parent = baseKey ? await baseKey(options) : "acp:hao-code";
      return createHash("sha256")
        .update(`${parent}:${configFingerprint()}`)
        .digest("hex");
    },
  });
  return () => {};
}
