<script setup lang="ts">
import Modal from "@/Components/Modal.vue";
import { computed, ref, watch } from "vue";
import type { Contact, Permissions } from "@/Utils/broadcast";
import axios from "axios";

const props = defineProps<{ recipients: Contact[]; busy: boolean }>();
const emit = defineEmits<{ saved: [updates: Permissions[]] }>();
const open = ref(false),
    saving = ref(false),
    error = ref("");
const candidates = ref<Contact[]>([]),
    ids = ref<number[]>([]);
const scope = ref(""),
    source = ref(""),
    date = ref(""),
    confirmed = ref(false);
const chosen = computed(() =>
    candidates.value.filter((c) => ids.value.includes(c.id)),
);
const onlyBroadcast = computed(() =>
    chosen.value.some((c) => !c.can_record_test),
);
watch([ids, scope, date, source], () => {
    confirmed.value = false;
    if (onlyBroadcast.value && scope.value === "test_once") scope.value = "";
});
function show(contact?: Contact) {
    candidates.value = contact
        ? [contact]
        : props.recipients.filter((c) => c.can_record);
    ids.value = contact ? [contact.id] : [];
    scope.value = source.value = date.value = error.value = "";
    confirmed.value = false;
    open.value = true;
}
defineExpose({ show });
async function save() {
    if (
        saving.value ||
        props.busy ||
        !confirmed.value ||
        !chosen.value.length ||
        !source.value.trim() ||
        !scope.value ||
        !date.value
    )
        return;
    saving.value = true;
    error.value = "";
    try {
        const { data } = await axios.post<{ contacts: Permissions[] }>(
            "/compose/consents",
            {
                contacts: chosen.value.map(({ id, phone }) => ({ id, phone })),
                scope: scope.value,
                source: source.value.trim(),
                consent_at: new Date(date.value).toISOString(),
                confirmed: confirmed.value,
            },
        );
        open.value = false;
        emit("saved", data.contacts);
    } catch (e) {
        error.value =
            (axios.isAxiosError(e) && e.response?.data?.message) ||
            "Penyimpanan belum terkonfirmasi. Periksa izin sebelum mencoba lagi.";
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Modal :show="open" :closeable="!saving" @close="open = false">
        <form class="panel space-y-4" @submit.prevent="save">
            <h2>Catat Izin</h2>
            <fieldset :disabled="saving" class="space-y-4">
                <p class="text-sm">
                    Pilih hanya penerima yang menyetujui cakupan yang sama dari
                    sumber dan waktu yang sama.
                </p>
                <div
                    class="max-h-44 divide-y overflow-auto rounded-lg border px-3"
                >
                    <label
                        v-for="c in candidates"
                        :key="c.id"
                        class="flex items-center gap-3 py-3"
                    >
                        <input
                            type="checkbox"
                            v-model="ids"
                            :value="c.id"
                            :disabled="ids.length >= 100 && !ids.includes(c.id)"
                        />
                        <span
                            >{{ c.name }} · {{ c.phone }}
                            <span v-if="c.test_once"
                                >· Izin uji aktif</span
                            ></span
                        >
                    </label>
                </div>
                <p class="text-xs">
                    {{ ids.length }} dipilih · Maksimal 100 kontak per
                    pencatatan
                </p>
                <label
                    >Cakupan izin<select required v-model="scope">
                        <option disabled value="">
                            Pilih sesuai persetujuan
                        </option>
                        <option value="test_once" :disabled="onlyBroadcast">
                            Satu kali · Kirim Uji Linked Devices
                        </option>
                        <option value="broadcast">Broadcast dan uji</option>
                    </select></label
                >
                <p
                    v-if="scope === 'test_once'"
                    class="rounded-lg bg-amber-50 p-3 text-xs"
                >
                    Setiap nomor hanya boleh menerima satu pesan melalui Kirim
                    Uji. Izin ini tidak menambah jumlah penerima broadcast.
                </p>
                <label
                    >Sumber atau bukti persetujuan<input
                        required
                        maxlength="200"
                        v-model="source"
                        placeholder="Contoh: formulir pendaftaran acara"
                /></label>
                <label
                    >Waktu persetujuan (waktu lokal perangkat)<input
                        type="datetime-local"
                        v-model="date"
                        required
                /></label>
                <label class="flex items-start gap-2"
                    ><input
                        type="checkbox"
                        required
                        v-model="confirmed"
                        :disabled="!ids.length || !scope"
                    />Saya memastikan setiap penerima yang dicentang telah
                    menyetujui cakupan ini.</label
                >
            </fieldset>
            <p v-if="error" role="alert" class="error">{{ error }}</p>
            <div class="line">
                <button
                    type="button"
                    class="alt"
                    :disabled="saving"
                    @click="open = false"
                >
                    Batal
                </button>
                <button
                    class="btn"
                    :disabled="
                        busy ||
                        saving ||
                        !confirmed ||
                        !ids.length ||
                        !source.trim() ||
                        !date ||
                        !scope
                    "
                >
                    {{
                        saving
                            ? "Menyimpan…"
                            : "Simpan izin (" + ids.length + ")"
                    }}
                </button>
            </div>
        </form>
    </Modal>
</template>
