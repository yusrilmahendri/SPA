import test from "node:test";
import assert from "node:assert/strict";
import {
    targets,
    applyPermissions,
    toggleMatches,
    normalizeSearch,
    personalize,
    canSend,
} from "../../resources/js/Utils/broadcast.ts";
const contacts = [
    { id: 1, groups: [2, 3], phone: "+628123456789" },
    { id: 2, groups: [3], phone: "+628987654321" },
    { id: 3, groups: [] },
];
test("select all filtered contacts preserves other selections", () => {
    const selected = toggleMatches([3, 1], [1, 2]);
    assert.deepEqual(
        targets(contacts, { mode: "contacts", contacts: selected }),
        contacts,
    );
    assert.deepEqual(toggleMatches(selected, [1, 2]), [3]);
});
test("overlapping groups do not duplicate contacts", () => {
    assert.deepEqual(
        targets(contacts, { mode: "groups", groups: [2, 3] }),
        contacts.slice(0, 2),
    );
});
test("phone search accepts local format", () => {
    assert.equal(
        normalizeSearch("0812-3456 789"),
        normalizeSearch(contacts[0].phone),
    );
});
test("personalization preserves literal names and unassigned tags", () => {
    assert.equal(personalize("Hai {{ nama }} {{name}}", "A$&"), "Hai A$& A$&");
    assert.equal(personalize("{{nama}}"), "{{nama}}");
});
test("sending requires a connected account and provider-specific content", () => {
    const meta = { campaigns: true, provider: "meta" };
    assert.ok(canSend(meta, "connected", 2));
    assert.ok(!canSend(meta, "unknown", 2));
    assert.ok(!canSend(meta, "connected"));
    assert.ok(!canSend({ ...meta, provider: "linked" }, "connected", 2));
    const linked = { ...meta, provider: "linked" };
    assert.ok(canSend(linked, "connected", null, "Halo"));
    assert.ok(!canSend(linked, "connected", null, "   "));
    assert.ok(!canSend(linked, "disconnected", null, "Halo"));
    assert.ok(!canSend(undefined, "connected", 2));
});

test("consent refresh preserves choices and counts only matching broadcast permissions", () => {
    const people = contacts.map((c, i) => ({
        ...c,
        phone: "+62812345678" + i,
        reason: "Tanpa izin",
    }));
    const draft = {
        mode: "contacts",
        contacts: [1, 2, 3],
        message: "Halo {{nama}}",
    };
    const before = structuredClone(draft);
    const changed = applyPermissions(people, [
        { id: 1, phone: people[0].phone, reason: null },
        {
            id: 2,
            phone: people[1].phone,
            reason: "Tanpa izin",
            test_once: true,
        },
        { id: 3, phone: "+628000000000", reason: null },
    ]);
    assert.deepEqual(
        targets(changed, draft)
            .filter((c) => !c.reason)
            .map((c) => c.id),
        [1],
    );
    assert.equal(changed[1].test_once, true);
    assert.deepEqual(changed[0].groups, people[0].groups);
    assert.deepEqual(draft, before);
    assert.equal(people[0].reason, "Tanpa izin");
});
