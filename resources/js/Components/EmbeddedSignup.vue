<script setup lang="ts">
import { onMounted, onUnmounted, ref } from "vue";
import { router } from "@inertiajs/vue3";
interface Signup {
    ready: boolean;
    appId: string;
    configId: string;
    version: string;
}
type SDK = {
    init: (options: object) => void;
    login: (
        cb: (res: { authResponse?: { code?: string } }) => void,
        options: object,
    ) => void;
};
const props = defineProps<{ signup: Signup }>();
const sdk = () => (window as Window & { FB?: SDK }).FB;
const loaded = ref(false),
    active = ref(false),
    error = ref("");
let code = "",
    waba = "",
    phone = "",
    timer = 0;
function stop(message = "") {
    clearTimeout(timer);
    error.value = message;
    active.value = false;
    code = waba = phone = "";
}
function finish() {
    if (!active.value || !code || !waba) return;
    const payload = { code, waba_id: waba, phone_number_id: phone || null };
    stop();
    router.post("/accounts/signup", payload, {
        onStart: () => (active.value = true),
        onFinish: () => stop(),
    });
}
function receive(event: MessageEvent) {
    if (
        !active.value ||
        ![
            "https://www.facebook.com",
            "https://web.facebook.com",
            "https://business.facebook.com",
        ].includes(event.origin)
    )
        return;
    let eventData;
    try {
        eventData =
            typeof event.data === "string"
                ? JSON.parse(event.data)
                : event.data;
    } catch {
        return;
    }
    if (eventData?.type !== "WA_EMBEDDED_SIGNUP") return;
    if (eventData.event !== "FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING") {
        if (["FINISH", "CANCEL", "ERROR"].includes(eventData.event))
            stop(
                "Onboarding belum selesai. Pilih nomor WhatsApp Business yang sudah digunakan di aplikasi.",
            );
        return;
    }
    waba = eventData.data?.waba_id;
    phone = eventData.data?.phone_number_id;
    finish();
}
function start() {
    active.value = true;
    error.value = "";
    timer = window.setTimeout(
        () => stop("Sesi Meta berakhir. Periksa status akun lalu coba lagi."),
        300000,
    );
    sdk()?.login(
        (res) => {
            if (!active.value) return;
            if (!res.authResponse?.code)
                return stop("Meta tidak memberikan kode akses.");
            code = res.authResponse.code;
            finish();
        },
        {
            config_id: props.signup.configId,
            response_type: "code",
            override_default_response_type: true,
            extras: {
                setup: {},
                featureType: "whatsapp_business_app_onboarding",
                sessionInfoVersion: "3",
            },
        },
    );
}
function init() {
    sdk()?.init({
        appId: props.signup.appId,
        version: props.signup.version,
        xfbml: false,
        autoLogAppEvents: false,
    });
    loaded.value = !!sdk();
}
onMounted(() => {
    if (!props.signup.ready) return;
    if (location.protocol !== "https:") {
        error.value = "Onboarding Meta memerlukan HTTPS.";
        return;
    }
    window.addEventListener("message", receive);
    if (sdk()) return init();
    const script = document.createElement("script");
    script.src = "https://connect.facebook.net/en_US/sdk.js";
    script.async = true;
    script.crossOrigin = "anonymous";
    script.onload = init;
    script.onerror = () => stop("SDK Meta tidak dapat dimuat.");
    document.head.appendChild(script);
});
onUnmounted(() => {
    window.removeEventListener("message", receive);
    stop();
});
</script>
<template>
    <section class="panel space-y-3">
        <h2>WhatsApp Business · Coexistence</h2>
        <p v-if="$page.props.provider === 'mock'">
            Mode simulasi aktif. Gunakan Sinkronisasi Kontak di halaman Kontak
            untuk mencoba data contoh. Tidak ada koneksi ke Meta.
        </p>
        <p v-else-if="!signup.ready">
            Lengkapi konfigurasi Embedded Signup dan webhook Meta di server.
        </p>
        <p v-else>
            Gunakan nomor WhatsApp Business di aplikasi Anda. Setelah
            verifikasi, Sapa akan meminta sinkronisasi kontak satu kali.
        </p>
        <button class="btn" :disabled="active || !loaded" @click="start">
            {{ active ? "Menunggu Meta…" : "Hubungkan WhatsApp" }}
        </button>
        <p v-if="error" class="error">{{ error }}</p>
    </section>
</template>
