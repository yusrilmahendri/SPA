<script setup lang="ts">
import Layout from "@/Layouts/AuthenticatedLayout.vue";
import Pager from "@/Components/Pager.vue";
import RemovalDialog from "@/Components/RemovalDialog.vue";
import { useSelection } from "@/Utils/selection";
import { Link, router } from "@inertiajs/vue3";
import { ref } from "vue";
import { Trash2, Copy } from "lucide-vue-next";
type Campaign = {
    id: number;
    title: string;
    status: string;
    delete_block: string | null;
    scheduled_at: string | null;
    recipients_count: number;
};
const p = defineProps<{
    items: {
        data: Campaign[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();
const dialog = ref<InstanceType<typeof RemovalDialog>>();
const { ids, eligible, all } = useSelection(() =>
    p.items.data.filter((b) => !b.delete_block).map((b) => b.id),
);
const q = ref(new URLSearchParams(location.search).get("q") || ""),
    path = location.pathname;
</script>
<template>
    <Layout>
        <RemovalDialog
            ref="dialog"
            resource="broadcasts"
            :items
            @removed="ids = []"
        />
        <div class="panel overflow-auto">
            <input
                v-model="q"
                placeholder="Cari judul lalu tekan Enter"
                @keyup.enter="router.get(path, { q })"
            />
            <div class="line my-3">
                <span class="text-xs" aria-live="polite"
                    >{{ ids.length }} terpilih di halaman ini</span
                >
                <button
                    class="danger"
                    :disabled="!ids.length"
                    @click="dialog?.show(ids)"
                >
                    <Trash2 :size="16" />Hapus Terpilih
                </button>
            </div>
            <table>
                <thead>
                    <tr>
                        <th>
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
                        <th>Judul</th>
                        <th>Status</th>
                        <th>Penerima</th>
                        <th>Jadwal WIB</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="b in items.data" :key="b.id">
                        <td>
                            <input
                                type="checkbox"
                                :aria-label="'Pilih ' + b.title"
                                :disabled="!!b.delete_block"
                                :value="b.id"
                                v-model="ids"
                            />
                        </td>
                        <td>
                            <Link
                                class="font-semibold text-emerald-700"
                                :href="
                                    (b.status === 'draft'
                                        ? '/compose/'
                                        : '/logs/') + b.id
                                "
                                >{{ b.title }}</Link
                            >
                        </td>
                        <td>
                            <span class="badge">{{ b.status }}</span>
                        </td>
                        <td>{{ b.recipients_count }}</td>
                        <td>
                            {{
                                b.scheduled_at
                                    ? new Date(b.scheduled_at).toLocaleString(
                                          "id",
                                          { timeZone: "Asia/Jakarta" },
                                      )
                                    : "—"
                            }}
                        </td>
                        <td>
                            <div class="flex items-center gap-3">
                                <Link
                                    class="inline-flex items-center gap-1"
                                    :href="'/compose/' + b.id + '?copy=1'"
                                    ><Copy :size="15" />Duplikat</Link
                                >
                                <button
                                    class="danger"
                                    :disabled="!!b.delete_block"
                                    @click="dialog?.show([b.id], b.title)"
                                >
                                    <Trash2 :size="15" />Hapus
                                </button>
                            </div>
                            <Link
                                v-if="b.delete_block"
                                :href="'/logs/' + b.id"
                                class="mt-1 block max-w-52 whitespace-normal text-xs text-slate-500 underline"
                                >{{ b.delete_block }}</Link
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
            <Pager :items />
        </div>
    </Layout>
</template>
