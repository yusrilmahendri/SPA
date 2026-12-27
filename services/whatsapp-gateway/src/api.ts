import express from "express";
import { rateLimit } from "express-rate-limit";
import { exceptionType, requestContext } from "./diagnostics";
import { randomUUID, timingSafeEqual } from "node:crypto";
import { Fault, Sessions } from "./sessions";

export function api(sessions: Sessions, token: string) {
    if (!token || token.length < 32) throw new Error("Missing gateway secret");
    const app = express();
    app.disable("x-powered-by");
    app.disable("etag");
    app.use((req, res, next) => {
        res.set("Cache-Control", "no-store");
        const start = performance.now();
        const supplied = req.get("x-request-id") || "";
        const context = {
            request_id: /^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/.test(
                supplied,
            )
                ? supplied
                : randomUUID(),
            workspace_id: undefined as string | undefined,
            account_id: undefined as string | undefined,
            endpoint: undefined as string | undefined,
        };
        res.set("X-Request-ID", context.request_id);
        res.once("finish", () => {
            const codes: Record<number, string> = {
                401: "authentication_failed",
                403: "access_denied",
                409: "session_conflict",
                429: "rate_limited",
            };
            console.info(
                JSON.stringify({
                    ...context,
                    method: req.method,
                    endpoint: req.route?.path ?? context.endpoint ?? "other",
                    http_status: res.statusCode,
                    duration_ms: Math.round(performance.now() - start),
                    exception: res.locals.exception ?? null,
                    error_code:
                        res.locals.errorCode ??
                        codes[res.statusCode] ??
                        (res.statusCode >= 400 ? "request_failed" : null),
                    at: new Date(),
                }),
            );
        });
        if (req.headers.origin) return res.sendStatus(403);
        requestContext.run(context, next);
    });
    app.get("/health", (_, res) => res.json({ ok: true }));
    app.use(rateLimit({ windowMs: 60000, limit: 600, legacyHeaders: false }));
    app.use((req, res, next) => {
        const got = Buffer.from(req.get("authorization") || "");
        const expected = Buffer.from("Bearer " + token);
        if (got.length !== expected.length || !timingSafeEqual(got, expected))
            return res.sendStatus(401);
        next();
    });
    app.get("/api/resources", (_, res) =>
        res.json({
            rss: process.memoryUsage().rss,
            uptime: Math.floor(process.uptime()),
            cpuMicros: process.cpuUsage().user,
        }),
    );
    app.use((req, res, next) => {
        const owner = req.get("x-sapa-owner") || "";
        if (!/^[1-9]\d{0,19}$/.test(owner)) return res.sendStatus(403);
        const workspace = req.get("x-sapa-workspace") || "";
        if (!/^[1-9]\d{0,19}$/.test(workspace)) return res.sendStatus(403);
        const context = requestContext.getStore()!;
        context.workspace_id = workspace;
        const account = req.get("x-sapa-account") || "";
        if (/^[1-9]\d{0,19}$/.test(account)) context.account_id = account;
        const endpoint = req.path.replace(/\/[0-9a-f-]{36}(?=\/|$)/, "/:id");
        if (
            /^\/api\/sessions(?:\/:id(?:\/(?:reconnect|qr|status|messages|receipts|contacts))?)?$/.test(
                endpoint,
            )
        )
            context.endpoint = endpoint;
        // Existing session markers belong to the original workspace.
        res.locals.owner = workspace === "1" ? owner : workspace + ":" + owner;
        next();
    });
    app.use(express.json({ limit: "32kb" }));
    const base = "/api/sessions";
    app.post(base, rateLimit({ limit: 15, windowMs: 60000 }), (req, res) => {
        if (typeof req.body?.id !== "string") throw new Fault(400);
        res.json(sessions.create(req.body.id, res.locals.owner).view());
    });
    app.get(base + "/:id/status", (req, res) =>
        res.json(sessions.get(String(req.params.id), res.locals.owner).view()),
    );
    app.get(base + "/:id/qr", (req, res) =>
        res.json(
            sessions.get(String(req.params.id), res.locals.owner).view(true),
        ),
    );
    app.post(base + "/:id/reconnect", async (req, res) =>
        res.json(
            await sessions.change(
                String(req.params.id),
                res.locals.owner,
                false,
            ),
        ),
    );
    app.delete(base + "/:id", async (req, res) =>
        res.json(
            await sessions.change(
                String(req.params.id),
                res.locals.owner,
                true,
            ),
        ),
    );
    app.post(
        base + "/:id/contacts",
        rateLimit({ limit: 12, windowMs: 60000 }),
        async (req, res) => {
            if (req.body?.approved !== true) throw new Fault(422);
            res.json({
                contacts: await sessions
                    .get(String(req.params.id), res.locals.owner)
                    .contacts(),
            });
        },
    );
    app.post(base + "/:id/messages", async (req, res) => {
        res.json(
            await sessions
                .get(String(req.params.id), res.locals.owner)
                .send(req.body),
        );
    });
    app.post(base + "/:id/receipts", async (req, res) => {
        res.json({
            receipts: await sessions
                .get(String(req.params.id), res.locals.owner)
                .receipts(req.body?.keys),
        });
    });
    app.use(((err, req, res, next) => {
        res.locals.exception =
            err instanceof Fault ? "Fault" : exceptionType(err);
        if (err instanceof Fault && err.reason !== "request_failed")
            res.locals.errorCode = err.reason;
        res.status(
            err instanceof Fault
                ? err.status
                : err instanceof SyntaxError
                  ? 400
                  : 503,
        ).json({ error: err instanceof Fault ? err.reason : "request_failed" });
    }) as express.ErrorRequestHandler);
    return app;
}
