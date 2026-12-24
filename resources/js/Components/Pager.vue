<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
defineProps<{ items: any; preserve?: boolean }>();
</script>
<template>
    <div class="line pt-4 text-xs">
        <span>{{
            items.total
                ? items.from + "–" + items.to + " dari " + items.total
                : "Belum ada data"
        }}</span>
        <div class="flex gap-2">
            <Link
                class="alt"
                v-if="items.prev_page_url"
                :preserve-state="preserve"
                :href="items.prev_page_url"
                >← Kembali</Link
            ><Link
                class="alt"
                v-if="items.next_page_url"
                :preserve-state="preserve"
                :href="items.next_page_url"
                >Berikutnya →</Link
            >
        </div>
    </div>
</template>
