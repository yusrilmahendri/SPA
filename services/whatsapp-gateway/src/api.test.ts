import test from "node:test";
import assert from "node:assert/strict";
import { randomBytes, randomUUID } from "node:crypto";
import { mkdtempSync, existsSync, mkdirSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { EventEmitter, once } from "node:events";
import type { Client } from "whatsapp-web.js";
import { Sessions } from "./sessions";
import { api } from "./api";

class TestClient extends EventEmitter {
    info = {
        wid: {
            user: "6281234567890",
            server: "c.us",
            _serialized: "6281234567890@c.us",
        },
    };
    loggedOut = false;
    reads = 0;
    sent = 0;
    async getMessageById() {
        return null;
    }
    async getState() {
        return "CONNECTED";
    }
    async getNumberId(user: string) {
        return { server: "c.us", _serialized: user + "@c.us" };
    }
    async sendMessage(to: string, text: string) {
        this.sent++;
        assert.equal(to, "6281234567891@c.us");
        assert.equal(text, "Halo");
        const msg = { id: { _serialized: "true_test" }, ack: 0, fromMe: true };
        this.emit("message_ack", msg, 1);
        return msg;
    }
    async initialize() {}
    async logout() {
        this.loggedOut = true;
    }
    async destroy() {}
    async getContacts() {
        this.reads++;
        const row = {
            isUser: true,
            isMyContact: true,
            isWAContact: true,
            id: { server: "c.us" },
            number: "6281234567890",
            name: "Example",
        };
        return [
            row,
            { ...row, isGroup: true },
            { ...row, isMyContact: false },
            { ...row, isMe: true },
            { ...row, isBlocked: true },
        ];
    }
}
function fixture() {
    const root = mkdtempSync(join(tmpdir(), "sapa-test-"));
    const clients: TestClient[] = [];
    const factory = () => {
        const c = new TestClient();
        clients.push(c);
        return c as unknown as Client;
    };
    return { root, clients, factory, sessions: new Sessions(root, factory) };
}
test("ready only, failure, reconnect, session recovery, logout and isolation", async () => {
    const { root, clients, factory, sessions } = fixture();
    const id = randomUUID(),
        other = randomUUID();
    try {
        const a = sessions.create(id, "7");
        assert.equal(sessions.create(id, "7"), a);
        assert.throws(() => sessions.create(id, "8"));
        assert.equal(clients.length, 1);
        assert.equal(a.phase, "initializing");
        clients[0].emit("authenticated");
        assert.equal(a.phase, "authenticated");
        await assert.rejects(() => a.contacts());
        clients[0].emit("ready");
        assert.equal(a.phase, "connected");
        assert.equal(clients[0].reads, 0);
        assert.equal((await a.contacts()).length, 1);
        clients[0].emit("disconnected", "NETWORK");
        assert.equal(a.view().status, "disconnected");
        await sessions.change(id, "7", false);
        clients[1].emit("auth_failure");
        assert.equal(sessions.get(id, "7").phase, "failed");
        sessions.create(other, "8");
        await sessions.shutdown();
        const recovered = new Sessions(root, factory);
        recovered.recover();
        const current = recovered.get(id, "7");
        assert.equal(current.phase, "initializing");
        assert.throws(() => recovered.get(id, "8"));
        for (const device of clients.slice(3)) device.emit("ready");
        mkdirSync(join(root, "session-" + id));
        const result = await recovered.change(id, "7", true);
        assert.ok("unlinked" in result && result.unlinked);
        assert.equal(clients.filter((c) => c.loggedOut).length, 1);
        assert.ok(!existsSync(join(root, "session-" + id)));
        assert.throws(() => recovered.get(id, "7"));
        assert.equal(recovered.get(other, "8").phase, "connected");
        await recovered.shutdown();
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
});
test("loopback API checks token, owner, ID and explicit consent", async () => {
    const { root, clients, sessions } = fixture();
    const token = randomBytes(32).toString("hex");
    const server = api(sessions, token).listen(0, "127.0.0.1");
    await once(server, "listening");
    const addr = server.address();
    assert.ok(addr && typeof addr === "object");
    const url = "http://127.0.0.1:" + addr.port + "/api/sessions";
    const id = randomUUID();
    const headers = {
        "x-sapa-owner": "9",
        "x-sapa-workspace": "1",
        authorization: "Bearer " + token,
        "content-type": "application/json",
    };
    const post = (path: string, body: object) =>
        fetch(url + path, {
            method: "POST",
            headers,
            body: JSON.stringify(body),
        });
    try {
        const health = await fetch(new URL("/health", url));
        assert.equal(health.status, 200);
        assert.deepEqual(await health.json(), { ok: true });
        const metrics=url.replace("/sessions","/resources")
        assert.equal((await fetch(metrics)).status,401)
        const response=await fetch(metrics,{headers:{authorization:headers.authorization}})
        assert.equal(response.status,200)
        assert.ok((await response.json()).rss>0)
        assert.equal((await fetch(url + "/" + id + "/qr")).status, 401);
        assert.equal((await post("", { id: "invalid" })).status, 400);
        assert.equal((await post("", { id })).status, 200);
        assert.equal(
            (
                await fetch(url + "/" + id + "/qr", {
                    headers: { ...headers, "x-sapa-workspace": "2" },
                })
            ).status,
            403,
        );
        assert.equal(
            (
                await fetch(url + "/" + id + "/qr", {
                    headers: { ...headers, "x-sapa-workspace": "" },
                })
            ).status,
            403,
        );
        assert.equal(
            (
                await fetch(url + "/" + id + "/status", {
                    headers: { ...headers, "x-sapa-owner": "10" },
                })
            ).status,
            403,
        );
        assert.equal(
            (await fetch(url + "/" + id + "/qr", { headers })).headers.get(
                "cache-control",
            ),
            "no-store",
        );
        const path = "/" + id + "/messages";
        const body = {
            phone: "+6281234567891",
            sender: "+6281234567890",
            text: "Halo",
            key: "a".repeat(64),
        };
        assert.equal((await post(path, body)).status, 409);
        clients[0].emit("ready");
        assert.equal(
            (await post(path, { ...body, phone: "group@g.us" })).status,
            422,
        );
        const replies = await Promise.all([post(path, body), post(path, body)]);
        assert.equal(clients[0].sent, 1);
        assert.equal(replies[0].status, 200);
        const msg = { id: { _serialized: "true_test" }, fromMe: true };
        for (const ack of [2, 1, 3, 2])
            clients[0].emit("message_ack", msg, ack);
        assert.deepEqual(
            await (
                await post("/" + id + "/receipts", { keys: [body.key] })
            ).json(),
            { receipts: [{ key: body.key, id: "true_test", acks: [1, 2, 3] }] },
        );
        assert.equal((await post("/" + id + "/contacts", {})).status, 422);
        assert.equal(clients[0].reads, 0);
        assert.equal(
            (await post("/" + id + "/contacts", { approved: true })).status,
            200,
        );
        assert.equal(
            (await fetch(url + "/" + id, { method: "DELETE", headers })).status,
            200,
        );
    } finally {
        server.close();
        await sessions.shutdown();
        rmSync(root, { recursive: true, force: true });
    }
});

test("self chat uses the logged-in identity even when lookup is unavailable", async () => {
    const { root, clients, sessions } = fixture();
    try {
        const s = sessions.create(randomUUID(), "7");
        const c = clients[0];
        c.emit("ready");
        c.getNumberId = async () => {
            throw Error("no self lookup");
        };
        c.sendMessage = async (to, text) => {
            assert.equal(to, "6281234567890@c.us");
            assert.equal(text, "Self");
            return { id: { _serialized: "true_self" }, ack: 0, fromMe: true };
        };
        const row = await s.send({
            key: "b".repeat(64),
            phone: s.phone!,
            sender: s.phone!,
            text: "Self",
        });
        assert.equal(row.id, "true_self");
    } finally {
        await sessions.shutdown();
        rmSync(root, { recursive: true, force: true });
    }
});

test("unknown send result is never replayed after restart", async () => {
    const { root, clients, sessions, factory } = fixture();
    const id = randomUUID();
    const body = {
        key: "c".repeat(64),
        phone: "+6281234567891",
        sender: "+6281234567890",
        text: "Halo",
    };
    try {
        const s = sessions.create(id, "7");
        clients[0].emit("ready");
        clients[0].sendMessage = async () => {
            throw Error("connection lost");
        };
        await assert.rejects(() => s.send(body));
        await sessions.shutdown();
        const recovered = new Sessions(root, factory);
        recovered.recover();
        clients[1].emit("ready");
        assert.deepEqual(await recovered.get(id, "7").send(body), {
            key: body.key,
            acks: [],
        });
        assert.equal(clients[1].sent, 0);
        await recovered.shutdown();
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
});
