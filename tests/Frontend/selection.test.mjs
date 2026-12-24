import test from "node:test";
import assert from "node:assert/strict";
import { nextTick, ref } from "vue";
import { useSelection } from "../../resources/js/Utils/selection.ts";

test("select all only includes eligible rows on the current page", async () => {
    const rows = ref([{ id: 1 }, { id: 2, blocked: true }, { id: 3 }]);
    const { ids, all } = useSelection(() =>
        rows.value.filter((row) => !row.blocked).map((row) => row.id),
    );
    assert.equal(all.value, false);
    all.value = true;
    assert.deepEqual(ids.value, [1, 3]);
    rows.value[0].blocked = true;
    await nextTick();
    assert.deepEqual(ids.value, [3]);
    rows.value = [{ id: 4 }];
    await nextTick();
    assert.deepEqual(ids.value, []);
    assert.equal(all.value, false);
    all.value = true;
    all.value = false;
    assert.deepEqual(ids.value, []);
});
