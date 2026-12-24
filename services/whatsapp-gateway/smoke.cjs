const { Sessions } = require("./dist/sessions");
const { randomUUID } = require("node:crypto");
const { mkdtempSync, rmdirSync } = require("node:fs");
const dir = mkdtempSync(".sessions-smoke-");
const store = new Sessions(dir);
const id = randomUUID();
async function main() {
    const session = store.create(id, "1");
    const started = Date.now();
    let previous = "";
    try {
        while (Date.now() - started < 95000) {
            const { status, qr } = session.view(true);
            if (status !== previous) {
                console.log(status);
                previous = status;
            }
            if (qr?.startsWith("data:image/png;base64,")) {
                console.log("Actual QR PNG received, image withheld");
                return;
            }
            if (status === "failed" || status === "disconnected") break;
            await new Promise((resolve) => setTimeout(resolve, 500));
        }
        process.exitCode = 1;
    } finally {
        await store.change(id, "1", true);
        rmdirSync(dir);
        console.log("Temporary session removed");
    }
}
main().catch(() => {
    console.error("Smoke test failed");
    process.exitCode = 1;
});
