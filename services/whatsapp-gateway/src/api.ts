import express from "express";
import { rateLimit } from "express-rate-limit";
import { timingSafeEqual } from "node:crypto";
import { Fault, Sessions } from "./sessions";

export function api(sessions: Sessions, token: string) {
    if (!token || token.length < 32) throw new Error("Missing gateway secret");
    const app = express();
    app.disable("x-powered-by");
    app.disable("etag");
    app.use((req, res, next) => {
        res.set("Cache-Control", "no-store");
        if (req.headers.origin) return res.sendStatus(403);
        res.once("finish", () =>
            console.info(
                JSON.stringify({
                    method: req.method,
                    route: req.route?.path ?? "other",
                    result: res.statusCode,
                    at: new Date(),
                }),
            ),
        );
        next();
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
    app.use((req,res,next)=>{
        const owner = req.get("x-sapa-owner") || "";
        if (!/^[1-9]\d{0,19}$/.test(owner)) return res.sendStatus(403);
        const workspace = req.get("x-sapa-workspace") || "";
        if (!/^[1-9]\d{0,19}$/.test(workspace)) return res.sendStatus(403);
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
        res.status(
            err instanceof Fault
                ? err.status
                : err instanceof SyntaxError
                  ? 400
                  : 503,
        ).json({ error: "request_failed" });
    }) as express.ErrorRequestHandler);
    return app;
}
