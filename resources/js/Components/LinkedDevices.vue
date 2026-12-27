<script setup lang="ts">
import axios from "axios";
import { ref, computed, onMounted, onUnmounted } from "vue";
import { router, Link } from "@inertiajs/vue3";
import {
    Smartphone,
    QrCode,
    Plus,
    LoaderCircle,
    X,
    ContactRound,
    RefreshCw,
    ShieldCheck,
    Unplug,
    Trash2,
} from "lucide-vue-next";
import RemovalDialog from "@/Components/RemovalDialog.vue";
import Modal from "@/Components/Modal.vue";

const labels = {
    initializing: "Membuka WhatsApp Web",
    waiting_qr: "Menunggu pemindaian",
    authenticated: "Menyiapkan sesi",
    connected: "Terhubung",
    failed: "Koneksi gagal",
    disconnected: "Tidak terhubung",
    checking: "Memeriksa koneksi",
    offline: "Pemeriksaan gagal",
};
type Device = {
    id: number;
    name: string;
    phone: string;
    connection_status: keyof typeof labels;
    connected_at: string | null;
    detail?: string;
};
type Preview = {
    name: string;
    phone: string;
    selection: string;
    existing: boolean;
    blocked: boolean;
    permitted: boolean;
};
const props = defineProps<{ devices: Device[] }>();
const devices = ref<Device[]>(
    props.devices.map((d) => ({ ...d, connection_status: "checking" })),
);
const deletion = ref<InstanceType<typeof RemovalDialog>>();
const deleting = ref(false);
function removed(ids: number[]) {
    devices.value = devices.value.filter((d) => !ids.includes(d.id));
    note.value = "";
}
const current = ref<Device>(),
    mode = ref<
        "add" | "qr" | "contacts" | "preview" | "saved" | "disconnect" | null
    >(null);
const name = ref(""),
    qr = ref(""),
    busy = ref(false),
    error = ref(""),
    note = ref("");
const rows = ref<Preview[]>([]),
    picked = ref<string[]>([]),
    search = ref(""),
    saved = ref<number[]>([]);
const matches = computed(() =>
    rows.value.filter(
        (c) =>
            c.name.toLowerCase().includes(search.value.toLowerCase()) ||
            c.phone.includes(
                search.value.replace(/[ -]/g, "").replace(/^08/, "628"),
            ),
    ),
);
const selectable = computed(() => matches.value.filter((c) => !c.blocked));
const selected = computed(() => {
    const set = new Set(picked.value);
    return rows.value.filter((c) => set.has(c.phone));
});
const path = (d: Device) => "/linked-devices/" + d.id + "/";
function selectVisible() {
    const set = new Set(picked.value);
    const all = selectable.value.every((c) => set.has(c.phone));
    selectable.value.forEach((c) =>
        all ? set.delete(c.phone) : set.add(c.phone),
    );
    picked.value = [...set];
}
let pollTimer: number,
    expiry: number,
    round = 0;
const pending = ref(new Set<number>()).value;
function clearQr() {
    clearTimeout(expiry);
    qr.value = "";
}
function close() {
    if (busy.value) return;
    clearQr();
    mode.value = null;
    current.value = undefined;
    rows.value = [];
    picked.value = [];
    search.value = "";
    error.value = "";
    name.value = "";
}
function open(d: Device, next: typeof mode.value) {
    close();
    current.value = d;
    mode.value = next;
    note.value = "";
}
function requestError(e: unknown) {
    if (!axios.isAxiosError(e)) return "Respons sesi WhatsApp tidak valid.";
    if (!e.response) return "Tidak dapat menghubungi aplikasi Sapa.";
    const { status, data } = e.response;
    if (typeof data?.gateway_error === "string") return data.gateway_error;
    if (status === 422 && typeof data?.message === "string")
        return data.message;
    const messages: Record<number, string> = {
        401: "Silakan masuk kembali.",
        403: "Periksa akses admin dan workspace aktif.",
        404: "Perangkat tidak ditemukan di workspace ini.",
        409: "Sesi berubah. Muat ulang halaman.",
        419: "Sesi login kedaluwarsa. Muat ulang halaman.",
        429: "Terlalu banyak permintaan. Tunggu sebentar.",
    };
    return `Sapa HTTP ${status}. ${messages[status] ?? "Permintaan gagal."}`;
}
async function update(d: Device, action = "status") {
    if (pending.has(d.id)) return;
    pending.add(d.id);
    try {
        const { data } = await (["status", "qr"].includes(action)
            ? axios.get(path(d) + action)
            : axios.post(path(d) + action));
        if (data?.account?.id !== d.id) throw new Error();
        Object.assign(d, data.account);
        d.detail = data.detail ?? "";
        if (current.value?.id === d.id && mode.value === "qr") {
            clearQr();
            if (action === "qr" && data.qr && data.expiresIn > 0) {
                qr.value = data.qr;
                expiry = window.setTimeout(clearQr, data.expiresIn);
            }
        }
        return data;
    } catch (e) {
        d.detail = requestError(e);
        d.connection_status = "offline";
        if (current.value?.id === d.id) clearQr();
    } finally {
        pending.delete(d.id);
    }
}
async function run(fn: () => Promise<void>) {
    if (busy.value) return;
    busy.value = true;
    error.value = "";
    try {
        await fn();
    } catch (e) {
        error.value = requestError(e);
    } finally {
        busy.value = false;
    }
}
function connect(d?: Device) {
    run(async () => {
        const action = d ? "reconnect" : "connect";
        if (!d) {
            const { data } = await axios.post("/linked-devices", {
                name: name.value,
            });
            devices.value.unshift(data.account);
            d = devices.value[0];
        }
        current.value = d;
        mode.value = "qr";
        await update(d, action);
        if (d.connection_status === "waiting_qr") await update(d, "qr");
    });
}
function unlink() {
    const d = current.value!;
    run(async () => {
        const data = await update(d, "disconnect");
        if (!data) {
            error.value =
                d.detail || "Koneksi belum berhasil diputus. Coba lagi.";
            return;
        }
        note.value = data.unlinked
            ? "Perangkat berhasil dilepaskan."
            : "Sesi lokal dihapus. Periksa Perangkat Tertaut di ponsel dan keluarkan Sapa jika masih terdaftar.";
        mode.value = null;
        current.value = undefined;
    });
}
function preview() {
    run(async () => {
        const { data } = await axios.post(
            path(current.value!) + "contacts/preview",
            { approved: true },
        );
        rows.value = data.contacts;
        mode.value = "preview";
    });
}
function save() {
    run(async () => {
        const { data } = await axios.post(
            path(current.value!) + "contacts/save",
            { selections: selected.value.map((c) => c.selection) },
        );
        saved.value = data.ids;
        mode.value = "saved";
        rows.value = [];
        picked.value = [];
    });
}
function poll() {
    if (document.hidden || busy.value || deleting.value) return;
    if (mode.value === "qr" && current.value) {
        const d = current.value;
        if (
            !["failed", "offline", "disconnected", "connected"].includes(
                d.connection_status,
            )
        )
            void update(d, "qr");
    } else if (!mode.value && devices.value.length) {
        const d = devices.value[round++ % devices.value.length];
        if (!["offline", "disconnected"].includes(d.connection_status))
            void update(d);
    }
}
onMounted(() => {
    devices.value.slice(0, 8).forEach((d) => void update(d));
    pollTimer = window.setInterval(poll, 3000);
});
onUnmounted(() => {
    clearInterval(pollTimer);
    clearQr();
});
</script>
<template>
    <section class="space-y-4">
        <RemovalDialog
            resource="linked-devices"
            ref="deletion"
            @open="deleting = $event"
            @removed="removed"
        />
        <div class="panel line">
            <div class="max-w-xl">
                <h2 class="!mb-1">Perangkat tertaut</h2>
                <p>
                    Hubungkan WhatsApp milik Anda untuk memilih kontak dari
                    ponsel. Kirim teks ke kontak berizin melalui sesi QR yang
                    aktif.
                </p>
            </div>
            <button class="btn" @click="mode = 'add'">
                <Plus :size="16" />Tambah Akun WhatsApp
            </button>
        </div>
        <p v-if="note" class="panel">{{ note }}</p>
        <div v-if="!devices.length" class="panel py-12 text-center">
            <div
                class="mx-auto mb-4 grid h-16 w-16 place-items-center rounded-2xl bg-emerald-50 text-emerald-700"
            >
                <QrCode :size="32" />
            </div>
            <h2>Belum ada perangkat tertaut</h2>
            <p>
                Tambahkan nama akun, lalu pindai kode QR melalui menu Perangkat
                Tertaut di WhatsApp.
            </p>
        </div>
        <article class="panel line" v-for="d in devices" :key="d.id">
            <div class="flex items-center gap-3">
                <Smartphone class="text-emerald-700" />
                <div>
                    <strong class="block text-base">{{
                        d.name
                    }}</strong><span>{{
                        d.phone || "Nomor belum tersedia"
                    }}</span>
                    <p v-if="d.detail" class="error">{{ d.detail }}</p>
                    <p
                        class="mt-1 text-xs text-slate-500"
                        v-if="d.connected_at"
                    >
                        Terakhir terhubung
                        {{ new Date(d.connected_at).toLocaleString("id-ID") }}
                    </p>
                </div>
            </div>
            <span
                :class="
                    d.connection_status === 'connected'
                        ? 'badge'
                        : 'rounded-full bg-slate-100 px-3 py-1 text-xs'
                "
                >{{ labels[d.connection_status] }}</span
            >
            <div class="flex flex-wrap gap-2">
                <button
                    v-if="d.connection_status === 'connected'"
                    class="btn"
                    @click="open(d, 'contacts')"
                >
                    <ContactRound :size="16" />Pilih kontak
                </button>
                <button
                    v-else
                    class="btn"
                    :disabled="pending.has(d.id)"
                    @click="
                        open(d, 'qr');
                        connect(d);
                    "
                >
                    <QrCode :size="16" />{{
                        d.connection_status === "waiting_qr"
                            ? "Lihat QR"
                            : "Hubungkan Ulang"
                    }}
                </button>
                <button
                    v-if="d.connection_status !== 'disconnected' || d.phone"
                    class="alt text-rose-700"
                    @click="open(d, 'disconnect')"
                >
                    <Unplug :size="16" />Putuskan Koneksi
                </button>
                <button
                    class="danger"
                    :disabled="busy || pending.has(d.id)"
                    @click="deletion?.show([d.id], d.name + ' · ' + d.phone)"
                >
                    <Trash2 :size="16" />Hapus Akun
                </button>
            </div>
        </article>
        <div class="flex gap-2 text-xs text-slate-500">
            <ShieldCheck class="shrink-0" :size="16" />Integrasi WhatsApp Web
            ini tidak resmi. WhatsApp dapat mengubah akses atau membatasi akun.
            Hanya pindai QR pada Sapa yang Anda percayai.
        </div>
        <Modal :show="mode !== null" :closeable="!busy" @close="close">
            <div class="space-y-5 p-6">
                <div class="line">
                    <h2 class="!mb-0">
                        {{ current?.name || "Tambah Akun WhatsApp" }}
                    </h2>
                    <button :disabled="busy" @click="close" aria-label="Tutup">
                        <X :size="18" />
                    </button>
                </div>
                <form
                    v-if="mode === 'add'"
                    class="space-y-4"
                    @submit.prevent="connect()"
                >
                    <label
                        >Nama akun<input
                            required
                            maxlength="100"
                            v-model.trim="name"
                            placeholder="Contoh, Toko Jakarta"
                    /></label>
                    <button class="btn" :disabled="busy || !name">
                        <QrCode :size="16" />Hubungkan WhatsApp
                    </button>
                </form>
                <div
                    v-else-if="mode === 'qr' && current"
                    class="space-y-4 text-center"
                >
                    <p
                        v-if="current.connection_status === 'connected'"
                        class="badge"
                    >
                        WhatsApp siap · {{ current.phone }}
                    </p>
                    <template v-else>
                        <p>
                            Buka WhatsApp di ponsel Anda → Perangkat Tertaut →
                            Tautkan Perangkat. Pindai QR di bawah ini.
                        </p>
                        <img
                            v-if="qr"
                            :src="qr"
                            alt="QR penautan WhatsApp"
                            class="mx-auto w-full max-w-[320px]"
                            draggable="false"
                        />
                        <div
                            v-else
                            class="flex min-h-40 items-center justify-center gap-3"
                        >
                            <LoaderCircle
                                class="animate-spin"
                                v-if="
                                    ![
                                        'failed',
                                        'offline',
                                        'disconnected',
                                    ].includes(current.connection_status)
                                "
                            />{{ labels[current.connection_status] }}
                        </div>
                        <p v-if="current.detail" class="error" role="alert">
                            {{ current.detail }}
                        </p>
                        <p v-else class="text-xs text-slate-500">
                            QR diperbarui otomatis. Jangan kirim kode ini kepada
                            orang lain.
                        </p>
                        <button
                            v-if="
                                ['failed', 'offline', 'disconnected'].includes(
                                    current.connection_status,
                                )
                            "
                            class="alt"
                            @click="connect(current)"
                            :disabled="busy"
                        >
                            <RefreshCw :size="16" />Hubungkan Ulang
                        </button>
                        <button
                            v-else
                            class="alt"
                            @click="update(current, 'qr')"
                        >
                            Perbarui tampilan QR
                        </button>
                    </template>
                    <button
                        v-if="current.connection_status === 'connected'"
                        class="btn"
                        @click="mode = 'contacts'"
                    >
                        Pilih kontak
                    </button>
                </div>
                <template v-else-if="mode === 'disconnect'"
                    ><p>
                        Keluar dari WhatsApp Web dan hapus sesi lokal? Kontak
                        tersimpan dan laporan akan tetap ada.
                    </p>
                    <button
                        class="btn !bg-rose-700"
                        @click="unlink"
                        :disabled="busy"
                    >
                        Putuskan Koneksi
                    </button></template
                >
                <template v-else-if="mode === 'contacts'"
                    ><p>
                        Izinkan Sapa membaca nama dan nomor kontak pribadi yang
                        tersedia pada sesi ini untuk pratinjau? Hanya kontak
                        pilihan yang akan disimpan ke direktori bersama. Izin
                        membaca kontak tidak memberikan izin broadcast.
                    </p>
                    <button class="btn" :disabled="busy" @click="preview">
                        Izinkan dan lihat kontak
                    </button></template
                >
                <template v-else-if="mode === 'preview'">
                    <input
                        placeholder="Cari nama atau nomor"
                        v-model="search"
                    />
                    <div class="line">
                        <button class="alt" @click="selectVisible">
                            Pilih / lepas semua hasil</button
                        >{{ picked.length }} dipilih
                    </div>
                    <div class="max-h-72 overflow-auto">
                        <p v-if="!matches.length">
                            Tidak ada kontak yang tersedia atau cocok.
                        </p>
                        <label
                            v-for="c in matches"
                            :key="c.phone"
                            class="flex items-center gap-3 border-b py-3"
                            ><input
                                type="checkbox"
                                :disabled="c.blocked"
                                v-model="picked"
                                :value="c.phone"
                            />
                            <span class="flex-1"
                                >{{ c.name
                                }}<span class="block font-normal">{{
                                    c.phone
                                }}</span></span
                            >
                            <span
                                >{{
                                    c.blocked
                                        ? "Dikecualikan"
                                        : c.permitted
                                          ? "Izin aktif"
                                          : "Tanpa opt-in"
                                }}{{ c.existing ? " · Tersimpan" : "" }}</span
                            ></label
                        >
                    </div>
                    <details v-if="picked.length">
                        <summary>Tinjau pilihan ({{ picked.length }})</summary>
                        <div class="max-h-36 overflow-auto">
                            <p v-for="c in selected" :key="c.phone">
                                {{ c.name }} · {{ c.phone }}
                            </p>
                        </div>
                    </details>
                    <button
                        class="btn"
                        :disabled="
                            busy || !picked.length || picked.length > 1000
                        "
                        @click="save"
                    >
                        Simpan kontak terpilih
                    </button>
                    <p v-if="picked.length > 1000">
                        Maksimal 1.000 per penyimpanan.
                    </p>
                </template>
                <template v-else-if="mode === 'saved'"
                    ><p>
                        {{ saved.length }} kontak tersedia di direktori. Kontak
                        baru belum memiliki opt-in.
                    </p>
                    <div class="line">
                        <Link
                            :href="'/contacts?sender=' + current?.id"
                            class="alt"
                            >Buka Kontak</Link
                        ><button
                            class="btn"
                            v-if="saved.length"
                            @click="
                                router.post('/contacts/compose', {
                                    ids: saved,
                                    sender: current?.id,
                                })
                            "
                        >
                            Buat Broadcast
                        </button>
                    </div></template
                >
                <p v-if="error" class="error">{{ error }}</p>
                <p v-if="busy" class="flex items-center gap-2">
                    <LoaderCircle :size="16" class="animate-spin" />Memproses…
                </p>
            </div></Modal
        >
    </section>
</template>
