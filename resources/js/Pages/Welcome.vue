<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import {
    ArrowRight,
    Check,
    CircleCheck,
    Clock3,
    Layers3,
    Users,
    ChartNoAxesCombined,
    Send,
    CalendarDays,
    ShieldCheck,
    ChevronDown,
} from "lucide-vue-next";
import ApplicationLogo from "@/Components/ApplicationLogo.vue";
import SponsorBanner from "@/Components/SponsorBanner.vue";
defineProps<{
    plan: Record<string, number>;
    contact: string;
    banners: Record<string, { name: string; nonce: string }>;
}>();
const features = [
    {
        icon: Users,
        title: "Kenali audiens",
        body: "Kelompokkan pelanggan sesuai kebutuhan dan simpan sumber serta waktu persetujuan mereka.",
    },
    {
        icon: Layers3,
        title: "Susun sekali, pakai kembali",
        body: "Gunakan template yang disetujui Meta. Periksa variabel dan penerima sebelum mengirim.",
    },
    {
        icon: ChartNoAxesCombined,
        title: "Pantau setiap pengiriman",
        body: "Lihat status pengiriman dan baca alasan pesan gagal dari riwayat kampanye.",
    },
];
const articles = [
    [
        "Mencatat izin pelanggan",
        "Saat pelanggan meminta pengingat, jelaskan isi pesan dan frekuensinya. Di Kontak, catat nomor, sumber persetujuan, dan tanggal pemberian izin. Pisahkan persetujuan promosi dari pembaruan transaksi. Hormati permintaan berhenti.",
    ],
    [
        "Menjadwalkan pengingat",
        "Buka Buat broadcast, pilih akun serta template untuk pengingat, lalu tentukan grup. Isi variabel dan tinjau contoh pesan. Periksa zona WIB, pilih jadwal, dan konfirmasi. Pantau antrean di Terjadwal.",
    ],
    [
        "Membaca laporan pengiriman",
        "Buka Log pengiriman lalu pilih kampanye. Status diterima oleh API berbeda dari pesan yang sampai di perangkat. Periksa alasan gagal atau dilewati. Jika hasil belum diketahui, periksa kembali sebelum mengirim ulang.",
    ],
];
const faq = [
    [
        "Apakah saya perlu kartu kredit?",
        "Tidak. Semua workspace menggunakan Free. Biaya layanan WhatsApp dari Meta dapat berlaku secara terpisah.",
    ],
    [
        "Bagaimana cara menghubungkan nomor?",
        "Admin dapat membuka Akun WhatsApp dan mengikuti proses Meta Cloud API menggunakan akun bisnis yang berwenang.",
    ],
    [
        "Apakah semua kontak bisa dikirimi pesan?",
        "Kirim hanya kepada penerima yang sudah memberi izin. Kontak yang berhenti berlangganan dikecualikan dari pengiriman.",
    ],
    [
        "Apa yang terjadi saat kuota pesan habis?",
        "Pengiriman dapat dijeda. Kuota pesan diperbarui setiap awal bulan UTC. Periksa sisa kuota sebelum melanjutkan kampanye.",
    ],
];
</script>
<template>
    <Head title="Sapa · Broadcast WhatsApp untuk bisnis" />
    <div class="min-h-screen bg-[#fcfdf9] text-slate-700">
        <header class="line mx-auto max-w-6xl px-5 py-6">
            <ApplicationLogo />
            <nav class="hidden gap-7 font-medium md:flex">
                <a href="#fitur">Fitur</a><a href="#cara">Cara kerja</a
                ><a href="#free">Paket</a><a href="#artikel">Panduan</a
                ><a href="#faq">FAQ</a>
            </nav>
            <Link v-if="$page.props.auth.user" class="btn" :href="$page.props.auth.user.super_admin ? '/platform' : '/dashboard'"
                >Dashboard</Link
            >
            <div v-else class="flex items-center gap-4 font-semibold">
                <Link href="/login">Masuk</Link
                ><Link class="btn" href="/register">Daftar gratis</Link>
            </div>
        </header>
        <main>
            <section
                class="mx-auto grid max-w-6xl items-center gap-12 px-5 pb-20 pt-12 lg:grid-cols-2 lg:py-24"
            >
                <div>
                    <span class="badge"
                        ><span
                            class="mr-2 size-2 rounded-full bg-emerald-600"
                        />WhatsApp untuk tim bisnis</span
                    >
                    <h1
                        class="my-6 text-5xl font-black leading-[1.04] tracking-[-.05em] text-emerald-950 sm:text-6xl lg:text-[4.35rem]"
                    >
                        Sapa pelanggan<br />di
                        <span class="text-emerald-700">waktu yang tepat.</span>
                    </h1>
                    <p class="max-w-md text-lg leading-relaxed text-slate-600">
                        Kelola kontak, jadwalkan broadcast WhatsApp, dan pantau
                        pengiriman bersama tim dalam satu ruang kerja.
                    </p>
                    <div class="mt-8 flex flex-wrap items-center gap-5">
                        <Link
                            class="btn !rounded-xl !px-6 !py-4"
                            :href="
                                $page.props.auth.user
                                    ? ($page.props.auth.user.super_admin ? '/platform' : '/dashboard')
                                    : '/register'
                            "
                            >{{
                                $page.props.auth.user
                                    ? "Buka dashboard"
                                    : "Mulai gratis"
                            }}<ArrowRight :size="18" /></Link
                        ><a class="font-semibold text-emerald-800" href="#cara"
                            >Lihat cara kerja ↓</a
                        >
                    </div>
                </div>
                <div
                    class="hero relative isolate overflow-hidden rounded-[2rem] bg-[#d7f3df] px-5 py-12 sm:px-14 sm:py-16"
                >
                    <div
                        class="absolute -right-24 -top-24 -z-10 size-80 rounded-full border-[55px] border-[#b5e7c8]"
                    />
                    <div
                        class="absolute -bottom-28 -left-28 -z-10 size-96 rounded-full bg-[#a6dfc5]"
                    />
                    <div
                        class="rounded-3xl bg-white p-6 shadow-[0_24px_56px_#065f4624]"
                    >
                        <div class="line">
                            <div
                                class="flex items-center gap-3 font-bold text-emerald-950"
                            >
                                <span
                                    class="rounded-xl bg-emerald-800 p-2.5 text-white"
                                    ><Send :size="18" /></span
                                >Broadcast
                            </div>
                            <span class="badge">Contoh</span>
                        </div>
                        <h2 class="mb-1 mt-8 text-xl">Pengingat kelas kopi</h2>
                        <p class="flex items-center gap-2 text-slate-500">
                            <Users :size="16" />Peserta kelas Sabtu
                        </p>
                        <div
                            class="my-6 rounded-2xl rounded-bl-sm bg-emerald-50 p-4 leading-relaxed text-emerald-950"
                        >
                            Halo Rani, sampai jumpa besok pukul 10.00 di kelas
                            seduh kopi. Bawa tumbler kesukaanmu, ya!
                        </div>
                        <div
                            class="flex items-center gap-2 border-t pt-5 font-medium"
                        >
                            <CalendarDays
                                :size="17"
                                class="text-emerald-700"
                            />Jumat
                            <Clock3
                                class="ml-3 text-emerald-700"
                                :size="16"
                            />16.00 WIB
                        </div>
                    </div>
                    <div
                        class="ml-auto -mt-2 flex w-fit items-center gap-2 rounded-xl bg-emerald-900 px-4 py-3 font-semibold text-white shadow-xl"
                    >
                        <CircleCheck :size="18" class="text-emerald-300" />Pesan
                        terjadwal
                    </div>
                </div>
            </section>
            <section id="fitur" class="border-y bg-white">
                <div class="mx-auto max-w-6xl px-5 py-16">
                    <h2 class="text-3xl tracking-tight">
                        Dari daftar kontak hingga laporan
                    </h2>
                    <div class="mt-9 grid gap-8 md:grid-cols-3">
                        <article v-for="f in features">
                            <component
                                :is="f.icon"
                                class="mb-5 size-11 rounded-xl bg-emerald-50 p-2 text-emerald-700"
                            />
                            <h3 class="text-lg font-bold text-slate-950">
                                {{ f.title }}
                            </h3>
                            <p class="mt-2 leading-relaxed">{{ f.body }}</p>
                        </article>
                    </div>
                </div>
            </section>
            <div class="mx-auto max-w-6xl px-5">
                <section
                    id="cara"
                    class="grid items-center gap-10 py-20 md:grid-cols-2"
                >
                    <div>
                        <h2 class="mb-8 text-3xl">
                            Tiga langkah untuk memulai
                        </h2>
                        <div
                            v-for="(step, i) in [
                                'Daftar dan verifikasi email untuk membuat ruang kerja tim.',
                                'Hubungkan akun bisnis melalui Meta Cloud API dan impor kontak yang memberi izin.',
                                'Pilih template, periksa pratinjau, lalu kirim atau jadwalkan pesan.',
                            ]"
                            class="mb-5 flex max-w-md gap-4 text-base leading-relaxed"
                        >
                            <b class="text-emerald-700">0{{ i + 1 }}</b
                            >{{ step }}
                        </div>
                    </div>
                    <div
                        id="free"
                        class="rounded-3xl bg-emerald-950 p-8 text-emerald-50"
                    >
                        <div class="line">
                            <h2 class="m-0 text-3xl text-white">Free</h2>
                            <ShieldCheck />
                        </div>
                        <p class="mb-6 mt-2">
                            Rp0 untuk Sapa · Tanpa kartu kredit
                        </p>
                        <p
                            v-for="line in [
                                plan.workspaces + ' workspace per pemilik',
                                plan.accounts + ' akun WhatsApp per workspace',
                                plan.contacts + ' kontak per workspace',
                                plan.messages +
                                    ' pesan per bulan per workspace',
                            ]"
                            class="mb-3 flex items-center gap-3"
                        >
                            <Check class="text-emerald-300" :size="17" />{{
                                line
                            }}
                        </p>
                        <Link
                            class="alt mt-3 text-emerald-950"
                            :href="
                                $page.props.auth.user
                                    ? ($page.props.auth.user.super_admin ? '/platform' : '/dashboard')
                                    : '/register'
                            "
                            >Buka Sapa <ArrowRight :size="16"
                        /></Link>
                    </div>
                </section>
                <section
                    v-for="(section, i) in [articles, faq]"
                    :id="i ? 'faq' : 'artikel'"
                    class="grid gap-6 border-t py-12 md:grid-cols-[1fr_2fr]"
                >
                    <h2 class="text-2xl">
                        {{ i ? "Pertanyaan umum" : "Artikel & tutorial" }}
                    </h2>
                    <div>
                        <details
                            v-for="[question, answer] in section"
                            class="group border-b py-4"
                        >
                            <summary
                                class="line cursor-pointer flex-nowrap text-base font-semibold text-emerald-950"
                            >
                                {{ question
                                }}<ChevronDown
                                    class="shrink-0 group-open:rotate-180"
                                    :size="18"
                                />
                            </summary>
                            <p class="mt-3 leading-7">{{ answer }}</p>
                        </details>
                        <SponsorBanner
                            v-if="banners[i ? 'faq' : 'articles']"
                            :banner="banners[i ? 'faq' : 'articles']"
                        />
                    </div>
                </section>
            </div>
        </main>
        <footer class="border-t bg-white">
            <div class="mx-auto grid max-w-6xl gap-6 px-5 py-10 md:grid-cols-3">
                <div>
                    <ApplicationLogo />
                    <p class="mt-3">
                        Kontak ·
                        <a class="underline" :href="'mailto:' + contact">{{
                            contact
                        }}</a>
                    </p>
                </div>
                <details id="privacy">
                    <summary class="cursor-pointer font-semibold">
                        Kebijakan privasi
                    </summary>
                    <p class="mt-3 leading-6">
                        Sapa memproses data akun, kontak, bukti persetujuan, isi
                        kampanye, serta log untuk mengelola dan mengirim pesan.
                        Meta menerima data yang diperlukan untuk pengiriman.
                        Sponsor hanya memperoleh laporan agregat. Hubungi
                        pengelola untuk meminta akses, koreksi, atau penghapusan
                        data. Riwayat audit dapat tetap tersimpan setelah
                        pengarsipan.
                    </p>
                </details>
                <details id="terms">
                    <summary class="cursor-pointer font-semibold">
                        Ketentuan layanan
                    </summary>
                    <p class="mt-3 leading-6">
                        Gunakan nomor bisnis yang Anda kuasai. Simpan bukti izin
                        penerima, patuhi kebijakan WhatsApp, dan hentikan pesan
                        jika diminta. Spam dan penyalahgunaan dapat
                        mengakibatkan penangguhan. Paket Free mengikuti kuota
                        yang ditampilkan. Biaya dari Meta dapat berlaku.
                    </p>
                </details>
            </div>
        </footer>
    </div>
</template>
<style scoped>
.hero {
    background-image: radial-gradient(#04785720 1px, transparent 1px);
    background-size: 18px 18px;
}
nav a:hover {
    color: #047857;
}
</style>
