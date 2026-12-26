<script setup lang="ts">
import { ref, computed, onUnmounted, watch } from "vue";
import { Link, usePage, router, Head } from "@inertiajs/vue3";
import {
    LayoutDashboard,
    Users,
    Folder,
    Send,
    Clock,
    Files,
    History,
    ChartColumn,
    List,
    Smartphone,
    UserCog,
    Settings,
    Menu,
    LogOut,
    Plus,
} from "lucide-vue-next";
import ApplicationLogo from "@/Components/ApplicationLogo.vue";
defineProps<{ provider?: string }>();
const page = usePage(),
    open = ref(false),
    loading = ref(false),
    toast = ref("");
const sections: any[] = [
    ["Ringkasan", ["dashboard", "Dashboard", LayoutDashboard]],
    [
        "Audiens",
        ["contacts", "Kontak", Users],
        ["groups", "Grup kontak", Folder],
    ],
    [
        "Pesan",
        ["broadcasts", "Broadcast", Send],
        ["scheduled", "Terjadwal", Clock],
        ["templates", "Template", Files],
        ["history", "Riwayat", History],
    ],
    [
        "Laporan",
        ["analytics", "Analitik", ChartColumn],
        ["logs", "Log pengiriman", List],
    ],
    [
        "Konfigurasi",
        ["accounts", "Akun WhatsApp", Smartphone],
        ["users", "Pengguna", UserCog],
        ["settings", "Pengaturan", Settings],
    ],
];
const path = computed(() => page.url.split(/[/?]/)[1]),
    title = computed(
        () =>
            sections.flat().find((x) => x[0] === path.value)?.[1] ||
            (path.value === "platform"
                ? "Super Admin"
                : path.value === "compose"
                  ? "Buat broadcast"
                  : "Profil"),
    );
let timer: number;
watch(
    () => page.props.notice,
    (v) => {
        toast.value = String(v || "");
        window.clearTimeout(timer);
        timer = window.setTimeout(() => (toast.value = ""), 3000);
    },
    { immediate: true },
);
const stop = router.on("start", (e) => {
        if (!e.detail.visit.only.length) loading.value = true;
    }),
    end = router.on("finish", () => (loading.value = false));
onUnmounted(() => {
    stop();
    end();
});
</script>
<template>
    <Head :title="title" />
    <div class="flex min-h-screen">
        <div
            v-if="open"
            @click="open = false"
            class="fixed inset-0 z-20 bg-slate-900/30 lg:hidden"
        />
        <aside
            class="fixed inset-y-0 left-0 z-30 w-60 overflow-y-auto border-r bg-white p-4"
            :class="open ? 'lg:hidden' : 'hidden lg:block'"
        >
            <Link :href="page.props.auth.user.super_admin ? '/platform' : '/dashboard'" class="ml-2"><ApplicationLogo /></Link>
            <section
                v-for="s in page.props.auth.user.super_admin ? [] : sections.slice(0, page.props.admin ? 5 : 4)"
                :key="s[0]"
            >
                <p
                    class="mb-1 ml-3 mt-6 text-[10px] font-bold uppercase tracking-[.16em] text-slate-400"
                >
                    {{ s[0] }}
                </p>
                <Link
                    v-for="[url, text, icon] in s.slice(1)"
                    :key="url"
                    :href="'/' + url"
                    class="flex items-center gap-3 rounded-lg px-3 py-2 font-medium"
                    :class="
                        path === url
                            ? 'bg-emerald-50 text-emerald-800'
                            : 'hover:bg-slate-50'
                    "
                    ><component :is="icon" :size="17" />{{ text }}</Link
                >
            </section>
            <Link
                class="alt mt-5 w-full"
                v-if="page.props.auth.user.super_admin"
                href="/platform"
                >Super Admin</Link
            >
            <div v-if="!page.props.auth.user.super_admin" class="mt-6 border-t pt-4">
                <p
                    class="text-xs font-semibold uppercase tracking-wider text-emerald-800"
                >
                    Free · {{ page.props.membership }}
                </p>
                <form v-if="page.props.spaces.length > 1" @submit.prevent>
                    <label
                        >Pindah workspace<select
                            @change="
                                router.post(
                                    '/workspaces/' +
                                        ($event.target as HTMLSelectElement)
                                            .value,
                                )
                            "
                        >
                            <option value="" selected disabled>
                                Pilih workspace
                            </option>
                            <option
                                v-for="s in page.props.spaces"
                                :value="s.id"
                            >
                                {{ s.name }} · #{{ s.id }}
                            </option>
                        </select></label
                    >
                </form>
            </div>
        </aside>
        <div class="min-w-0 flex-1" :class="{ 'lg:ml-60': !open }">
            <header class="line border-b bg-white px-5 py-4">
                <div class="flex items-center gap-4">
                    <button aria-label="Menu" @click="open = !open">
                        <Menu :size="20" /></button
                    ><span class="text-slate-400"
                        >{{ page.props.workspace }} /</span
                    >{{ title }}
                </div>
                <div class="flex items-center gap-4">
                    <span class="badge">{{
                        provider
                            ? "Pengiriman · " +
                              (provider === "linked"
                                  ? "Linked Devices"
                                  : "Meta Cloud API")
                            : "WhatsApp"
                    }}</span><Link href="/profile">{{
                        page.props.auth.user.name
                    }}</Link
                    ><Link
                        href="/logout"
                        method="post"
                        as="button"
                        aria-label="Keluar"
                        ><LogOut :size="17"
                    /></Link>
                </div>
            </header>
            <main class="mx-auto max-w-7xl space-y-5 p-4 md:p-8">
                <div class="line">
                    <h1>{{ title }}</h1>
                    <Link
                        v-if="
                            !page.props.auth.user.super_admin && path !== 'platform' &&
                            path !== 'compose' &&
                            path !== 'contacts'
                        "
                        href="/compose"
                        class="btn"
                        ><Plus :size="16" />Buat broadcast</Link
                    >
                </div>
                <div
                    v-if="loading"
                    class="h-2 animate-pulse rounded bg-emerald-200"
                />
                <p v-for="err in page.props.errors" class="error">{{ err }}</p>
                <slot name="header" /><slot />
            </main>
        </div>
    </div>
    <div
        v-if="toast"
        class="fixed bottom-5 right-5 z-50 rounded-xl bg-slate-900 p-4 text-white"
    >
        {{ toast }}
    </div>
</template>
