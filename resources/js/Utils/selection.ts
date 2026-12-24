import { computed, ref, watch } from "vue";

// Limit selection to actionable rows on the displayed page, including after polling.
export function useSelection(available: () => number[]) {
    const ids = ref<number[]>([]);
    const eligible = computed(available);
    watch(eligible, (rows) => {
        ids.value = ids.value.filter((id) => rows.includes(id));
    });
    const all = computed({
        get: () =>
            eligible.value.length > 0 &&
            eligible.value.every((id) => ids.value.includes(id)),
        set: (value: boolean) => {
            ids.value = value ? [...eligible.value] : [];
        },
    });
    return { ids, eligible, all };
}
