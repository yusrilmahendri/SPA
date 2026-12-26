<script setup lang="ts">
import Layout from "@/Layouts/AuthenticatedLayout.vue";
import Pager from "@/Components/Pager.vue";
import { router, Link } from "@inertiajs/vue3";
import { computed, ref, watch } from "vue";
import Modal from "@/Components/Modal.vue";
import ContactSync, { type Sender } from "@/Components/ContactSync.vue";
import { usePoll } from "@inertiajs/vue3";
import axios from "axios";
const p = defineProps<{
    eligible: number;
    senders: Sender[];
    contacts: any;
    groups: any[];
    filters: any;
}>();
const downloadQuery = computed(() => new URLSearchParams(p.filters));
const requestedSender = Number(
    new URLSearchParams(location.search).get("sender"),
);
const sender = ref(
    p.senders.find((a) => a.id === requestedSender)?.id ??
        p.senders.find((a) => a.connected)?.id ??
        p.senders[0]?.id,
);
const sending = ref(false);
const pageIds = computed<number[]>(() => p.contacts.data.map((c: any) => c.id));
const allChecked = computed(
    () =>
        pageIds.value.length > 0 &&
        pageIds.value.every((id) => ids.value.includes(id)),
);
function togglePage() {
    ids.value = allChecked.value
        ? ids.value.filter((id) => !pageIds.value.includes(id))
        : [...new Set([...ids.value, ...pageIds.value])];
}
async function selectAll() {
    try {
        ids.value = (
            await axios.get("/contacts", {
                params: { ...p.filters, selection: 1 },
            })
        ).data;
    } catch {
        error.value = "Gagal memilih kontak";
    }
}
function compose() {
    sending.value = true;
    router.post(
        "/contacts/compose",
        { ids: ids.value, sender: sender.value },
        { onFinish: () => (sending.value = false) },
    );
}
const poll = usePoll(
    5000,
    { only: ["senders", "contacts", "eligible"] },
    { autoStart: false },
);
watch(
    () =>
        p.senders.some((s) =>
            ["queued", "requesting", "waiting"].includes(s.sync_status),
        ),
    (pending) => (pending ? poll.start() : poll.stop()),
    { immediate: true },
);

const groupPage = location.pathname === "/groups",
    filter = ref({ q: "", group: "", status: "", synced: "", ...p.filters }),
    form = ref<any>(),
    custom = ref("{}"),
    ids = ref<number[]>([]),
    group = ref(""),
    file = ref<File>(),
    rows = ref<any[]>([]),
    error = ref(""),
    upload = ref(false);
const permission = ref<any>(null);
function recordConsent() {
    const data = permission.value;
    router.post(
        "/contacts/" + data.id + "/consent",
        { ...data, consent_at: new Date(data.consent_at).toISOString() },
        { preserveScroll: true, onSuccess: () => (permission.value = null) },
    );
}
function edit(c?: any) {
    error.value = "";
    form.value = c
        ? {
              ...c,
              groups: c.groups.map((g: any) => g.id),
              consent_at: c.consent_at?.slice(0, 16),
          }
        : { status: "active", consent: false, groups: [] };
    custom.value = JSON.stringify(
        Object.fromEntries(
            (c?.fields || []).map((f: any) => [f.name, f.value]),
        ),
    );
}
function save() {
    try {
        form.value.custom = JSON.parse(custom.value);
    } catch {
        error.value = "Periksa format JSON";
        return;
    }
    router.post("/contacts/" + (form.value.id || ""), form.value, {
        onSuccess: () => (form.value = null),
    });
}
function bulk(action: string, selected = ids.value) {
    if (action === "delete" && !confirm("Hapus kontak terpilih?")) return;
    router.post(
        "/contacts/bulk",
        { action, ids: selected, group: group.value || undefined },
        { onSuccess: () => (ids.value = []) },
    );
}
function changeGroup(g?: any) {
    const name = prompt("Nama grup", g?.name || "");
    if (name) router.post("/groups/" + (g?.id || ""), { name });
}
function removeGroup(id: number) {
    if (confirm("Hapus grup?")) router.delete("/groups/" + id);
}
async function preview(e: Event) {
    file.value = (e.target as HTMLInputElement).files?.[0];
    rows.value = [];
    error.value = "";
    if (file.value)
        try {
            rows.value = (
                await axios.postForm("/contacts/import", { file: file.value })
            ).data;
        } catch (e: any) {
            error.value = e.response?.data.message || "Berkas gagal";
        }
}
function commit() {
    router.post(
        "/contacts/import",
        { file: file.value, commit: true },
        {
            onSuccess: () => {
                upload.value = false;
                rows.value = [];
            },
        },
    );
}
</script>
<template>
    <Layout :provider="senders.find((s) => s.id === sender)?.provider">
        <div v-if="groupPage" class="panel">
            <div class="line">
                <h2>{{ groups.length }} grup</h2>
                <button class="btn" @click="changeGroup()">Tambah grup</button>
            </div>
            <div v-for="g in groups" class="line border-b py-4">
                <Link :href="'/contacts?group=' + g.id"
                    >{{ g.name }} · {{ g.contacts_count }} kontak</Link
                >
                <div class="flex gap-2">
                    <button class="alt" @click="changeGroup(g)">Edit</button
                    ><button class="alt" @click="removeGroup(g.id)">
                        Hapus
                    </button>
                </div>
            </div>
            <Link class="mt-4 inline-block text-emerald-700" href="/contacts"
                >Pilih anggota dari daftar kontak →</Link
            >
        </div>
        <template v-else>
            <Modal :show="!!permission" @close="permission = null">
                <form
                    v-if="permission"
                    class="panel space-y-4"
                    @submit.prevent="recordConsent"
                >
                    <h2>Catat izin · {{ permission.phone }}</h2>
                    <p v-for="message in $page.props.errors" class="error">
                        {{ message }}
                    </p>
                    <label
                        >Cakupan<select v-model="permission.scope">
                            <option v-if="$page.props.internalGateway" value="test_once">
                                Satu pesan uji Linked Devices
                            </option>
                            <option value="broadcast">
                                Pesan broadcast dan uji
                            </option>
                        </select></label
                    >
                    <label
                        >Sumber atau bukti izin<input
                            v-model="permission.source"
                            required
                            maxlength="200"
                    /></label>
                    <label
                        >Waktu persetujuan lokal<input
                            v-model="permission.consent_at"
                            type="datetime-local"
                            required
                    /></label>
                    <label
                        ><input
                            type="checkbox"
                            required
                            v-model="permission.confirmed"
                        />
                        Penerima menyetujui cakupan ini.</label
                    >
                    <button
                        type="button"
                        class="alt"
                        @click="permission = null"
                    >
                        Batal
                    </button>
                    <button class="btn">Simpan izin</button>
                </form>
            </Modal>
            <p>
                {{ eligible }} dari {{ contacts.total }} kontak dalam hasil ini
                memenuhi syarat broadcast
            </p>
            <ContactSync :senders="senders" v-model="sender" />
            <div class="line">
                <div class="flex gap-2">
                    <button class="alt" @click="upload = !upload">Impor</button
                    ><a
                        class="alt"
                        :href="'/contacts?download=csv&' + downloadQuery"
                        >CSV</a
                    ><a
                        class="alt"
                        :href="'/contacts?download=xlsx&' + downloadQuery"
                        >Excel</a
                    >
                </div>
                <div class="flex flex-wrap gap-2">
                    <button class="alt" @click="edit()">Tambah kontak</button>
                    <button
                        class="btn"
                        :disabled="!ids.length || sending"
                        @click="compose"
                    >
                        Buat Broadcast ({{ ids.length }})
                    </button>
                </div>
            </div>
            <p class="error" v-if="error">{{ error }}</p>
            <section v-if="upload" class="panel">
                <a class="text-emerald-700" href="/contacts?download=template"
                    >Unduh format CSV</a
                >
                <p>
                    CSV atau XLSX · consent 1/0 · tanggal UTC · status active,
                    inactive, unsubscribe
                </p>
                <input type="file" accept=".csv,.xlsx" @change="preview" />
                <div class="max-h-56 overflow-auto">
                    <p
                        v-for="row in rows"
                        :class="{ 'text-red-700': row.error }"
                    >
                        {{ row.name }} · {{ row.error || row.phone }}
                    </p>
                </div>
                <button
                    class="btn"
                    :disabled="!rows.length || rows.some((r) => r.error)"
                    @click="commit"
                >
                    Impor {{ rows.length }} kontak
                </button>
            </section>
            <Modal :show="!!form" @close="form = null"
                ><form
                    v-if="form"
                    class="panel gridform"
                    @submit.prevent="save"
                >
                    <h2 class="sm:col-span-2">
                        {{ form.id ? "Edit kontak" : "Tambah kontak" }}
                    </h2>
                    <p
                        v-for="message in $page.props.errors"
                        class="error sm:col-span-2"
                    >
                        {{ message }}
                    </p>
                    <p v-if="error" class="error">{{ error }}</p>
                    <label
                        v-for="(label, k) in {
                            name: 'Nama',
                            phone: 'WhatsApp',
                            email: 'Email',
                            city: 'Kota',
                            company: 'Perusahaan',
                            notes: 'Catatan',
                            source: 'Sumber izin',
                        }"
                        >{{ label
                        }}<input
                            :readonly="
                                k === 'phone' &&
                                form.origin &&
                                form.origin !== 'local'
                            "
                            v-model="form[k]"
                    /></label>
                    <label
                        >Status<select v-model="form.status">
                            <option>active</option>
                            <option>inactive</option>
                            <option>unsubscribe</option>
                        </select></label
                    >
                    <label
                        >Tanggal izin (UTC)<input
                            type="datetime-local"
                            v-model="form.consent_at"
                    /></label>
                    <label class="self-center"
                        ><input type="checkbox" v-model="form.consent" />
                        Memiliki izin menerima pesan</label
                    >
                    <label
                        >Atribut tambahan (JSON)<textarea v-model="custom" />
                    </label>
                    <div>
                        <label v-for="g in groups"
                            ><input
                                type="checkbox"
                                v-model="form.groups"
                                :value="g.id"
                            />
                            {{ g.name }}</label
                        >
                    </div>
                    <button class="alt" type="button" @click="form = null">
                        Tutup</button
                    ><button class="btn">Simpan</button>
                </form></Modal
            >
            <div class="panel overflow-auto">
                <form
                    class="mb-4 flex flex-wrap gap-2 sm:flex-nowrap"
                    @submit.prevent="router.get('/contacts', filter)"
                >
                    <input
                        v-model="filter.q"
                        placeholder="Nama atau nomor"
                    /><select v-model="filter.group">
                        <option value="">Semua grup</option>
                        <option v-for="g in groups" :value="g.id">
                            {{ g.name }}
                        </option></select
                    ><select v-model="filter.status">
                        <option value="">Semua status</option>
                        <option>active</option>
                        <option>inactive</option>
                        <option>unsubscribe</option></select
                    ><select v-model="filter.synced">
                        <option value="">Semua sumber</option>
                        <option value="1">Hasil sinkronisasi</option></select
                    ><button class="alt">Cari</button>
                </form>
                <div class="line my-3">
                    <button
                        v-if="contacts.total"
                        @click="selectAll"
                        class="font-semibold text-emerald-700"
                    >
                        Pilih semua {{ contacts.total }} hasil
                    </button>
                    <button v-if="ids.length" @click="ids = []">
                        Bersihkan pilihan
                    </button>
                </div>
                <div class="line mb-3" v-if="ids.length">
                    {{ ids.length }} dipilih
                    <div>
                        <select v-model="group">
                            <option v-for="g in groups" :value="g.id">
                                {{ g.name }}
                            </option>
                        </select>
                    </div>
                    <button class="btn" :disabled="!group" @click="bulk('add')">
                        Masukkan grup</button
                    ><button class="alt" @click="bulk('delete')">Hapus</button>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th>
                                <input
                                    type="checkbox"
                                    :checked="allChecked"
                                    aria-label="Pilih halaman ini"
                                    @change="togglePage"
                                />
                            </th>
                            <th>Nama</th>
                            <th>WhatsApp</th>
                            <th>Sumber</th>
                            <th>Status</th>
                            <th>Izin</th>
                            <th>Grup</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="c in contacts.data">
                            <td>
                                <input
                                    type="checkbox"
                                    v-model="ids"
                                    :value="c.id"
                                />
                            </td>
                            <td>{{ c.name }}</td>
                            <td>{{ c.phone }}</td>
                            <td>
                                <span class="badge">{{
                                    c.origin === "mock"
                                        ? "Simulasi"
                                        : c.origin === "linked"
                                          ? "Perangkat tertaut"
                                          : c.origin === "whatsapp"
                                            ? "WhatsApp"
                                            : "Lokal"
                                }}</span>
                                <p
                                    v-if="c.synced_at"
                                    class="text-xs text-slate-500"
                                >
                                    {{
                                        new Date(c.synced_at).toLocaleString(
                                            "id-ID",
                                            { timeZone: "Asia/Jakarta" },
                                        )
                                    }}
                                    WIB
                                </p>
                            </td>
                            <td>{{ c.status }}</td>
                            <td>
                                <span
                                    :class="
                                        c.consent
                                            ? 'text-emerald-700'
                                            : 'text-rose-700'
                                    "
                                >
                                    {{ c.consent ? "Ya" : "Tidak" }}
                                </span>
                                <p v-if="c.test_once">Izin satu uji aktif</p>
                                <button
                                    class="alt"
                                    v-if="
                                        c.reason &&
                                        c.status === 'active' &&
                                        c.reason !== 'Unsubscribe' &&
                                        !c.consent
                                    "
                                    @click="
                                        permission = {
                                            id: c.id,
                                            phone: c.phone,
                                            scope: $page.props.internalGateway ? 'test_once' : 'broadcast',
                                            source: '',
                                            confirmed: false,
                                        }
                                    "
                                >
                                    Catat izin
                                </button>
                                <p
                                    v-if="c.reason"
                                    class="text-xs text-rose-700"
                                >
                                    {{ c.reason }}
                                </p>
                                <p
                                    v-if="c.source || c.consent_at"
                                    class="text-xs text-slate-500"
                                >
                                    {{ c.source || "Sumber belum dicatat" }}
                                    <span v-if="c.consent_at">
                                        ·
                                        {{
                                            new Date(
                                                c.consent_at,
                                            ).toLocaleString("id-ID")
                                        }}</span
                                    >
                                </p>
                            </td>
                            <td>
                                <span class="badge" v-for="g in c.groups">{{
                                    g.name
                                }}</span>
                            </td>
                            <td>
                                <button
                                    class="mr-3 text-emerald-700"
                                    @click="edit(c)"
                                >
                                    Edit</button
                                ><button @click="bulk('delete', [c.id])">
                                    Hapus
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <Pager preserve :items="contacts" />
            </div> </template
    ></Layout>
</template>
