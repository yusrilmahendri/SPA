import assert from "node:assert/strict";
import { randomBytes, randomUUID } from "node:crypto";
import { once } from "node:events";
import { mkdtempSync, rmdirSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";
import { api } from "./api";
import { Sessions } from "./sessions";

test("missing sessions log the route and request ID without credentials", async () => {
    const root = mkdtempSync(join(tmpdir(), "sapa-log-"));
    const token = randomBytes(32).toString("hex");
    const id = randomUUID();
    const request = randomUUID();
    const server = api(new Sessions(root), token).listen(0, "127.0.0.1");
    const info = console.info;
    const lines: string[] = [];
    try {
        await once(server, "listening");
        const addr = server.address();
        assert.ok(addr && typeof addr === "object");
        console.info = (line) => lines.push(line);
        const url = `http://127.0.0.1:${addr.port}/api/sessions/${id}/reconnect`;
        const result = await fetch(url, {
            method: "POST",
            headers: {
                authorization: "Bearer " + token,
                "X-Sapa-Workspace": "2",
                "X-Sapa-Owner": "3",
                "X-Sapa-Account": "5",
                "X-Request-ID": request,
            },
        });
        assert.equal(result.status, 404);
        assert.equal(result.headers.get("x-request-id"), request);
        assert.equal(lines.length, 1);
        assert.ok(!lines[0].includes(token) && !lines[0].includes(id));
        const entry = JSON.parse(lines[0]);
        assert.equal(entry.request_id, request);
        assert.equal(entry.workspace_id, "2");
        assert.equal(entry.account_id, "5");
        assert.equal(entry.endpoint, "/api/sessions/:id/reconnect");
        assert.equal(entry.http_status, 404);
        assert.equal(entry.error_code, "session_not_found");
        assert.equal(entry.exception, "Fault");
        assert.ok(entry.duration_ms >= 0);
        assert.equal((await fetch(url, { method: "POST" })).status, 401);
        assert.equal(JSON.parse(lines[1]).error_code, "authentication_failed");
    } finally {
        console.info = info;
        server.close();
        rmdirSync(root);
    }
});
