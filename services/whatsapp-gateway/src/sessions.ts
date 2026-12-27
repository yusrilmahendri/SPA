import { logFailure } from "./diagnostics";
import { Delivery } from "./delivery";
import { Client, LocalAuth } from "whatsapp-web.js";
import type { Browser } from "puppeteer" with { "resolution-mode": "import" };
import { join } from "node:path";
import fs from "node:fs";
import QRCode from "qrcode";

export const uuid =
    /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/;
type Phase =
    | "disconnected"
    | "initializing"
    | "waiting_qr"
    | "authenticated"
    | "connected"
    | "failed";
export class Fault extends Error {
    constructor(public status: number, public reason = "request_failed") {
        super("Gateway request failed");
    }
}

export async function launchBrowser(userDataDir?: string) {
    const { launch } = await import("puppeteer");
    return launch({
        headless: true,
        executablePath: process.env.CHROME_PATH || undefined,
        userDataDir,
        env: {
            HOME: process.env.HOME,
            PATH: process.env.PATH,
            LANG: process.env.LANG,
            TMPDIR: process.env.TMPDIR,
            XDG_RUNTIME_DIR: process.env.XDG_RUNTIME_DIR,
        },
        handleSIGINT: false,
        handleSIGTERM: false,
        handleSIGHUP: false,
    });
}

// Launch Chrome directly with its normal sandbox and automation settings.
// Let LocalAuth select the profile; pass a local DevTools connection to the library.
function realClient(id: string, root: string) {
    const auth = new LocalAuth({ clientId: id, dataPath: root });
    const client = new Client({
        authStrategy: auth,
        webVersionCache: { type: "none" },
        qrMaxRetries: 6,
        authTimeoutMs: 90000,
        deviceName: "Sapa",
    });
    let browser: Browser | undefined,
        closed = false;
    const prepare = auth.beforeBrowserInitialized.bind(auth);
    auth.beforeBrowserInitialized = async () => {
        // The library can call this hook again during a remote logout.
        if (closed || browser) return;
        await prepare();
        const opts = (
            client as unknown as {
                options: {
                    puppeteer: {
                        userDataDir: string;
                        browserWSEndpoint: string;
                    };
                };
            }
        ).options.puppeteer;
        browser = await launchBrowser(opts.userDataDir);
        if (closed) {
            await browser.close();
            throw new Fault(409);
        }
        opts.browserWSEndpoint = browser.wsEndpoint();
    };
    const destroy = client.destroy.bind(client);
    // A QR retry limit can trigger both the disconnected event and library teardown.
    // Only one close operation may own the profile at a time.
    let closing: Promise<void> | undefined;
    client.destroy = () => {
        closed = true;
        return closing ??= destroy().finally(async () => {
            if (browser?.connected) await browser.close();
        });
    };
    return client;
}

export class Session {
    phase: Phase = "initializing";
    phone: string | null = null;
    private delivery: Delivery;
    private qr?: string;
    private failure?: string;
    private expiry = 0;
    private sequence = 0;
    private live = true;
    private client: Client;
    private startup: Promise<void>;
    private closing?: Promise<void>;
    private watch: NodeJS.Timeout;
    constructor(
        readonly id: string,
        readonly owner: string,
        root: string,
        factory = realClient,
    ) {
        const c = (this.client = factory(id, root));
        this.delivery = new Delivery(join(root, "delivery-" + id));
        c.on("message_ack", (message, ack) => {
            if (this.live && message.fromMe)
                this.delivery.ack(message.id._serialized, ack);
        });
        this.watch = setTimeout(() => this.fail("failed", "timeout"), 120000);
        this.watch.unref();
        c.on("qr", (value) => {
            if (!this.live) return;
            this.clear();
            this.phase = "waiting_qr";
            const n = ++this.sequence;
            const ttl = n === 1 ? 58000 : 19000;
            this.expiry = Date.now() + ttl;
            // Allow a delayed rotation, but don't leave an expired QR polling for a minute.
            this.watch = setTimeout(() => this.fail("failed", "qr_timeout"), ttl + 10000);
            this.watch.unref();
            QRCode.toDataURL(value, { width: 352, margin: 4 })
                .then((img) => {
                    if (
                        this.live &&
                        this.phase === "waiting_qr" &&
                        this.sequence === n
                    )
                        this.qr = img;
                })
                .catch(() => this.fail("failed", "qr_encoding"));
        });
        c.on("authenticated", () => {
            if (!this.live) return;
            this.clear();
            this.phase = "authenticated";
            this.watch = setTimeout(() => this.fail("failed", "timeout"), 120000);
            this.watch.unref();
        });
        c.on("ready", () => {
            if (!this.live) return;
            this.clear();
            const wid = c.info?.wid;
            this.phone =
                wid?.server === "c.us" && /^\d{6,15}$/.test(wid.user)
                    ? "+" + wid.user
                    : null;
            this.phase = "connected";
            c.pupBrowser?.once("disconnected", () => this.fail("disconnected"));
        });
        c.on("auth_failure", () => this.fail("failed", "auth_failure"));
        c.on("disconnected", (reason) => {
            if (!this.live) return;
            if (String(reason) === "Max qrcode retries reached") {
                this.fail("failed", "qr_timeout");
                return;
            }
            this.fail("disconnected");
            if (reason === "LOGOUT") {
                this.closing = this.closing!.then(() =>
                    fs.promises.rm(join(root, "session-" + id), {
                        recursive: true,
                        force: true,
                        maxRetries: 5,
                    }),
                ).catch(() => {
                    this.phase = "failed";
                });
            }
        });
        this.startup = c.initialize().catch((error) => {
            if (!this.live) return;
            const reason = error instanceof Error && error.name === "TimeoutError"
                ? "timeout" : "browser_initialization_failed";
            logFailure(reason, error);
            this.fail("failed", reason);
        });
    }
    private clear() {
        clearTimeout(this.watch);
        this.qr = undefined;
        this.expiry = 0;
    }
    private fail(phase: Phase, reason?: string) {
        if (!this.live) return;
        this.phase = phase;
        this.failure = reason;
        this.live = false;
        this.clear();
        this.phone = null;
        this.closing = this.client.destroy().catch(() => {});
    }
    view(show = false) {
        const ttl = Math.max(0, this.expiry - Date.now());
        if (!ttl) this.qr = undefined;
        return {
            status: this.phase,
            failure: this.failure,
            phone: this.phone,
            ...(show ? { qr: this.qr ?? null, expiresIn: ttl } : {}),
        };
    }
    async send(body: {
        key: string;
        phone: string;
        text: string;
        sender: string;
    }) {
        const { key, phone, text, sender } = body ?? {};
        if (
            typeof key !== "string" ||
            !/^[a-f0-9]{64}$/.test(key) ||
            typeof phone !== "string" ||
            !/^\+[1-9]\d{6,14}$/.test(phone) ||
            typeof text !== "string" ||
            !text.trim() ||
            [...text].length > 4096
        )
            throw new Fault(422);
        if (
            !this.live ||
            this.phase !== "connected" ||
            !this.phone ||
            sender !== this.phone
        )
            throw new Fault(409);
        const prior = this.delivery.read(key);
        if (prior) return prior;
        if ((await this.client.getState().catch(() => null)) !== "CONNECTED") {
            this.fail("disconnected");
            throw new Fault(409);
        }
        // Self-chat uses the authenticated identity. Number lookup may return
        // a private LID instead of a phone JID for an individual contact.
        const target =
            phone === this.phone
                ? this.client.info.wid._serialized
                : (await this.client.getNumberId(phone.slice(1)))?._serialized;
        if (!target || !/^\d+@(c\.us|lid)$/.test(target)) throw new Fault(422);
        if (!this.live || this.phase !== "connected" || sender !== this.phone)
            throw new Fault(409);
        return this.delivery.submit(key, () =>
            this.client.sendMessage(target, text, {
                sendSeen: false,
                linkPreview: false,
            }),
        );
    }
    async receipts(keys: string[]) {
        if (
            !Array.isArray(keys) ||
            keys.length > 100 ||
            keys.some((k) => typeof k !== "string" || !/^[a-f0-9]{64}$/.test(k))
        )
            throw new Fault(422);
        const rows = keys
            .map((k) => this.delivery.read(k))
            .filter((row) => row !== undefined);
        // Recover missed events from the authenticated client's own message store.
        for (const row of rows) {
            if (
                !row.id ||
                !this.live ||
                this.phase !== "connected" ||
                [-1, 3, 4].includes(row.acks.at(-1) ?? 0)
            )
                continue;
            const msg = await this.client
                .getMessageById(row.id)
                .catch(() => null);
            if (msg?.fromMe && msg.id._serialized === row.id)
                this.delivery.ack(row.id, msg.ack);
        }
        return keys.map((k) => this.delivery.read(k)).filter(Boolean);
    }
    async contacts() {
        if (!this.live || this.phase !== "connected") throw new Fault(409);
        const contacts = await this.client.getContacts();
        if (!this.live) throw new Fault(409);
        return contacts
            .filter(
                (c) =>
                    c.isMyContact &&
                    c.isUser &&
                    c.isWAContact &&
                    !c.isGroup &&
                    !c.isMe &&
                    !c.isBlocked &&
                    ["c.us", "lid"].includes(c.id.server) &&
                    (c.id.server !== "lid" || c.number !== c.id.user) &&
                    /^\d{6,15}$/.test(c.number),
            )
            .map((c) => ({
                name: (c.name || c.pushname || c.number).slice(0, 120),
                phone: "+" + c.number,
            }));
    }
    async stop(unlink = false) {
        const connected =
            this.phase === "connected" || this.phase === "authenticated";
        this.live = false;
        this.clear();
        this.phase = "disconnected";
        this.phone = null;
        let unlinked = false;
        if (unlink && connected) {
            try {
                await this.client.logout();
                unlinked = true;
            } catch {}
        }
        if (this.closing) await this.closing;
        else await this.client.destroy().catch(() => {});
        await Promise.race([
            this.startup,
            new Promise<void>((resolve) => setTimeout(resolve, 4000).unref()),
        ]);
        await this.client.destroy().catch(() => {});
        return unlinked;
    }
}

export class Sessions {
    private sessions = new Map<string, Session>();
    private busy = new Set<string>();
    constructor(
        private root: string,
        private factory = realClient,
    ) {
        fs.mkdirSync(root, { recursive: true, mode: 0o700 });
        fs.chmodSync(root, 0o700);
    }
    private marker(id: string) {
        return join(this.root, id + ".owner");
    }
    recover() {
        for (const file of fs.readdirSync(this.root)) {
            if (!file.endsWith(".owner")) continue;
            const id = file.slice(0, -6);
            if (!uuid.test(id)) continue;
            const owner = fs.readFileSync(this.marker(id), "utf8");
            if (/^(?:[1-9]\d{0,19}:)?[1-9]\d{0,19}$/.test(owner))
                this.create(id, owner);
        }
    }
    get(id: string, owner: string) {
        if (!uuid.test(id)) throw new Fault(400);
        if (this.busy.has(id)) throw new Fault(409);
        const session = this.sessions.get(id);
        if (!session) throw new Fault(404, "session_not_found");
        if (session.owner !== owner) throw new Fault(403);
        return session;
    }
    create(id: string, owner: string) {
        if (!uuid.test(id) || !/^(?:[1-9]\d{0,19}:)?[1-9]\d{0,19}$/.test(owner))
            throw new Fault(400);
        if (this.busy.has(id)) throw new Fault(409);
        if (this.sessions.has(id)) return this.get(id, owner);
        if (fs.existsSync(this.marker(id))) {
            if (fs.readFileSync(this.marker(id), "utf8") !== owner)
                throw new Fault(403);
        } else if (fs.existsSync(join(this.root, "session-" + id))) {
            // Never assign a pre-existing Chrome profile to an unverified owner.
            throw new Fault(409, "unowned_profile");
        } else
            fs.writeFileSync(this.marker(id), owner, {
                mode: 0o600,
                flag: "wx",
            });
        const s = new Session(id, owner, this.root, this.factory);
        this.sessions.set(id, s);
        return s;
    }
    async change(id: string, owner: string, remove: boolean) {
        const session = this.get(id, owner);
        if (!remove && !["failed", "disconnected"].includes(session.phase))
            return session.view();
        this.busy.add(id);
        try {
            const unlinked = await session.stop(remove);
            if (remove) {
                await fs.promises.rm(join(this.root, "session-" + id), {
                    recursive: true,
                    force: true,
                    maxRetries: 5,
                });
                fs.unlinkSync(this.marker(id));
                this.sessions.delete(id);
                return { status: "disconnected", unlinked };
            }
            const next = new Session(id, owner, this.root, this.factory);
            this.sessions.set(id, next);
            return next.view();
        } finally {
            this.busy.delete(id);
        }
    }
    async shutdown() {
        await Promise.all([...this.sessions.values()].map((s) => s.stop()));
    }
}
