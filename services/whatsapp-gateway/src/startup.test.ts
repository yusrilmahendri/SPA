import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { join } from "node:path";
import test from "node:test";

test("invalid gateway settings fail before opening sessions", () => {
    const token = "test".repeat(10);
    for (const [name, value] of [
        ["PORT", "65536"],
        ["WHATSAPP_GATEWAY_TOKEN", "short"],
        ["CHROME_PATH", join(__dirname, "missing-chrome")],
    ]) {
        const result = spawnSync(
            process.execPath,
            [join(__dirname, "main.js")],
            {
                env: {
                    ...process.env,
                    PORT: "3001",
                    WHATSAPP_GATEWAY_TOKEN: token,
                    [name]: value,
                },
                timeout: 5000,
                encoding: "utf8",
            },
        );
        assert.equal(result.status, 1);
        assert.ok(result.stderr.includes(name));
        assert.ok(!result.stderr.includes(token));
    }
});

test("an unmarked Chrome profile cannot be claimed by a new session", async () => {
    const { Sessions, Fault } = await import("./sessions.js");
    const { mkdtempSync, mkdirSync, existsSync, rmdirSync } =
        await import("node:fs");
    const { tmpdir } = await import("node:os");
    const { randomUUID } = await import("node:crypto");
    const root = mkdtempSync(join(tmpdir(), "sapa-unowned-"));
    const id = randomUUID();
    const profile = join(root, "session-" + id);
    mkdirSync(profile);
    try {
        const sessions = new Sessions(root);
        await assert.rejects(
            sessions.change(id, "2:1", false),
            (error) =>
                error instanceof Fault &&
                error.status === 404 &&
                error.reason === "session_not_found",
        );
        assert.throws(
            () => sessions.create(id, "2:1"),
            (error) =>
                error instanceof Fault &&
                error.status === 409 &&
                error.reason === "unowned_profile",
        );
        assert.ok(existsSync(profile));
        assert.ok(!existsSync(join(root, id + ".owner")));
    } finally {
        rmdirSync(profile);
        rmdirSync(root);
    }
});
