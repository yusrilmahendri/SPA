import { logFailure } from "./diagnostics";
import { api } from "./api";
import { launchBrowser, Sessions } from "./sessions";
import { resolve } from "node:path";
import { accessSync, constants } from "node:fs";
import { createServer } from "node:http";

process.umask(0o077);
const port = Number(process.env.PORT ?? 3001);
const token = process.env.WHATSAPP_GATEWAY_TOKEN || "";
const server = createServer();
let sessions: Sessions | undefined;
let stopping = false;

async function stop(code: number) {
    if (stopping) return;
    stopping = true;
    server.close();
    try {
        await sessions?.shutdown();
    } catch {
        console.error("Gateway gagal menutup sesi.");
        code = 1;
    }
    process.exit(code);
}

function fail(message: string, error?: unknown) {
    console.error(message);
    if (error) logFailure("gateway_process_failed", error);
    void stop(1);
}

async function start() {
    if (!Number.isInteger(port) || port < 1 || port > 65535)
        return fail("PORT gateway harus bilangan bulat 1–65535.");
    if (token.trim().length < 32)
        return fail("WHATSAPP_GATEWAY_TOKEN minimal 32 karakter.");

    if (process.env.CHROME_PATH) {
        try {
            accessSync(process.env.CHROME_PATH, constants.X_OK);
        } catch (error) {
            return fail(
                "CHROME_PATH tidak ditemukan atau tidak dapat dieksekusi.",
                error,
            );
        }
    }

    // Puppeteer creates a disposable profile when no userDataDir is supplied.
    try {
        const browser = await launchBrowser();
        try {
            console.info("Puppeteer:", await browser.version());
        } finally {
            await browser.close();
        }
    } catch (error) {
        return fail(
            "Puppeteer gagal menjalankan Chrome/Chromium. Periksa CHROME_PATH, instalasi browser, izin eksekusi dan sandbox.",
            error,
        );
    }

    server.on("error", (error: NodeJS.ErrnoException) =>
        fail(
            error.code === "EADDRINUSE"
                ? `Port ${port} sudah digunakan. Periksa gateway aktif.`
                : `Gateway gagal mendengarkan 127.0.0.1:${port}.`,
            error,
        ),
    );
    server.listen(port, "127.0.0.1", () => {
        // Only the process holding the port may open persistent profiles.
        try {
            sessions = new Sessions(
                resolve(process.env.SESSION_DIR || ".sessions"),
            );
            sessions.recover();
            server.on("request", api(sessions, token));
            console.info(`Sapa gateway http://127.0.0.1:${port}/health`);
        } catch (error) {
            fail(
                "Gateway gagal memulihkan sesi. Periksa SESSION_DIR dan izin baca/tulis.",
                error,
            );
        }
    });
}

process.on("SIGINT", () => void stop(0));
process.on("SIGHUP", () => void stop(0));
process.on("SIGTERM", () => void stop(0));
process.on("uncaughtException", (error) =>
    fail("Gateway process failed", error),
);
process.on("unhandledRejection", (error) => fail("Gateway task failed", error));
start().catch((error) => fail("Gateway gagal dimulai.", error));
