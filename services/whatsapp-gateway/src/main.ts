import { api } from "./api";
import { Sessions } from "./sessions";
import { resolve } from "node:path";

process.umask(0o077);
const sessions = new Sessions(resolve(process.env.SESSION_DIR || ".sessions"));
const app = api(sessions, process.env.WHATSAPP_GATEWAY_TOKEN || "");
const server = app.listen(Number(process.env.PORT || 3001), "127.0.0.1", () => {
    sessions.recover();
    console.info("Sapa gateway listening on loopback");
});
const stop = async () => {
    server.close();
    await sessions.shutdown();
    process.exit(0);
};
process.once("SIGINT", stop);
process.once("SIGTERM", stop);
process.on("uncaughtException", () => {
    console.error("Gateway process failed");
    process.exit(1);
});
process.on("unhandledRejection", () => {
    console.error("Gateway task failed");
    process.exit(1);
});
