import type { PluginServerContext } from "@getpaseo/plugin/server";
import { runAcpProvider } from "@getpaseo/plugin/server/acp";

export default function contribute(server: PluginServerContext) {
  server.registerProvider(runAcpProvider({
    id: "hao-code",
    label: "Hao Code",
    description: "Hao Code CLI · PHP coding agent",
    icon: "icon.svg",
    command: ["hao", "acp"],
  }));
  return () => {};
}
