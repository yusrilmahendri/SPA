<script setup lang="ts">
import Layout from "@/Layouts/AuthenticatedLayout.vue";
defineProps<{ templates: any[] }>();
</script>
<template>
    <Layout
        ><div class="grid gap-4 md:grid-cols-2">
            <section class="panel" v-for="t in templates">
                <h2>{{ t.name }} · {{ t.language }}</h2>
                <span class="badge">{{ t.status }}</span> {{ t.category }} ·
                {{ t.whatsapp_account.name }}
                <p class="mt-3 whitespace-pre-wrap" v-for="c in t.components">
                    {{
                        c.text ||
                        c.format ||
                        c.buttons?.map((b: any) => b.text).join(" · ")
                    }}
                </p>
            </section>
        </div>
        <p v-if="!templates.length">
            Belum ada template. Sinkronkan dari Akun WhatsApp.
        </p></Layout
    >
</template>
