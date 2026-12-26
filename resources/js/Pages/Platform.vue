<script setup lang="ts">
import Layout from "@/Layouts/AuthenticatedLayout.vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import { ref } from "vue";
type Counts = Record<string, number | null>;
type List = {
    data: {
        id: number;
        name?: string;
        email?: string;
        enabled: boolean;
        super_admin?: boolean;
        internal?: boolean; platform_blocked?:boolean;email_verified_at?:string|null;last_active_at?:string|null; owned?:number; accounts?:number; contacts?:number;messages?:number;members?:number;
    }[];
    next_page_url: string | null;
    prev_page_url: string | null;
};
type Plan = {
    workspaces: number;
    accounts: number;
    contacts: number;
    messages: number;
};
const p = defineProps<{
    period: string;
    dates: string[];
    snapshot: Counts; queue: Counts;
    stats: Counts;
    delivery: Counts;
    growth: Counts;
    resources: Counts | null;
    plan: Plan;
    people: List;
    tenants: List;
    advertising: boolean;
    sponsors: { id: number; name: string; active: boolean }[];
    ads: {
        id: number;
        name: string;
        slot: string; advertiser_id:number; ad_placement_id:number; sponsor_active:boolean;
        impression: number;
        click: number;
        active: boolean;
        starts: string;
        ends: string;
        destination: string;
    }[];
    slots: { id: number; slot: string }[];
}>();
const labels: Record<keyof Plan, string> = {
    workspaces: "Workspace per pemilik",
    accounts: "Akun per workspace",
    contacts: "Kontak per workspace",
    messages: "Pesan per bulan UTC",
};
const placement=useForm({id:0,advertiser_id:0,ad_placement_id:0,starts:'',ends:''});
function editPlacement(ad:typeof p.ads[number]){
    placement.id=ad.id;
    placement.advertiser_id=ad.advertiser_id;
    placement.ad_placement_id=ad.ad_placement_id;
    placement.starts=ad.starts;
    placement.ends=ad.ends;
}
const quotaKeys=['accounts','contacts','messages'] as const
const tab = ref("Ringkasan");
const filter = useForm({ period: p.period, from: p.dates[0], to: p.dates[1] });
const plan = useForm({
    workspaces: p.plan.workspaces,
    accounts: p.plan.accounts,
    contacts: p.plan.contacts,
    messages: p.plan.messages,
});
const sponsor = useForm({ name: "" });
const campaign = useForm({
    advertiser_id: "",
    ad_placement_id: "",
    destination: "",
    banner: null as File | null,
    starts: "",
    ends: "",
});
const entry = useForm({
    advertisement_id: "",
    rupiah: "",
    recorded_on: "",
    reference: "",
});
const format = (n: number | null) =>
    n == null ? "Belum tersedia" : Number(n).toLocaleString("id-ID");
function toggle(resource: string, enabled: boolean, id?: number) {
    if (
        confirm(
            (enabled ? "Aktifkan" : "Nonaktifkan") +
                " " +
                resource +
                " " +
                (id ? "#" + id : "") +
                "?",
        )
    )
        router.post(
            "/platform/" + resource,
            { enabled, id },
            { preserveScroll: true },
        );
}
</script>
<template>
    <Layout>
        <nav class="flex flex-wrap gap-2">
            <button
                v-for="t in [
                    'Ringkasan',
                    'Workspace & kuota','Akses',
                    'Paket Free',
                    'Sponsor',
                    'Keuangan',
                ]"
                @click="tab = t"
                :class="tab === t ? 'btn' : 'alt'"
            >
                {{ t }}
            </button>
        </nav>
        <form
            v-if="tab === 'Ringkasan' || tab === 'Sponsor'"
            class="flex flex-wrap items-end gap-3"
            @submit.prevent="filter.get('/platform', { preserveState: true })"
        >
            <label
                >Periode UTC<select v-model="filter.period">
                    <option value="day">Hari ini</option>
                    <option value="week">Minggu ini</option>
                    <option value="month">Bulan ini</option>
                    <option value="custom">Rentang tanggal</option>
                </select></label
            >
            <template v-if="filter.period === 'custom'"
                ><label
                    >Mulai<input
                        required
                        type="date"
                        v-model="filter.from" /></label
                ><label
                    >Sampai<input
                        required
                        type="date"
                        v-model="filter.to" /></label
            ></template>
            <button class="alt mb-1">Terapkan</button
            ><span class="mb-3 text-xs">{{ dates.join(" — ") }}</span>
        </form>
        <template v-if="tab === 'Ringkasan'">
            <h2>Aktivitas periode terpilih</h2>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <div class="panel" v-for="(value, label) in stats">
                    <small>{{ label }}</small>
                    <p class="mt-3 text-lg font-bold text-emerald-800">
                        {{ format(value) }}
                    </p>
                </div>
            </div>
            <div class="grid gap-4 lg:grid-cols-2">
                <section
                    v-for="(group, title) in {
                        'Pendaftaran per hari': growth,
                        'Status pesan yang dibuat': delivery,
                        'Kondisi saat ini': snapshot, 'Antrean dan kegagalan': queue,
                        'Gateway internal saat ini': resources,
                    }"
                    class="panel"
                >
                    <h2>{{ title }}</h2>
                    <p v-if="!group">Metrik gateway belum tersedia.</p>
                    <p v-else-if="!Object.keys(group).length">
                        Belum ada aktivitas.
                    </p>
                    <div class="max-h-64 overflow-y-auto">
                        <div v-for="(v, k) in group" class="line border-b py-2">
                            <span>{{ k }}</span
                            ><strong>{{ format(v) }}</strong>
                        </div>
                    </div>
                </section>
            </div>
            <p class="text-xs">
                Statistik pengguna mengecualikan Super Admin. Pengguna aktif adalah akun terverifikasi yang mengakses workspace aktif
                selama periode ini sejak pencatatan dimulai. Status pengiriman
                mengikuti pembaruan terakhir untuk pesan yang dibuat dalam periode. Kondisi workspace, antrean, kuota dan gateway merupakan data saat ini kecuali jumlah kegagalan dalam periode.
            </p></template
        >
        <section v-if="tab==='Workspace & kuota'" class="panel overflow-x-auto">
        <h2>Pemakaian paket Free</h2>
        <p class="mb-5">Akun dan kontak yang belum diarsipkan. Pesan dihitung sejak awal bulan UTC. Batas workspace per pemilik tampil di Akses.</p>
        <table><thead><tr><th>Workspace</th><th>Anggota</th><th v-for="k in quotaKeys">{{labels[k]}}</th></tr></thead>
        <tbody><tr v-for="item in tenants.data" :key="item.id"><td><b>{{item.name}}</b> · #{{item.id}}<p>{{ item.enabled?'Aktif':'Ditangguhkan'}}</p></td><td>{{item.members}}</td>
        <td v-for="k in quotaKeys" :class="Number(item[k]??0)>=p.plan[k]?'text-amber-800':''">
        {{item[k]??0}} / {{p.plan[k]}}<br><progress class="h-2 w-28 accent-emerald-600" :max="p.plan[k]||1" :value="item[k]??0"/></td></tr></tbody></table>
        <div class="line mt-4"><Link v-if="tenants.prev_page_url" preserve-state :href="tenants.prev_page_url">← Sebelumnya</Link><Link v-if="tenants.next_page_url" preserve-state :href="tenants.next_page_url">Berikutnya →</Link></div></section>
        <template v-if="tab === 'Akses'"
            ><section
                v-for="(list, key) in { workspaces: tenants, users: people }"
                class="panel"
            >
                <h2>{{ key === "users" ? "Pengguna" : "Workspace" }}</h2>
                <div class="line border-t py-3" v-for="row in list.data">
                    <span class="break-all"
                        >#{{ row.id }} · {{ row.email || row.name }}
                        {{ row.internal ? " · Internal" : "" }}
                        {{ row.super_admin ? " · Super Admin" : "" }}
                        <span v-if="key==='users'" class="block text-xs mt-1">
                        {{row.platform_blocked?'Diblokir platform':!row.enabled?'Nonaktif di workspace':!row.email_verified_at?'Menunggu verifikasi':'Aktif'}}
                        <template v-if="!row.super_admin"> · Workspace dimiliki {{row.owned}} / {{p.plan.workspaces}} · Akses terakhir {{row.last_active_at??'belum tercatat'}} UTC</template></span>
                        <span v-else class="badge">{{row.enabled?'Aktif':'Ditangguhkan'}}</span></span
                    ><button
                        class="alt"
                        v-if="!row.super_admin"
                        @click="toggle(key, key==='users'?!!row.platform_blocked:!row.enabled, row.id)"
                    >
                        {{key==='users'?(row.platform_blocked?'Buka blokir':'Blokir platform'):(row.enabled?'Nonaktifkan':'Aktifkan')}}
                    </button>
                </div>
                <div class="line">
                    <Link
                        v-if="list.prev_page_url"
                        preserve-state
                        :href="list.prev_page_url"
                        >← Sebelumnya</Link
                    ><Link
                        v-if="list.next_page_url"
                        preserve-state
                        :href="list.next_page_url"
                        >Berikutnya →</Link
                    >
                </div>
            </section></template
        >
        <form
            v-if="tab === 'Paket Free'"
            class="panel max-w-xl space-y-4"
            @submit.prevent="plan.post('/platform/plan')"
        >
            <h2>Batas paket Free</h2>
            <p>
                Perubahan berlaku untuk seluruh workspace. Data lama tetap
                tersimpan jika batas diturunkan.
            </p>
            <label v-for="(label, key) in labels"
                >{{ label
                }}<input
                    type="number"
                    required
                    :min="key === 'workspaces' ? 1 : 0"
                    v-model="plan[key]" /></label
            ><button class="btn" :disabled="plan.processing">
                Simpan batas
            </button>
        </form>
        <template v-if="tab === 'Sponsor'">
            <section class="panel line">
                <div>
                    <h2 class="mb-1">
                        Sponsor langsung ·
                        {{ advertising ? "Aktif" : "Nonaktif" }}
                    </h2>
                    Hanya di artikel dan FAQ publik. AdSense belum aktif.
                </div>
                <button class="alt" @click="toggle('feature', !advertising)">
                    {{ advertising ? "Nonaktifkan" : "Aktifkan" }} sponsor
                </button>
            </section>
            <div class="grid gap-4 lg:grid-cols-2">
                <section class="panel">
                    <h2>Pengiklan</h2>
                    <form
                        @submit.prevent="
                            sponsor.post('/platform/sponsor', {
                                onSuccess: () => sponsor.reset(),
                            })
                        "
                        class="flex items-center gap-2"
                    >
                        <input
                            required
                            aria-label="Nama sponsor"
                            placeholder="Nama sponsor"
                            v-model="sponsor.name"
                        /><button class="btn">Tambah</button>
                    </form>
                    <div class="line mt-3" v-for="s in sponsors">
                        {{ s.name
                        }}<button
                            class="alt"
                            @click="toggle('advertisers', !s.active, s.id)"
                        >
                            {{ s.active ? "Nonaktifkan" : "Aktifkan" }}
                        </button>
                    </div>
                </section>
                <form
                    class="panel space-y-2"
                    @submit.prevent="
                        campaign.post('/platform/campaign', {
                            onSuccess: () => campaign.reset(),
                        })
                    "
                >
                    <h2>Banner baru</h2>
                    <label
                        >Sponsor<select
                            required
                            v-model="campaign.advertiser_id"
                        >
                            <option v-for="s in sponsors" :value="s.id">
                                {{ s.name }}
                            </option>
                        </select></label
                    >
                    <label
                        >Posisi<select
                            required
                            v-model="campaign.ad_placement_id"
                        >
                            <option v-for="s in slots" :value="s.id">
                                {{ s.slot }}
                            </option>
                        </select></label
                    >
                    <label
                        >Tujuan HTTPS<input
                            required
                            type="url"
                            v-model="campaign.destination"
                    /></label>
                    <label
                        >Gambar · PNG, JPG atau WebP, hingga 1.500 KB<input
                            type="file"
                            required
                            accept="image/png,image/jpeg,image/webp"
                            @change="
                                campaign.banner =
                                    ($event.target as HTMLInputElement)
                                        .files?.[0] ?? null
                            "
                    /></label>
                    <div class="gridform">
                        <label
                            >Mulai<input
                                type="date"
                                required
                                v-model="campaign.starts" /></label
                        ><label
                            >Selesai<input
                                required
                                type="date"
                                v-model="campaign.ends"
                        /></label>
                    </div>
                    <button class="btn" :disabled="campaign.processing">
                        Simpan sebagai nonaktif
                    </button>
                </form>
            </div>
            <section class="panel overflow-auto">
                <h2>Laporan per banner</h2>
<form class="mb-6 gridform" v-if="placement.id" @submit.prevent="placement.post('/platform/placement',{onSuccess:()=>placement.reset(),preserveScroll:true})">
<label>Sponsor banner #{{placement.id}}<select v-model="placement.advertiser_id"><option v-for="s in sponsors" :value="s.id">{{s.name}}</option></select></label>
<label>Posisi<select v-model="placement.ad_placement_id"><option v-for="s in slots" :value="s.id">{{s.slot}}</option></select></label>
<label>Mulai UTC<input required type="date" v-model="placement.starts"></label>
<label>Selesai UTC<input required type="date" v-model="placement.ends"></label>
<button type="button" class="alt" @click="placement.reset()">Batal</button>
<button class="btn" :disabled="placement.processing">Simpan pengaturan</button></form>
                <table>
                    <thead>
                        <tr>
                            <th>Sponsor dan slot</th>
                            <th>Masa tayang UTC</th>
                            <th>Tayangan</th>
                            <th>Klik</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="a in ads">
                            <td>
                                #{{ a.id }} · {{ a.name }} · {{ a.slot }} {{a.sponsor_active?'':'· sponsor nonaktif'}} <button v-if="!a.active" class="alt" @click="editPlacement(a)">Atur</button>
                                <div class="max-w-xs truncate text-xs">
                                    {{ a.destination }}
                                </div>
                            </td>
                            <td>{{ a.starts }} — {{ a.ends }}</td>
                            <td>{{ a.impression }}</td>
                            <td>{{ a.click }}</td>
                            <td>
                                <button
                                    class="alt"
                                    @click="
                                        toggle(
                                            'advertisements',
                                            !a.active,
                                            a.id,
                                        )
                                    "
                                >
                                    {{ a.active ? "Nonaktifkan" : "Aktifkan" }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section></template
        >
        <form
            v-if="tab === 'Keuangan'"
            class="panel max-w-xl space-y-3"
            @submit.prevent="
                entry.post('/platform/entry', {
                    onSuccess: () => entry.reset(),
                })
            "
        >
            <h2>Catat transaksi aktual</h2>
            <label
                >Jenis transaksi<select v-model="entry.advertisement_id">
                    <option value="">Biaya operasional</option>
                    <option v-for="a in ads" :value="a.id">
                        Pendapatan · {{ a.name }} #{{ a.id }}
                    </option>
                </select></label
            ><label
                >Referensi bukti unik<input
                    v-model="entry.reference"
                    required /></label
            ><label
                >Tanggal<input
                    type="date"
                    required
                    v-model="entry.recorded_on" /></label
            ><label
                >Jumlah (Rp)<input
                    required
                    min="1"
                    type="number"
                    v-model="entry.rupiah" /></label
            ><button :disabled="entry.processing" class="btn">
                Catat transaksi
            </button>
        </form>
    </Layout>
</template>
