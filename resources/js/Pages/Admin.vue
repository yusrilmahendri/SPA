<script setup lang="ts">
import RemovalDialog from "@/Components/RemovalDialog.vue";
import { Trash2, Unplug } from "lucide-vue-next";
import LinkedDevices from "@/Components/LinkedDevices.vue";
import EmbeddedSignup from "@/Components/EmbeddedSignup.vue";
function disconnect(id: number) {
    if (
        confirm(
            "Putuskan akses Sapa dan hapus kredensial lokal? Untuk melepaskan Cloud API, buka Pengaturan → Akun → Platform Bisnis di WhatsApp Business.",
        )
    )
        router.post("/accounts/" + id + "/disconnect");
}
import Layout from "@/Layouts/AuthenticatedLayout.vue";
import { router, usePage } from "@inertiajs/vue3";
import { ref } from "vue";
const props = defineProps<{
    devices: InstanceType<typeof LinkedDevices>["$props"]["devices"];
    signup: {
        ready: boolean;
        appId: string;
        configId: string;
        version: string;
    };
    settings: any;
    accounts: any[];
    users: any[];
}>();
const deletion = ref<InstanceType<typeof RemovalDialog>>();
const workspaceName = ref("");
const internal = usePage().props.internalGateway;
const linked = ref(
    internal && location.pathname === "/accounts" && location.hash !== "#meta",
);
const settings = ref({ ...props.settings });
const path = location.pathname,
    isUsers = path === "/users",
    form = ref<any>();
function edit(item?: any) {
    form.value = {
        enabled: true,
        version: "v23.0",
        mps: 5,
        ...item,
        role: item?.role || "operator",
    };
}
function save() {
    router.post(path + "/" + (form.value.id || ""), form.value, {
        onSuccess: () => (form.value = null),
    });
}
const origin = location.origin;
</script>
<template>
    <Layout>
        <RemovalDialog
            v-if="path === '/accounts'"
            resource="accounts"
            ref="deletion"
            @removed="form = null"
        />
        <div v-if="path === '/accounts'" class="flex flex-wrap gap-2">
            <button
                v-if="internal"
                :class="linked ? 'btn' : 'alt'"
                @click="linked = true"
            >
                Perangkat tertaut</button
            ><button
                v-if="internal"
                :class="linked ? 'alt' : 'btn'"
                @click="linked = false"
            >
                Meta Cloud API · Resmi
            </button>
        </div>
        <LinkedDevices
            v-if="path === '/accounts'"
            v-show="linked && internal"
            :devices="devices"
        />
        <div v-if="path === '/settings'" class="panel">
            <form
                v-if="$page.props.membership === 'owner'"
                class="mb-6 max-w-sm border-b pb-4"
                @submit.prevent="
                    router.post('/workspaces', { name: workspaceName })
                "
            >
                <label
                    >Workspace baru<input
                        required
                        maxlength="50"
                        v-model="workspaceName" /></label
                ><button class="alt">Buat workspace</button>
            </form>
            <h2>Lingkungan aplikasi</h2>
            <p>
                Provider mengikuti akun pengirim · Zona jadwal Asia/Jakarta ·
                Penyimpanan UTC
            </p>
            <p v-if="internal">
                Linked Devices mendukung teks melalui sesi QR. Meta Cloud API
                memerlukan template yang disetujui. WA_TEST_NUMBERS wajib untuk
                uji Meta dan opsional untuk membatasi uji Linked Devices.
            </p>
            <form
                class="mt-6 space-y-3"
                @submit.prevent="router.post('/settings', settings)"
            >
                <label
                    >Nama ruang kerja<input
                        v-model="settings.workspace" /></label
                ><label
                    ><input type="checkbox" v-model="settings.enabled" />
                    Aktifkan pengiriman</label
                ><button class="btn">Simpan</button>
            </form>
        </div>
        <template v-else-if="!linked"
            ><EmbeddedSignup
                id="coexistence"
                v-if="!isUsers"
                :signup="signup"
            /><button class="alt" @click="edit()">
                Tambah {{ isUsers ? "pengguna" : "akun" }}
            </button>
            <form v-if="form" class="panel gridform" @submit.prevent="save">
                <label v-if="!isUsers || !form.id"
                    >Nama<input v-model="form.name" required
                /></label>
                <template v-if="isUsers"
                    ><label
                        ><input type="checkbox" v-model="form.enabled" />
                        Pengguna aktif</label
                    ><label v-if="!form.id"
                        >Email<input type="email" v-model="form.email" /></label
                    ><label v-if="!form.id"
                        >Password<input
                            type="password"
                            autocomplete="new-password"
                            v-model="form.password" /></label
                    ><label
                        >Role<select v-model="form.role">
                            <option>operator</option>
                            <option v-if="$page.props.membership === 'owner'">
                                admin
                            </option>
                        </select></label
                    ></template
                >
                <template v-else
                    ><label
                        v-for="(label, k) in {
                            waba: 'Business Account ID',
                            phone_id: 'Phone Number ID',
                            phone: 'Nomor bisnis',
                            version: 'Versi API',
                            mps: 'Pesan per detik',
                        }"
                        >{{ label
                        }}<input
                            v-model="form[k]"
                            :readonly="
                                form.id && ['waba', 'phone_id'].includes(k)
                            " /></label
                    ><label v-for="k in ['token', 'secret', 'verify']"
                        >{{ k }}
                        {{
                            form.id && !form.disconnected_at
                                ? "(kosongkan jika tetap)"
                                : ""
                        }}<input
                            type="password"
                            autocomplete="new-password"
                            v-model="form[k]" /></label></template
                ><button type="button" class="alt" @click="form = null">
                    Tutup</button
                ><button class="btn">Simpan</button>
            </form>
            <section v-for="a in isUsers ? users : accounts" class="panel line">
                <div>
                    <strong>{{ a.name }}</strong>
                    <p v-if="isUsers">{{ a.email }} · {{ a.role }}</p>
                    <div v-else>
                        {{ a.phone }} ·
                        {{
                            a.disconnected_at
                                ? "Diputus"
                                : $page.props.provider === "mock"
                                  ? "Simulasi"
                                  : a.connected
                                    ? "Terhubung"
                                    : "Belum terverifikasi"
                        }}
                        <p class="break-all text-xs">
                            {{ origin }}/hooks/{{
                                a.coexistence ? "meta" : a.id
                            }}
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button
                        class="alt"
                        v-if="isUsers ? a.manageable : !a.coexistence"
                        @click="edit(a)"
                    >
                        {{
                            !isUsers && a.disconnected_at
                                ? "Hubungkan Ulang"
                                : "Edit"
                        }}</button><template
                        v-if="!isUsers && !a.disconnected_at"
                        ><button
                            class="alt"
                            @click="router.post('/accounts/' + a.id + '/test')"
                        >
                            Uji koneksi</button
                        ><button
                            class="btn"
                            @click="router.post('/accounts/' + a.id + '/sync')"
                        >
                            Sinkronkan template</button
                        ><button
                            v-if="a.coexistence || a.connected"
                            class="alt text-rose-700"
                            @click="disconnect(a.id)"
                        >
                            <Unplug :size="16" />Putuskan Koneksi
                        </button></template
                    >
                    <a
                        class="alt"
                        v-if="!isUsers && a.coexistence && a.disconnected_at"
                        href="#coexistence"
                        >Hubungkan Ulang</a
                    >
                    <button
                        class="danger"
                        v-if="!isUsers"
                        @click="
                            deletion?.show([a.id], a.name + ' · ' + a.phone)
                        "
                    >
                        <Trash2 :size="16" />Hapus Akun
                    </button>
                </div>
            </section></template
        ></Layout
    >
</template>
