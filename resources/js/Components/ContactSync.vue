<script setup lang="ts">
import { computed, ref } from "vue";
import { router, Link } from "@inertiajs/vue3";
export interface Sender {
    provider: string;
    id: number;
    name: string;
    phone: string;
    connected: boolean;
    coexistence: boolean;
    sync_status: string;
    sync_requested_at?: string;
    onboarded_at?: string;
    last_synced_at?: string;
    sync_error?: string;
    disconnected_at?: string;
}
const props = defineProps<{ senders: Sender[] }>();
const sender = defineModel<number>();
const current = computed(() =>
    props.senders.find((s) => s.id === sender.value),
);
const statuses: Record<string, string> = {
    idle: "Belum disinkronkan",
    queued: "Dalam antrean",
    requesting: "Meminta kontak",
    waiting: "Menunggu webhook Meta",
    received: "Data diterima · pembaruan otomatis",
    simulated: "Simulasi selesai",
    failed: "Gagal",
    disconnected: "Diputus",
};
const busy = ref(false);
const expired = computed(
    () =>
        current.value?.onboarded_at &&
        Date.now() - Date.parse(current.value.onboarded_at) >= 86400000,
);
function sync() {
    if (!current.value) return;
    busy.value = true;
    router.post(
        "/accounts/" + current.value.id + "/contacts",
        {},
        { preserveScroll: true, onFinish: () => (busy.value = false) },
    );
}
</script>
<template>
    <section v-if="!senders.length" class="panel line">
        <div>
            <strong>Kontak WhatsApp</strong>
            <p class="mt-1 text-xs text-slate-500">
                Pilih kontak dari perangkat tertaut dan catat izin penerima.
            </p>
        </div>
        <Link v-if="$page.props.admin" href="/accounts" class="btn"
            >Perangkat tertaut</Link
        >
    </section>
    <section v-else class="panel space-y-3">
        <div class="line">
            <div class="flex flex-wrap items-center gap-3">
                <span class="badge" v-if="$page.props.provider === 'mock'"
                    >Simulasi · tanpa koneksi Meta</span
                >
                <div v-if="senders.length">
                    <select aria-label="Nomor pengirim" v-model="sender">
                        <option v-for="s in senders" :value="s.id">
                            {{ s.name }} · {{ s.phone }} ·
                            {{
                                s.provider === "linked"
                                    ? "Linked Devices"
                                    : "Meta Cloud API"
                            }}
                        </option>
                    </select>
                </div>
                <span v-if="current">{{ statuses[current.sync_status] }}</span>
            </div>
            <div v-if="$page.props.admin" class="flex flex-wrap gap-2">
                <Link href="/accounts" class="alt">{{
                    current ? "Kelola koneksi" : "Hubungkan WhatsApp"
                }}</Link>
                <button
                    v-if="current && current.provider !== 'linked'"
                    class="btn"
                    :disabled="
                        busy ||
                        !current.connected ||
                        ['queued', 'requesting'].includes(
                            current.sync_status,
                        ) ||
                        ($page.props.provider !== 'mock' &&
                            (!current.coexistence ||
                                !!current.sync_requested_at ||
                                !!expired))
                    "
                    @click="sync"
                >
                    Sinkronisasi Kontak
                </button>
            </div>
        </div>
        <p class="text-xs text-slate-600">
            <span v-if="!current?.connected"
                >Hubungi admin untuk mengaktifkan akun pengirim.
            </span>
            <span v-else-if="$page.props.provider === 'mock'"
                >Simulasi menambahkan tiga kontak contoh.
            </span>
            <span v-else-if="current.provider === 'linked'"
                >Sinkronkan kontak di Kelola koneksi.</span
            >
            <span v-else-if="!current.coexistence"
                >Hubungkan akun melalui Coexistence untuk sinkronisasi.
            </span>
            <span v-else-if="current.sync_requested_at"
                >Permintaan awal sudah dicatat. Perubahan berikutnya masuk
                melalui webhook.
            </span>
            <span v-else-if="expired"
                >Batas 24 jam sudah lewat. Periksa onboarding di Meta.
            </span>
            <span v-if="current?.last_synced_at"
                >Terakhir
                {{
                    new Date(current.last_synced_at).toLocaleString("id-ID", {
                        timeZone: "Asia/Jakarta",
                    })
                }}
                WIB.
            </span>
            Kontak baru memerlukan bukti persetujuan sebelum dapat menerima
            pesan.
        </p>
        <p class="error" v-if="current?.sync_error">{{ current.sync_error }}</p>
    </section>
</template>
