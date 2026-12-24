export type Permissions = {
    id: number;
    phone: string;
    can_record: boolean;
    can_record_test: boolean;
    test_once: boolean;
    test_allowed: boolean;
    reason: string | null;
};
export type Contact = Permissions & { name: string; groups: number[] };
export function applyPermissions(contacts: Contact[], updates: Permissions[]) {
    const changes = new Map(updates.map((item) => [item.id, item]));
    return contacts.map((contact) => {
        const update = changes.get(contact.id);
        return update?.phone === contact.phone
            ? { ...contact, ...update }
            : contact;
    });
}
export type Sender = {
    id: number;
    name: string;
    phone: string;
    provider: "linked" | "meta";
    connected: boolean;
    campaigns: boolean;
};
export type Target = {
    mode: "groups" | "contacts" | "numbers" | "all";
    contacts: number[];
    groups: number[];
    numbers?: string | null;
};
export function personalize(text: string, name?: string) {
    return text.replace(/\{\{\s*(nama|name)\s*\}\}/gi, (tag) => name ?? tag);
}
export function normalizeSearch(text: string) {
    return text
        .replace(/[()\s+-]/g, "")
        .replace(/^08/, "628")
        .toLowerCase();
}
export function targets(contacts: Contact[], target: Target) {
    if (target.mode === "all") return contacts;
    const ids = new Set(
        target.mode === "groups" ? target.groups : target.contacts,
    );
    if (target.mode === "numbers") {
        const phones = new Set(
            (target.numbers || "").split(/[,;\r\n]+/).map(normalizeSearch),
        );
        return contacts.filter((c) => phones.has(normalizeSearch(c.phone)));
    }
    return contacts.filter((c) =>
        target.mode === "groups"
            ? c.groups.some((id) => ids.has(id))
            : ids.has(c.id),
    );
}
export function toggleMatches(selected: number[], matched: number[]) {
    const ids = new Set(selected);
    const remove = matched.every((id) => ids.has(id));
    matched.forEach((id) => (remove ? ids.delete(id) : ids.add(id)));
    return [...ids];
}
export function canSend(
    sender: Sender | undefined,
    status: string,
    approvedId?: number | null,
    message?: string | null,
) {
    return (
        !!sender?.campaigns &&
        status === "connected" &&
        (sender.provider === "meta"
            ? !!approvedId
            : sender.provider === "linked" &&
              !approvedId &&
              !!message?.trim() &&
              [...message].length <= 4096)
    );
}
