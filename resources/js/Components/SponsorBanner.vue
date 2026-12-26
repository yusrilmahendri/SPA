<script setup lang="ts">
import axios from "axios";
import { onUnmounted } from "vue";
const props = defineProps<{ banner: { name: string; nonce: string } }>();
const path = () => "/sponsor/" + props.banner.nonce + "/";
let observer: IntersectionObserver | undefined, timer: number | undefined;
function observe(event: Event) {
    const image = event.target as HTMLImageElement;
    if (!image.naturalWidth || !("IntersectionObserver" in window)) return;
    observer = new IntersectionObserver(
        ([entry]) => {
            window.clearTimeout(timer);
            if (entry.intersectionRatio >= 0.5 && !document.hidden)
                timer = window.setTimeout(() => {
                    if (document.hidden) return;
                    observer?.disconnect();
                    axios.post(path() + "impression").catch(() => {});
                }, 1000);
        },
        { threshold: 0.5 },
    );
    observer.observe(image);
}
async function open(event: MouseEvent) {
    if (!event.isTrusted) return;
    const { data } = await axios.post(path() + "click");
    if (new URL(data.destination).protocol === "https:")
        location.assign(data.destination);
}
onUnmounted(() => {
    observer?.disconnect();
    window.clearTimeout(timer);
});
</script>
<template>
    <button
        class="mt-8 block w-full rounded-xl border bg-white p-3 text-xs text-slate-500"
        @click="open"
    >
        Sponsor · {{ banner.name
        }}<img
            class="mx-auto mt-2 max-h-40"
            :src="path() + 'image'"
            :alt="banner.name"
            loading="lazy"
            @load="observe"
        />
    </button>
</template>
