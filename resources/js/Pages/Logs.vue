<script setup lang="ts">
import Layout from "@/Layouts/AuthenticatedLayout.vue";
import Pager from "@/Components/Pager.vue";
import { router, usePoll } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { Archive } from "lucide-vue-next";
import RemovalDialog from "@/Components/RemovalDialog.vue";
import { useSelection } from "@/Utils/selection";
const p = defineProps<{
    archived: boolean;
    campaign?: any;
    items: any;
    counts: Record<string, number>;
}>();
const path = location.pathname,
    status = new URLSearchParams(location.search).get("status") || "";
const dialog = ref<InstanceType<typeof RemovalDialog>>();
const { ids, eligible, all } = useSelection(() =>
    p.items.data.filter((r: any) => r.can_archive).map((r: any) => r.id),
);
const poll = usePoll(5000, { only: ["items", "counts", "campaign"] });
const total = computed(() =>
    Object.values(p.counts).reduce((a, b) => a + b, 0),
);
const progress = computed(() =>
    Math.round(
        (100 *
            (total.value -
                (p.counts.pending || 0) -
                (p.counts.processing || 0))) /
            Math.max(total.value, 1),
    ),
);
function act(a: string) {
    if (confirm(a + " broadcast ini?"))
        router.post("/broadcasts/" + p.campaign.id + "/" + a);
}
const statusLabel: Record<string, string> = {
    pending: "Pending",
    processing: "Processing",
    accepted: "Diterima API",
    sent: "Sent",
    delivered: "Delivered",
    read: "Read",
    failed: "Failed",
    unknown: "Unknown",
    skipped: "Dikecualikan",
};
</script>
<template>
    <Layout :provider="campaign?.whatsapp_account?.provider">
        <RemovalDialog
            v-if="$page.props.admin"
            ref="dialog"
            resource="logs"
            :items
            @removed="ids = []"
            @open="(open) => (open ? poll.stop() : poll.start())" />
        <section class="panel" v-if="campaign">
            <div class="line">
                <h2>
                    {{ campaign.title }} ·
                    {{ campaign.deleted_at ? "Dihapus" : campaign.status }}
                </h2>
                <div
                    v-if="!campaign.deleted_at && !archived"
                    class="flex gap-2"
                >
                    <button
                        class="alt"
                        v-if="
                            ['processing', 'queued'].includes(campaign.status)
                        "
                        @click="act('pause')"
                    >
                        Jeda
                    </button>
                    <button
                        class="btn"
                        v-if="
                            campaign.status === 'paused' &&
                            !campaign.whatsapp_account?.deleted_at
                        "
                        @click="act('resume')"
                    >
                        Lanjutkan
                    </button>
                    <button
                        class="alt"
                        v-if="
                            [
                                'queued',
                                'scheduled',
                                'processing',
                                'paused',
                            ].includes(campaign.status)
                        "
                        @click="act('cancel')"
                    >
                        Batalkan
                    </button>
                    <button
                        class="alt"
                        v-if="
                            !campaign.whatsapp_account?.deleted_at &&
                            ['failed', 'completed_with_errors'].includes(
                                campaign.status,
                            )
                        "
                        @click="act('retry')"
                    >
                        Ulangi yang aman
                    </button>
                </div>
            </div>
            <p>
                {{ campaign.whatsapp_account?.name }} ·
                {{ campaign.message_template?.name }} ·
                {{ campaign.description }}
            </p>
            <p class="my-3 text-xs">
                Mulai {{ campaign.started_at || "—" }} / Selesai
                {{ campaign.finished_at || "—" }}
            </p>
            {{ total }} log {{ archived ? "diarsipkan" : "aktif" }} ·
            {{ progress }}% diproses
            <div class="mt-2 h-2 rounded bg-slate-100">
                <div
                    class="h-full rounded bg-emerald-600"
                    :style="{ width: progress + '%' }"
                />
            </div>
        </section>
        <div class="panel overflow-auto">
            <div class="line mb-4">
                <div>
                    <select
                        :value="status"
                        @change="
                            router.get(path, {
                                archived: archived ? 1 : undefined,
                                status: ($event.target as HTMLSelectElement)
                                    .value,
                            })
                        "
                    >
                        <option value="">Semua status</option>
                        <option
                            v-if="status && !counts[status]"
                            :value="status"
                        >
                            {{ statusLabel[status] || status }} (0)
                        </option>
                        <option v-for="(n, k) in counts" :value="k">
                            {{ statusLabel[k] || k }} ({{ n }})
                        </option>
                    </select>
                </div>
                <span class="badge" v-for="(n, k) in counts"
                    >{{ k }} · {{ n }}</span
                ><a
                    class="alt"
                    :href="
                        path +
                        '?download=1&archived=' +
                        (archived ? 1 : 0) +
                        '&status=' +
                        encodeURIComponent(status)
                    "
                    >Ekspor CSV</a
                >
            </div>
            <div v-if="$page.props.admin" class="line mb-3">
                <button
                    class="alt"
                    @click="
                        router.get(path, { status, archived: archived ? 0 : 1 })
                    "
                >
                    <Archive :size="16" />{{
                        archived ? "Kembali ke log aktif" : "Lihat Arsip"
                    }}
                </button>
                <template v-if="!archived">
                    <span class="text-xs" aria-live="polite"
                        >{{ ids.length }} terpilih di halaman ini</span
                    >
                    <button
                        class="btn"
                        :disabled="!ids.length"
                        @click="dialog?.show(ids)"
                    >
                        <Archive :size="16" />Arsipkan Terpilih
                    </button>
                </template>
            </div>
            <table>
                <thead>
                    <tr>
                        <th v-if="$page.props.admin && !archived">
                            <label
                                ><input
                                    type="checkbox"
                                    v-model="all"
                                    :indeterminate="ids.length > 0 && !all"
                                    :disabled="!eligible.length"
                                />
                                Pilih semua</label
                            >
                        </th>
                        <th>Broadcast</th>
                        <th>Nama</th>
                        <th>Nomor</th>
                        <th>Status</th>
                        <th>Catatan</th>
                        <th v-if="$page.props.admin && !archived">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="m in items.data" :key="m.id">
                        <td v-if="$page.props.admin && !archived">
                            <input
                                type="checkbox"
                                v-model="ids"
                                :value="m.id"
                                :disabled="!m.can_archive"
                                :aria-label="'Pilih log ' + m.id"
                            />
                        </td>
                        <td>
                            #{{ m.broadcast_id }}
                            <span v-if="m.broadcast?.deleted_at" class="badge"
                                >Dihapus</span
                            >
                        </td>
                        <td>{{ m.name }}</td>
                        <td>{{ m.phone }}</td>
                        <td>
                            {{ statusLabel[m.status] || m.status }}
                            <span
                                v-if="m.external_id"
                                class="block text-xs text-slate-500"
                            >
                                ID {{ m.external_id }}
                            </span>
                        </td>
                        <td>
                            {{ m.error }}
                            <details v-if="m.logs?.length">
                                <summary>Riwayat</summary>
                                <p v-for="l in m.logs" :key="l.id">
                                    {{
                                        new Date(l.created_at).toLocaleString(
                                            "id-ID",
                                        )
                                    }}
                                    · {{ statusLabel[l.status] || l.status }}
                                    {{ l.error }}
                                </p>
                            </details>
                        </td>
                        <td v-if="$page.props.admin && !archived">
                            <button
                                class="alt"
                                :disabled="!m.can_archive"
                                :title="
                                    m.can_archive
                                        ? 'Arsipkan log'
                                        : 'Tunggu hingga pengiriman selesai'
                                "
                                @click="
                                    dialog?.show(
                                        [m.id],
                                        '#' +
                                            m.broadcast_id +
                                            ' · ' +
                                            m.name +
                                            ' · ' +
                                            m.phone,
                                    )
                                "
                            >
                                <Archive :size="16" />Arsipkan
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <Pager :items /></div
    ></Layout>
</template>
