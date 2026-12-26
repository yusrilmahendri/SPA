<script setup lang="ts">
import RecipientConsent from "@/Components/RecipientConsent.vue";
import Layout from "@/Layouts/AuthenticatedLayout.vue";
import { router } from "@inertiajs/vue3";
import { ref, computed, onMounted, onUnmounted, watch } from "vue";
import { Paperclip, RefreshCw, Smartphone, Send } from "lucide-vue-next";
import axios from "axios";
import {
    targets,
    applyPermissions,
    type Permissions,
    toggleMatches,
    personalize,
    normalizeSearch,
    canSend,
    type Contact,
    type Sender,
    type Target,
} from "@/Utils/broadcast";

type Attachment = { url: string; mime: string; name: string };
type Template = {
    id: number;
    name: string;
    language: string;
    whatsapp_account_id: number;
    components: {
        type: string;
        format?: string;
        text?: string;
        buttons?: { text?: string; url?: string }[];
    }[];
};
type Draft = Target & {
    mapping: Record<string, string>;
    schedule: string | null;
    message: string | null;
};
type Preview = {
    samples: { name: string; lines: string[] }[];
    count: number;
    excluded: string[];
    seconds: number | null;
    confirmation: string | null;
    digest: string | null;
};
const p = defineProps<{
    enabled: boolean;
    testConfigured: boolean;
    accounts: Sender[];
    contacts: Contact[];
    groups: { id: number; name: string }[];
    templates: Template[];
    internal: { id: number; title: string; message: string }[];
    attachment?: Attachment | null;
    draft?: {
        id: number;
        title: string;
        description: string;
        whatsapp_account_id?: number;
        message_template_id?: number;
        config: Partial<Draft>;
    } | null;
}>();
const b = p.draft,
    copy = new URLSearchParams(location.search).has("copy");
const draftId = ref(copy ? undefined : b?.id);
const f = ref({
    title: (copy ? "Salinan " : "") + (b?.title || ""),
    description: b?.description || "",
    whatsapp_account_id:
        p.accounts.find((a) => a.id === b?.whatsapp_account_id)?.id ??
        (!b ? p.accounts.find((a) => a.connected)?.id : null) ??
        (null as number | null),
    message_template_id:
        p.templates.find(
            (t) =>
                t.id === b?.message_template_id &&
                t.whatsapp_account_id === b?.whatsapp_account_id,
        )?.id ?? (null as number | null),
    mode: "contacts" as Target["mode"],
    numbers: "",
    message: "",
    schedule: "",
    ...b?.config,
    groups: (b?.config.groups ?? []).map(Number),
    contacts: (b?.config.contacts ?? []).map(Number),
    mapping: { ...b?.config.mapping } as Record<string, string>,
});
const statuses = ref<Record<number, string>>({}),
    phones = ref<Record<number, string>>({});
const labels: Record<string, string> = {
    connected: "Terhubung",
    disconnected: "Tidak terhubung",
    failed: "Gagal",
    authenticated: "Menyiapkan sesi",
    initializing: "Menghubungkan",
    waiting_qr: "Menunggu QR",
    unknown: "Status tidak tersedia",
};
const account = computed(() =>
    p.accounts.find((a) => a.id === f.value.whatsapp_account_id),
);
const templates = computed(() =>
    p.templates.filter((t) => t.whatsapp_account_id === account.value?.id),
);
const tpl = computed(() =>
    templates.value.find((t) => t.id === f.value.message_template_id),
);
const ready = computed(
    () =>
        p.enabled &&
        (account.value?.provider !== "linked" ||
            (!!phones.value[account.value.id] && !attachment.value)) &&
        canSend(
            account.value,
            statuses.value[account.value?.id || 0],
            tpl.value?.id,
            f.value.message,
        ),
);
const checking = ref(false);
async function checkSenders() {
    if (checking.value || document.hidden) return;
    checking.value = true;
    await Promise.all(
        p.accounts
            .filter((a) => a.id === account.value?.id)
            .map(async (a) => {
                try {
                    const { data } = await axios.get(
                        "/compose/senders/" + a.id,
                    );
                    statuses.value[a.id] = data.status;
                    phones.value[a.id] = data.phone;
                } catch {
                    statuses.value[a.id] = "unknown";
                }
            }),
    );
    checking.value = false;
}
watch(account, () => {
    checking.value = false;
    checkSenders();
});
let interval: number;
onMounted(() => {
    checkSenders();
    interval = window.setInterval(checkSenders, 60000);
});
const sample = ref(0),
    filter = ref(""),
    result = ref<Preview>(),
    test = ref(""),
    note = ref(""),
    error = ref(""),
    busy = ref(false);
const directory = ref(p.contacts);
const consent = ref<InstanceType<typeof RecipientConsent>>();
const consentNotice = ref("");
const testReady = computed(
    () =>
        ready.value &&
        !!f.value.title?.trim() &&
        directory.value.some(
            (c) =>
                normalizeSearch(c.phone) === normalizeSearch(test.value) &&
                c.test_allowed &&
                (account.value?.provider === "linked" ||
                    (p.testConfigured && !c.reason)),
        ),
);
const scheduled = ref(!!f.value.schedule);
const saved = ref(copy ? null : p.attachment),
    media = ref<File>(),
    remove = ref(false),
    blob = ref(""),
    picker = ref<HTMLInputElement>();
const attachment = computed(() =>
    media.value
        ? { name: media.value.name, mime: media.value.type, url: blob.value }
        : remove.value
          ? null
          : saved.value,
);
function chooseFile(file?: File) {
    if (blob.value) URL.revokeObjectURL(blob.value);
    blob.value = file ? URL.createObjectURL(file) : "";
    media.value = file;
    remove.value = !file;
    if (!file && picker.value) picker.value.value = "";
}
const selected = computed(() => targets(directory.value, f.value));
const valid = computed(() => selected.value.filter((c) => !c.reason));
const recordable = computed(() => selected.value.filter((c) => c.can_record));
function permissionLabel(c: Contact) {
    return c.test_once
        ? "Izin satu uji · tanpa izin broadcast"
        : c.reason || "Izin broadcast aktif";
}
async function permissionsSaved(updates: Permissions[]) {
    directory.value = applyPermissions(directory.value, updates);
    revision++;
    result.value = undefined;
    sample.value = 0;
    error.value = "";
    const once = updates[0]?.test_once;
    consentNotice.value = once
        ? "Izin satu kali tersimpan untuk " +
          updates.length +
          " kontak. Gunakan Kirim Uji per nomor."
        : "Izin broadcast tersimpan untuk " + updates.length + " kontak.";
    if (once && updates.length === 1 && !test.value)
        test.value = updates[0].phone;
    if (selected.value.length) await submit("preview");
}
const matches = computed(() => {
    const q = filter.value.trim().toLowerCase();
    const choices = f.value.mode === "groups" ? p.groups : directory.value;
    return choices.filter(
        (c) =>
            c.name.toLowerCase().includes(q) ||
            ("phone" in c &&
                typeof c.phone === "string" &&
                normalizeSearch(c.phone).includes(normalizeSearch(q))),
    );
});
const selection = computed(() =>
    f.value.mode === "groups" ? "groups" : "contacts",
);
const checked = computed(() => new Set(f.value[selection.value]));
const allMatched = computed(
    () =>
        matches.value.length > 0 &&
        matches.value.every((c) => checked.value.has(c.id)),
);
function toggle() {
    f.value[selection.value] = toggleMatches(
        f.value[selection.value],
        matches.value.map((c) => c.id),
    );
}
const contactIndex = computed(
    () => new Map(directory.value.map((c) => [c.id, c])),
);
function description(id: number) {
    const c = contactIndex.value.get(id);
    return c ? c.phone + " · " + permissionLabel(c) : "";
}
const examples = computed(() =>
    result.value?.samples.length
        ? result.value.samples
        : valid.value.slice(0, 10).map((c) => ({ name: c.name, lines: [] })),
);
const example = computed(() => valid.value[sample.value] ?? selected.value[0]);
const components = computed(
    () =>
        tpl.value?.components.flatMap((c) =>
            (c.buttons || [c]).map((item, i) => ({
                key: c.type.toLowerCase() + "." + i + ".",
                text: (
                    (item.text || "") +
                    " " +
                    ("url" in item ? item.url || "" : "")
                ).trim(),
            })),
        ) || [],
);
const fields = computed(() => [
    ...new Set(
        components.value.flatMap((c) =>
            Array.from(c.text.matchAll(/\{\{(\w+)\}\}/g), (m) => c.key + m[1]),
        ),
    ),
]);
function chooseTemplate() {
    f.value.mapping = Object.fromEntries(
        fields.value
            .filter((k) => k === "body.0.1" || /\.(nama|name)$/.test(k))
            .map((k) => [k, "name"]),
    );
}
async function openManualChat() {
    const contact = valid.value[sample.value] ?? valid.value[0];
    if (!account.value || account.value.provider !== "linked" || !contact) {
        error.value =
            "Pilih perangkat tertaut dan satu penerima dengan izin aktif.";
        return;
    }
    if (
        !confirm(
            "Buka chat WhatsApp resmi untuk mengirim pesan ini secara manual?",
        )
    )
        return;
    try {
        const { data } = await axios.post("/compose/manual", {
            sender: account.value.id,
            contact: contact.id,
            message: preview.value.join("\n"),
        });
        window.open(data.url, "_blank", "noopener,noreferrer");
    } catch (e: any) {
        error.value =
            e?.response?.data?.errors?.campaign?.[0] ||
            e?.response?.data?.message ||
            "Chat manual tidak dapat dibuka.";
    }
}
const preview = computed(() => {
    const lines = result.value?.samples[sample.value]?.lines;
    if (lines?.some(Boolean)) return lines;
    if (!tpl.value)
        return [
            personalize(
                f.value.message || "Tulis pesan untuk melihat pratinjau.",
                example.value?.name,
            ),
        ];
    return components.value
        .map((c) =>
            c.text.replace(/\{\{(\w+)\}\}/g, (tag, k) => {
                const field = f.value.mapping[c.key + k];
                if (field?.startsWith("=")) return field.slice(1);
                if (field === "name" || field === "phone")
                    return example.value?.[field] || tag;
                return field ? "[" + field + "]" : tag;
            }),
        )
        .filter(Boolean);
});
function useInternal(e: Event) {
    const select = e.target as HTMLSelectElement;
    if (!select.value) return;
    const text =
        select.value === "greeting"
            ? "Halo {{nama}}, terima kasih telah bergabung."
            : p.internal.find((t) => t.id === Number(select.value))?.message;
    if (
        text &&
        (!f.value.message ||
            confirm("Ganti teks draft dengan isi template ini?"))
    )
        f.value.message = text;
    select.value = "";
}
const clock = ref(Date.now());
const previewExpiry = ref(0);
const tick = window.setInterval(() => {
    clock.value = Date.now();
}, 10000);
const sendReason = computed(() => {
    if (busy.value) return "Permintaan sedang diproses.";
    if (!p.enabled) return "Pengiriman dinonaktifkan di pengaturan.";
    const sender = account.value;
    if (!sender) return "Pilih akun pengirim.";
    if (!sender.campaigns) return "Akun ini tidak mendukung broadcast.";
    const state = statuses.value[sender.id];
    if (state !== "connected")
        return "Koneksi pengirim · " + (labels[state] || "Sedang diperiksa");
    if (!selected.value.length && !result.value?.count)
        return "Pilih penerima yang terdaftar di Kontak.";
    if ((result.value?.count ?? valid.value.length) === 0)
        return "Belum ada penerima dengan izin broadcast aktif. Periksa alasan di daftar penerima. Izin satu uji hanya berlaku untuk Kirim Uji.";
    if (!f.value.title?.trim()) return "Isi judul broadcast.";
    if (sender.provider === "linked") {
        if (!phones.value[sender.id])
            return "Nomor sesi QR belum terverifikasi.";
        if (attachment.value)
            return "Hapus lampiran. Linked Devices hanya mendukung teks.";
        if (!f.value.message?.trim()) return "Isi teks pesan.";
        if ([...f.value.message].length > 4096)
            return "Teks melebihi 4.096 karakter.";
    } else if (!tpl.value) return "Pilih template Meta yang disetujui.";
    if (!ready.value) return "Periksa isi pesan dan akun pengirim.";
    if (scheduled.value && !f.value.schedule)
        return "Tentukan jadwal dalam WIB.";
    if (
        scheduled.value &&
        Date.parse(f.value.schedule + "+07:00") <= clock.value
    )
        return "Pilih jadwal yang belum lewat.";
    if (!result.value?.confirmation || !result.value.digest)
        return "Klik Pratinjau untuk memvalidasi penerima dan pesan terbaru.";
    if (sender.provider === "linked" && clock.value >= previewExpiry.value)
        return "Konfirmasi kedaluwarsa. Klik Pratinjau lagi.";
    return "";
});
let timer: number,
    revision = 0;
watch(
    [f, media, remove, scheduled],
    () => {
        revision++;
        clearTimeout(timer);
        result.value = undefined;
        sample.value = 0;
        note.value = "";
        error.value = "";
        if (f.value.title || f.value.message || media.value || draftId.value)
            timer = window.setTimeout(() => submit("draft"), 5000);
    },
    { deep: true, flush: "sync" },
);
onUnmounted(() => {
    clearTimeout(timer);
    clearInterval(interval);
    clearInterval(tick);
    if (blob.value) URL.revokeObjectURL(blob.value);
});
async function submit(
    action: "draft" | "preview" | "test" | "send" | "schedule",
) {
    if (busy.value) return;
    const sending = ["test", "send", "schedule"].includes(action);
    let testPreview: (Preview & { phone?: string }) | undefined;
    if (action === "test") {
        if (!testReady.value) return;
        busy.value = true;
        error.value = "";
        try {
            const previewPayload = {
                ...f.value,
                id: draftId.value,
                action: "test_preview",
                remove_media: remove.value ? 1 : 0,
                test: test.value,
            };
            const { data } = media.value
                ? await axios.postForm("/broadcasts", {
                      ...previewPayload,
                      media: media.value,
                  })
                : await axios.post("/broadcasts", previewPayload);
            testPreview = data;
            if (!testPreview?.confirmation || !testPreview?.digest) {
                error.value = "Pratinjau uji tidak tersedia.";
                return;
            }
        } catch (e: any) {
            error.value =
                e?.response?.data?.message ||
                e?.response?.data?.errors?.campaign?.[0] ||
                "Pratinjau uji gagal.";
            return;
        } finally {
            busy.value = false;
        }
    }
    if (sending) {
        if (!ready.value) return;
        if (action !== "test" && sendReason.value) return;
        if (action === "schedule" && !f.value.schedule) {
            error.value = "Tentukan waktu pengiriman WIB.";
            return;
        }
        if (
            !confirm(
                [
                    account.value?.name,
                    phones.value[account.value!.id] || account.value?.phone,
                    tpl.value?.name ||
                        testPreview?.samples[0]?.lines.join(" ") ||
                        f.value.message,
                    action === "test"
                        ? "Uji ke " + testPreview?.phone
                        : result.value?.count + " penerima valid",
                    action === "schedule"
                        ? f.value.schedule + " WIB"
                        : "Kirim sekarang",
                ].join(" · ") + "?",
            )
        )
            return;
    }
    if (action !== "preview") clearTimeout(timer);
    const ver = revision;
    busy.value = true;
    error.value = "";
    try {
        const payload = {
            ...f.value,
            id: draftId.value,
            action,
            schedule: scheduled.value ? f.value.schedule : null,
            remove_media: remove.value ? 1 : 0,
            test: action === "test" ? test.value : undefined,
            confirmation:
                action === "test"
                    ? testPreview?.confirmation
                    : result.value?.confirmation,
            digest:
                action === "test" ? testPreview?.digest : result.value?.digest,
        };
        const { data } = media.value
            ? await axios.postForm("/broadcasts", {
                  ...payload,
                  media: media.value,
              })
            : await axios.post("/broadcasts", payload);
        if (action === "preview") {
            if (ver === revision) {
                result.value = data;
                previewExpiry.value = Date.now() + 300000;
            }
        } else if (action === "draft") {
            if (!draftId.value) {
                draftId.value = data.id;
                history.replaceState(
                    { ...history.state, url: "/compose/" + data.id },
                    "",
                    "/compose/" + data.id,
                );
            }
            if (ver === revision) {
                saved.value = data.attachment;
                if (media.value || remove.value) {
                    const prior = result.value;
                    chooseFile();
                    remove.value = false;
                    result.value = prior;
                    clearTimeout(timer);
                }
                note.value = "Draft tersimpan";
            }
        } else router.visit("/logs/" + data.id);
    } catch (e: any) {
        if (action === "preview" || action === "send" || action === "schedule")
            result.value = undefined;
        error.value =
            e.response?.data.message || "Permintaan gagal. Coba lagi.";
    } finally {
        busy.value = false;
    }
}
async function numbers(e: Event) {
    f.value.numbers =
        (await (e.target as HTMLInputElement).files?.[0]?.text()) || "";
}
</script>
<template>
    <Layout :provider="account?.provider">
        <RecipientConsent
            ref="consent"
            :recipients="selected"
            :busy="busy"
            @saved="permissionsSaved"
        />
        <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
            <fieldset class="min-w-0 space-y-4" :disabled="busy">
                <section class="panel space-y-3">
                    <h2>01 · Informasi broadcast</h2>
                    <label
                        >Judul · wajib saat mengirim<input
                            v-model="f.title"
                            maxlength="160"
                            placeholder="Misalnya, Kabar Desember"
                    /></label>
                    <label
                        >Catatan internal<textarea
                            v-model="f.description"
                            rows="2"
                        />
                    </label>
                    <div class="line">
                        <label for="sender"
                            >Akun pengirim · opsional untuk draft</label
                        ><button
                            class="flex items-center gap-1 text-xs text-emerald-700"
                            :disabled="checking"
                            @click="checkSenders"
                        >
                            <RefreshCw
                                :size="14"
                                :class="{ 'animate-spin': checking }"
                            />Periksa koneksi
                        </button>
                    </div>
                    <select
                        id="sender"
                        v-model="f.whatsapp_account_id"
                        @change="
                            f.message_template_id = null;
                            f.mapping = {};
                        "
                    >
                        <option :value="null">Tanpa akun · simpan draft</option>
                        <optgroup
                            v-for="(label, key) in {
                                linked: 'Linked Devices',
                                meta: 'Meta Cloud API',
                            }"
                            :label="label"
                        >
                            <option
                                v-for="a in accounts.filter(
                                    (a) => a.provider === key,
                                )"
                                :key="a.id"
                                :value="a.id"
                            >
                                {{ a.name }} ·
                                {{
                                    phones[a.id] ||
                                    a.phone ||
                                    "Nomor belum tersedia"
                                }}
                                ·
                                {{
                                    labels[statuses[a.id]] ||
                                    (a.id === account?.id
                                        ? "Memeriksa…"
                                        : "Pilih untuk periksa")
                                }}
                            </option>
                        </optgroup>
                    </select>
                    <div
                        class="space-y-2 rounded-xl bg-slate-50 p-3 text-xs leading-relaxed"
                    >
                        <p
                            v-if="$page.props.internalGateway && (!account || account.provider === 'linked')"
                            class="flex gap-2"
                        >
                            <Smartphone :size="16" class="shrink-0" /><span
                                ><b>Linked Devices</b> mengirim teks melalui
                                sesi QR aktif. Hanya untuk kontak berizin.</span
                            >
                        </p>
                        <p
                            v-if="!account || account.provider === 'meta'"
                            class="flex gap-2"
                        >
                            <Send :size="16" class="shrink-0" /><span
                                ><b>Meta Cloud API</b> mendukung pengiriman
                                langsung dan terjadwal dengan template yang
                                disetujui.</span
                            >
                        </p>
                        <p v-if="account" class="font-semibold">
                            {{ account.name }} ·
                            {{
                                phones[account.id] ||
                                account.phone ||
                                "Nomor belum tersedia"
                            }}
                            · {{ labels[statuses[account.id]] || "Memeriksa…" }}
                        </p>
                        <button
                            v-if="account?.provider === 'linked'"
                            type="button"
                            class="alt"
                            :disabled="
                                busy ||
                                statuses[account.id] !== 'connected' ||
                                !valid.length
                            "
                            @click="openManualChat"
                        >
                            Buka chat WhatsApp untuk kirim manual
                        </button>
                        <a
                            v-if="
                                $page.props.admin &&
                                !accounts.some((a) => a.campaigns)
                            "
                            class="inline-block font-semibold text-emerald-700"
                            href="/accounts#meta"
                            >Hubungkan Meta Cloud API →</a
                        >
                    </div>
                </section>
                <section class="panel space-y-3">
                    <div class="line">
                        <h2 class="!mb-0">02 · Penerima</h2>
                        <span class="badge"
                            >{{ selected.length }} dipilih ·
                            {{ valid.length }} berizin broadcast</span
                        >
                    </div>
                    <label
                        >Target<select v-model="f.mode" @change="filter = ''">
                            <option value="contacts">Kontak individual</option>
                            <option value="groups">Grup kontak</option>
                            <option value="all">Semua kontak</option>
                            <option value="numbers">Daftar nomor</option>
                        </select></label
                    >
                    <div v-if="f.mode === 'numbers'">
                        <input
                            type="file"
                            accept=".csv,.txt"
                            @change="numbers"
                        /><textarea
                            v-model="f.numbers"
                            placeholder="Satu nomor terdaftar per baris"
                        />
                    </div>
                    <template
                        v-if="f.mode === 'contacts' || f.mode === 'groups'"
                    >
                        <input
                            v-model="filter"
                            :placeholder="
                                f.mode === 'groups'
                                    ? 'Cari grup'
                                    : 'Cari nama atau nomor'
                            "
                        />
                        <div class="line text-xs">
                            <button
                                class="font-semibold text-emerald-700"
                                :disabled="!matches.length"
                                @click="toggle"
                            >
                                {{
                                    allMatched
                                        ? "Lepas semua hasil"
                                        : "Pilih semua hasil"
                                }}
                                ({{ matches.length }})
                            </button>
                            <button @click="f[selection] = []">
                                Bersihkan pilihan
                            </button>
                        </div>
                        <div class="max-h-52 divide-y overflow-auto">
                            <div
                                v-for="item in matches"
                                :key="item.id"
                                class="flex flex-wrap items-center gap-2 py-2"
                            >
                                <label
                                    class="flex flex-1 cursor-pointer items-center gap-3 py-1"
                                >
                                    <input
                                        type="checkbox"
                                        :value="item.id"
                                        v-model="f[selection]"
                                    />
                                    <span
                                        >{{ item.name
                                        }}<span
                                            v-if="f.mode === 'contacts'"
                                            class="block font-normal"
                                            >{{ description(item.id) }}</span
                                        ></span
                                    >
                                </label>
                                <button
                                    type="button"
                                    class="text-xs font-semibold text-emerald-700"
                                    v-if="
                                        f.mode === 'contacts' &&
                                        contactIndex.get(item.id)?.can_record
                                    "
                                    @click="
                                        consent?.show(contactIndex.get(item.id))
                                    "
                                >
                                    Catat Izin
                                </button>
                            </div>
                            <p v-if="!matches.length" class="py-3 text-xs">
                                Tidak ada hasil.
                            </p>
                        </div></template
                    >
                    <p
                        role="status"
                        class="text-xs text-emerald-800"
                        v-if="consentNotice"
                    >
                        {{ consentNotice }}
                    </p>
                    <div
                        v-if="selected.length"
                        class="space-y-2 rounded-xl bg-slate-50 p-3"
                    >
                        <div class="line">
                            <strong aria-live="polite"
                                >{{ valid.length }} dari
                                {{ selected.length }} valid untuk
                                broadcast</strong
                            >
                            <button
                                type="button"
                                class="alt"
                                v-if="recordable.length"
                                @click="consent?.show()"
                            >
                                Catat Izin Terpilih
                            </button>
                        </div>
                        <div class="max-h-44 divide-y overflow-auto text-xs">
                            <div
                                v-for="c in selected"
                                :key="c.id"
                                class="line py-2"
                            >
                                <span
                                    >{{ c.name }} · {{ c.phone
                                    }}<span
                                        class="block"
                                        :class="
                                            c.reason
                                                ? 'text-amber-800'
                                                : 'text-emerald-700'
                                        "
                                        >{{ permissionLabel(c) }}</span
                                    ></span
                                >
                                <button
                                    type="button"
                                    class="font-semibold text-emerald-700"
                                    v-if="c.can_record && f.mode !== 'contacts'"
                                    @click="consent?.show(c)"
                                >
                                    Catat Izin
                                </button>
                            </div>
                        </div>
                    </div>
                </section>
                <section class="panel space-y-3">
                    <h2>03 · Isi pesan</h2>
                    <label v-if="account?.provider === 'meta'"
                        >Template Meta<select
                            v-model="f.message_template_id"
                            @change="chooseTemplate"
                        >
                            <option :value="null">Tulis teks draft</option>
                            <option v-for="t in templates" :value="t.id">
                                {{ t.name }} · {{ t.language }}
                            </option>
                        </select></label
                    >
                    <template v-if="!tpl">
                        <label
                            >Template internal · opsional<select
                                @change="useInternal"
                            >
                                <option value="">Gunakan teks sendiri</option>
                                <option value="greeting">
                                    Sapaan pelanggan
                                </option>
                                <optgroup label="Gunakan ulang teks draft saya">
                                    <option v-for="t in internal" :value="t.id">
                                        {{ t.title }} · #{{ t.id }}
                                    </option>
                                </optgroup>
                            </select></label
                        >
                        <label
                            >Pesan draft<textarea
                                rows="6"
                                maxlength="4096"
                                v-model="f.message"
                                placeholder="Tulis pesan Anda di sini…"
                            />
                        </label>
                        <div class="line text-xs">
                            <button
                                class="font-semibold text-emerald-700"
                                @click="
                                    f.message = (f.message || '') + '{{nama}}'
                                "
                            >
                                + Nama kontak</button
                            >{{ f.message?.length || 0 }} / 4096
                        </div>
                        <p class="text-xs">
                            {{
                                account?.provider === "linked"
                                    ? "Teks ini akan dikirim setelah konfirmasi."
                                    : $page.props.internalGateway ? "Untuk teks bebas, pilih Linked Devices. Meta memerlukan template yang disetujui." : "Gunakan template yang disetujui Meta untuk mengirim pesan."
                            }}
                        </p>
                    </template>
                    <template v-else
                        ><p class="rounded-lg bg-emerald-50 p-3 text-xs">
                            Hanya isi template Meta yang akan dikirim. Teks
                            draft Anda tetap tersimpan.
                        </p>
                        <p v-if="fields.length" class="text-xs">
                            Gunakan name untuk nama kontak, kolom khusus, atau
                            =teks tetap.
                        </p>
                        <label v-for="k in fields"
                            >{{ k
                            }}<input
                                list="keys"
                                v-model="f.mapping[k]"
                                placeholder="name"
                        /></label>
                        <datalist id="keys">
                            <option
                                v-for="v in [
                                    'name',
                                    'city',
                                    'company',
                                    'phone',
                                    'email',
                                ]"
                            >
                                {{ v }}
                            </option>
                        </datalist></template
                    >
                    <template v-if="account?.provider !== 'linked'"
                        ><label class="flex items-center gap-1"
                            ><Paperclip :size="14" />Lampiran · JPEG/PNG 5 MB,
                            MP4/PDF 15 MB</label
                        >
                        <input
                            ref="picker"
                            type="file"
                            accept="image/jpeg,image/png,video/mp4,application/pdf"
                            @change="
                                chooseFile(
                                    ($event.target as HTMLInputElement)
                                        .files?.[0],
                                )
                            "
                        />
                    </template>
                    <div class="line text-xs" v-if="attachment">
                        <span class="truncate">{{
                            attachment.name
                        }}</span><button
                            class="text-rose-700"
                            @click="chooseFile()"
                        >
                            Hapus lampiran
                        </button>
                    </div>
                    <p
                        v-if="copy && p.attachment && !attachment"
                        class="text-xs"
                    >
                        Pilih ulang lampiran untuk salinan ini.
                    </p>
                    <p v-if="tpl" class="text-xs">
                        Lampiran harus sesuai dengan header template yang
                        disetujui.
                    </p>
                    <div class="border-t pt-4">
                        <label
                            >Nomor WhatsApp untuk pengujian<input
                                type="tel"
                                list="test-contacts"
                                v-model="test"
                                placeholder="+62812…"
                        /></label>
                        <datalist id="test-contacts">
                            <option
                                v-for="c in directory.filter(
                                    (c) =>
                                        c.test_allowed &&
                                        (account?.provider === 'linked' ||
                                            (!c.reason && testConfigured)),
                                )"
                                :key="c.id"
                                :value="c.phone"
                            >
                                {{ c.name }}
                            </option>
                        </datalist>
                        <div class="line text-xs">
                            {{
                                account?.provider === "meta" && !testConfigured
                                    ? "Daftarkan nomor uji Meta di WA_TEST_NUMBERS."
                                    : "Masukkan satu nomor berizin dari Kontak dan isi judul."
                            }}<button
                                class="alt"
                                :disabled="busy || !testReady"
                                @click="submit('test')"
                            >
                                Kirim Uji
                            </button>
                        </div>
                    </div>
                </section>
                <section class="panel space-y-3">
                    <h2>04 · Waktu pengiriman</h2>
                    <div class="flex gap-4">
                        <label
                            ><input
                                type="radio"
                                v-model="scheduled"
                                :value="false"
                            />
                            Kirim sekarang</label
                        ><label
                            ><input
                                type="radio"
                                v-model="scheduled"
                                :value="true"
                            />
                            Jadwalkan</label
                        >
                    </div>
                    <label v-if="scheduled"
                        >Tanggal dan waktu WIB (Asia/Jakarta)<input
                            type="datetime-local"
                            v-model="f.schedule"
                    /></label>
                </section>
            </fieldset>
            <div class="space-y-4 lg:sticky lg:top-4">
                <div
                    class="mx-auto max-w-xs overflow-hidden rounded-[2rem] border-[7px] border-slate-800 bg-[#eceae2] shadow-xl"
                >
                    <div class="bg-emerald-900 px-5 py-4 text-white">
                        <strong>{{
                            account?.name || "Pratinjau pesan"
                        }}</strong>
                        <div class="text-xs">
                            {{
                                result?.samples[sample]?.name ||
                                example?.name ||
                                "Belum ada penerima"
                            }}
                        </div>
                    </div>
                    <div class="max-h-80 min-h-56 overflow-auto p-4">
                        <div
                            class="space-y-2 rounded-xl rounded-tl-none bg-white p-4 shadow-sm"
                        >
                            <template v-if="attachment"
                                ><img
                                    v-if="attachment.mime.startsWith('image/')"
                                    :src="attachment.url"
                                    alt="Lampiran"
                                    class="w-full rounded-lg"
                                /><video
                                    v-else-if="attachment.mime === 'video/mp4'"
                                    controls
                                    :src="attachment.url"
                                    class="w-full rounded-lg"
                                /><a
                                    v-else
                                    :href="attachment.url"
                                    target="_blank"
                                    rel="noopener"
                                    class="block break-all text-emerald-700"
                                    >📎 {{ attachment.name }}</a
                                ></template
                            >
                            <p
                                class="whitespace-pre-wrap break-words"
                                v-for="line in preview"
                            >
                                {{ line }}
                            </p>
                        </div>
                    </div>
                </div>
                <div class="panel space-y-3">
                    <label v-if="examples.length"
                        >Contoh penerima<select v-model="sample">
                            <option v-for="(s, i) in examples" :value="i">
                                {{ s.name }}
                            </option>
                        </select></label
                    >
                    <p v-if="error" class="error">{{ error }}</p>
                    <p class="text-xs">{{ busy ? "Memproses…" : note }}</p>
                    <div class="line">
                        <button
                            class="alt"
                            :disabled="busy"
                            @click="submit('draft')"
                        >
                            Simpan draft</button
                        ><button
                            class="btn"
                            :disabled="busy"
                            @click="submit('preview')"
                        >
                            Pratinjau
                        </button>
                    </div>
                    <template v-if="result"
                        ><strong
                            >{{ result.count }} dari
                            {{ result.count + result.excluded.length }}
                            valid</strong
                        >
                        <span v-if="result.seconds !== null">
                            · ≥ {{ result.seconds }} dtk</span
                        >
                        <details v-if="result.excluded.length">
                            <summary>
                                {{ result.excluded.length }} dikecualikan
                            </summary>
                            <div class="max-h-32 overflow-auto">
                                <p v-for="x in result.excluded">{{ x }}</p>
                            </div>
                        </details>
                    </template>
                    <button
                        class="btn w-full"
                        :disabled="!!sendReason"
                        aria-describedby="send-reason"
                        @click="submit(scheduled ? 'schedule' : 'send')"
                    >
                        {{
                            scheduled
                                ? "Jadwalkan pengiriman"
                                : "Kirim Sekarang"
                        }}
                    </button>
                    <p
                        id="send-reason"
                        role="status"
                        class="text-xs text-slate-600"
                    >
                        {{
                            sendReason ||
                            "Hanya penerima valid yang akan dikirimi pesan setelah konfirmasi."
                        }}
                    </p>
                </div>
            </div>
        </div></Layout
    >
</template>
