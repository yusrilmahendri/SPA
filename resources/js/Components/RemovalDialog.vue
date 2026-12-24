<script setup lang="ts">
import { ref, onUnmounted } from "vue";
import { router } from "@inertiajs/vue3";
import axios from "axios";
import { Archive, Trash2, LoaderCircle } from "lucide-vue-next";
import Modal from "@/Components/Modal.vue";
const props = defineProps<{
    resource: "broadcasts" | "logs" | "accounts" | "linked-devices";
    items?: {
        data: { id: number }[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
}>();
const emit = defineEmits<{
    removed: [ids: number[]];
    open: [value: boolean];
}>();
const targets = ref<number[]>([]),
    title = ref(""),
    busy = ref(false),
    toast = ref(""),
    error = ref("");
const archive = props.resource === "logs";
const account = ["accounts", "linked-devices"].includes(props.resource);
let timeout: number;
function show(ids: number[], label = "") {
    if (busy.value || !ids.length) return;
    targets.value = [...ids];
    title.value = label;
    error.value = "";
    toast.value = "";
    emit("open", true);
}
function close() {
    if (busy.value) return;
    targets.value = [];
    emit("open", false);
}
function notify(message: string, failed = false) {
    error.value = failed ? message : "";
    toast.value = message;
    clearTimeout(timeout);
    timeout = window.setTimeout(() => (toast.value = ""), 6000);
}
onUnmounted(() => clearTimeout(timeout));
async function submit() {
    if (busy.value || !targets.value.length) return;
    const ids = targets.value;
    const single = ids.length === 1;
    const url = "/" + props.resource + (single ? "/" + ids[0] : "");
    busy.value = true;
    try {
        const { data } = await axios.delete(url, {
            data: single ? undefined : { ids },
        });
        const page = props.items;
        const previous =
            page?.prev_page_url &&
            !page.next_page_url &&
            page.data.every((row) => ids.includes(row.id))
                ? page.prev_page_url
                : null;
        emit("removed", ids);
        notify(data.message);
        if (page) {
            router.get(
                previous || location.href,
                {},
                {
                    preserveScroll: true,
                    preserveState: true,
                    replace: true,
                    only: archive ? ["items", "counts", "campaign"] : ["items"],
                },
            );
        } else if (props.resource === "accounts")
            router.reload({ only: ["accounts"] });
    } catch (e) {
        const status = axios.isAxiosError(e) ? e.response?.status : null;
        notify(
            status === 403
                ? "Anda tidak memiliki akses untuk tindakan ini."
                : status === 404
                  ? "Data sudah berubah. Perbarui daftar."
                  : status === 422 && axios.isAxiosError(e)
                    ? e.response?.data.message
                    : "Tindakan belum terkonfirmasi. Periksa koneksi dan daftar data.",
            true,
        );
    } finally {
        busy.value = false;
        close();
    }
}
defineExpose({ show });
</script>
<template>
    <Modal
        :show="targets.length > 0"
        max-width="md"
        :closeable="!busy"
        @close="close"
    >
        <div class="panel space-y-4">
            <h2>
                {{
                    archive
                        ? "Arsipkan log pengiriman?"
                        : account
                          ? "Hapus akun dari Sapa?"
                          : "Hapus broadcast?"
                }}
            </h2>
            <p class="break-words font-semibold">
                {{
                    title ||
                    targets.length +
                        (archive ? " log terpilih" : " broadcast terpilih")
                }}
            </p>
            <p v-if="account">
                Koneksi Sapa akan diputus dan kredensial lokal dihapus. Akun
                WhatsApp di ponsel dan riwayat pengiriman tetap tersimpan.
            </p>
            <p v-else-if="archive">
                Log dipindahkan ke Arsip. ID pesan dan riwayat status tetap
                tersimpan.
            </p>
            <p v-else>
                Broadcast akan dihapus dari daftar Broadcast dan Riwayat. Log
                pengiriman tetap tersimpan.
            </p>
            <div class="flex justify-end gap-2">
                <button class="alt" :disabled="busy" @click="close">
                    Batal
                </button>
                <button
                    :class="archive ? 'btn' : 'danger'"
                    :disabled="busy"
                    @click="submit"
                >
                    <LoaderCircle
                        v-if="busy"
                        class="animate-spin"
                        :size="16"
                    /><Archive v-else-if="archive" :size="16" /><Trash2
                        v-else
                        :size="16"
                    />
                    {{
                        busy
                            ? "Memproses…"
                            : archive
                              ? "Arsipkan"
                              : account
                                ? "Hapus Akun"
                                : "Hapus"
                    }}
                </button>
            </div>
        </div>
    </Modal>
    <div
        v-if="toast"
        :role="error ? 'alert' : 'status'"
        class="fixed bottom-5 right-5 z-50 max-w-sm rounded-xl p-4 text-white shadow-lg"
        :class="error ? 'bg-rose-700' : 'bg-slate-900'"
    >
        {{ toast }}
    </div>
</template>
