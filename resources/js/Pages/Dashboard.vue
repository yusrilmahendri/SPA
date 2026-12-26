<script setup lang="ts">
import Layout from "@/Layouts/AuthenticatedLayout.vue";
import { Link } from "@inertiajs/vue3";
import { ref, onMounted, watch, onUnmounted } from "vue";
import Chart from "chart.js/auto";
const p = defineProps<{
    usage: Record<string, [number, number]>;
    stats: Record<string, string | number>;
    daily: Record<string, number>;
    recent: any[];
}>();
const labels: Record<string, string> = {
    workspaces: "Workspace dimiliki",
    accounts: "Akun WhatsApp",
    contacts: "Kontak",
    messages: "Pesan bulan ini (UTC)",
};
const span = ref("Harian"),
    canvas = ref<HTMLCanvasElement>();
let chart: Chart;
function draw() {
    const days =
        span.value === "Bulanan" ? 365 : span.value === "Mingguan" ? 84 : 14;
    const series: Record<string, number> = {};
    for (let i = days - 1; i >= 0; i--) {
        const d = new Date(Date.now() + 25200000 - i * 86400000),
            date = d.toISOString().slice(0, 10);
        if (span.value === "Mingguan")
            d.setUTCDate(d.getUTCDate() - ((d.getUTCDay() + 6) % 7));
        const key =
            span.value === "Bulanan"
                ? date.slice(0, 7)
                : d.toISOString().slice(5, 10);
        series[key] = (series[key] || 0) + Number(p.daily[date] || 0);
    }
    chart?.destroy();
    chart = new Chart(canvas.value!, {
        type: "bar",
        data: {
            labels: Object.keys(series),
            datasets: [
                {
                    label: "Terkirim",
                    data: Object.values(series),
                    backgroundColor: "#059669",
                    borderRadius: 6,
                    maxBarThickness: 32,
                },
            ],
        },
        options: {
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                x: { grid: { display: false } },
                y: { beginAtZero: true, ticks: { precision: 0 } },
            },
        },
    });
}
onMounted(draw);
watch(span, draw);
onUnmounted(() => chart?.destroy());
</script>
<template>
    <Layout
        ><section v-if="$page.url.startsWith('/dashboard')" class="panel">
            <div class="line">
                <h2 class="m-0">Paket Free</h2>
                <span class="text-xs text-slate-500"
                    >Pesan dihitung saat percobaan kirim pertama</span
                >
            </div>
            <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div v-for="([used, limit], key) in usage">
                    <div class="line text-xs">
                        <span>{{ labels[key] }}</span
                        ><b>{{ used }} / {{ limit }}</b>
                    </div>
                    <progress
                        class="mt-2 h-2 w-full accent-emerald-700"
                        :value="used"
                        :max="limit || 1"
                    />
                </div>
            </div>
        </section>
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <div
                v-for="(n, k, i) in stats"
                class="panel"
                :class="i === 0 ? '!bg-emerald-800 text-white' : ''"
            >
                <div class="mb-2 text-xs font-medium opacity-80">{{ k }}</div>
                <strong class="text-2xl">{{ n }}</strong>
            </div>
        </div>
        <div class="grid gap-4 xl:grid-cols-3">
            <div class="panel xl:col-span-2">
                <div class="line mb-4">
                    <h2>Tren pengiriman</h2>
                    <div>
                        <select v-model="span">
                            <option>Harian</option>
                            <option>Mingguan</option>
                            <option>Bulanan</option>
                        </select>
                    </div>
                </div>
                <div class="h-60"><canvas ref="canvas" /></div>
            </div>
            <div class="panel">
                <h2>Aktivitas terbaru</h2>
                <Link
                    v-for="b in recent"
                    :href="
                        (b.status === 'draft' ? '/compose/' : '/logs/') + b.id
                    "
                    class="line border-t py-3"
                    ><span class="truncate">{{ b.title }}</span
                    ><span class="badge">{{ b.status }}</span></Link
                >
                <p v-if="!recent.length">Belum ada broadcast.</p>
            </div>
        </div></Layout
    >
</template>
