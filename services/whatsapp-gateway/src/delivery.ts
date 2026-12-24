import fs from "node:fs";
import { join } from "node:path";

type Receipt = { key: string; id?: string; acks: number[] };

// Durable claims survive gateway restarts, including a crash inside sendMessage.
// Never persist the body or replay a claim with an uncertain result.
export class Delivery {
    private byId = new Map<string, Receipt>();
    private early = new Map<string, number[]>();
    private sending = 0;

    constructor(private dir: string) {
        fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
        for (const name of fs.readdirSync(dir)) {
            if (!name.endsWith(".json")) continue;
            const receipt = this.read(name.slice(0, -5));
            if (receipt?.id) this.byId.set(receipt.id, receipt);
        }
    }
    read(key: string): Receipt | undefined {
        const path = join(this.dir, key + ".json");
        if (fs.existsSync(path))
            return JSON.parse(fs.readFileSync(path, "utf8"));
    }
    private save(row: Receipt) {
        const tmp = join(this.dir, row.key + ".tmp");
        fs.writeFileSync(tmp, JSON.stringify(row), {
            mode: 0o600,
            flush: true,
        });
        fs.renameSync(tmp, join(this.dir, row.key + ".json"));
    }
    ack(id: string, ack: number) {
        if (!id || ![-1, 0, 1, 2, 3, 4].includes(ack)) return;
        const row = this.byId.get(id);
        if (!row) {
            if (this.sending)
                this.early.set(id, [...(this.early.get(id) ?? []), ack]);
            return;
        }
        const last = row.acks.at(-1);
        if (
            last !== undefined &&
            (last === -1 || last >= 3 || (ack === -1 ? last >= 2 : ack <= last))
        )
            return;
        row.acks.push(ack);
        this.save(row);
    }
    async submit(
        key: string,
        send: () => Promise<{ id: { _serialized: string }; ack: number }>,
    ) {
        const prior = this.read(key);
        if (prior) return prior;
        const row: Receipt = { key, acks: [] };
        this.save(row);
        this.sending++;
        try {
            const msg = await send();
            const id = msg?.id?._serialized;
            if (!id) return row;
            row.id = id;
            this.byId.set(id, row);
            this.save(row);
            for (const ack of this.early.get(id) ?? []) this.ack(id, ack);
            this.ack(id, msg.ack);
            return row;
        } finally {
            if (!--this.sending) this.early.clear();
        }
    }
}
