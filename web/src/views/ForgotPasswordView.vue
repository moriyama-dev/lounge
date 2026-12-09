<template>
  <!-- パスワードを忘れた（developer だけ）。登録しているメールアドレスに再設定のリンクを送る（送信は毎分の処理で）。 -->
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4 py-10 relative">
    <div class="absolute top-5 right-5">
      <LangSwitch />
    </div>
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-6">
        <img src="/logo.png" alt="Takumi" class="h-14 w-14 object-contain mb-3" />
        <h1 class="font-serif text-2xl font-semibold text-ink text-center leading-tight">Takumi Web Services</h1>
        <div class="takumi-gold-rule mt-3"></div>
        <p class="mt-3 text-sm text-gray-500">{{ t("forgot.title") }}</p>
      </div>

      <div class="takumi-card p-7">
        <div v-if="sent" class="space-y-4 text-sm text-gray-600 leading-relaxed">
          <p>{{ t("forgot.sent") }}</p>
          <router-link to="/login" class="inline-block text-gold font-semibold hover:text-navy">{{ t("invite.goToLogin") }}</router-link>
        </div>

        <form v-else @submit.prevent="submit" class="space-y-5">
          <p class="text-sm text-gray-600 leading-relaxed">{{ t("forgot.lead") }}</p>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1.5" for="forgot-email">{{ t("login.email") }}</label>
            <input id="forgot-email" v-model="email" type="email" required autocomplete="email"
              class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <TurnstileWidget v-if="siteKey" ref="ts" :site-key="siteKey" @token="(v) => (token = v)" />
          <p v-if="error" class="text-red-500 text-sm">{{ error }}</p>
          <button type="submit" :disabled="busy || (siteKey && !token)" class="btn-takumi w-full py-2.5 font-medium disabled:opacity-50 cursor-pointer">
            {{ busy ? t("forgot.sending") : siteKey && !token ? t("login.help.checking") : t("forgot.send") }}
          </button>
          <p class="text-xs text-gray-500 leading-relaxed">
            {{ t("forgot.clientNote") }}
            <router-link to="/login?help=1" class="text-navy underline hover:text-gold">{{ t("forgot.clientLink") }}</router-link>
          </p>
          <router-link to="/login" class="block text-center text-xs text-gray-400 hover:text-navy">{{ t("forgot.back") }}</router-link>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import api from "../api"
import LangSwitch from "../components/LangSwitch.vue"
import TurnstileWidget from "../components/TurnstileWidget.vue"

const { t, locale } = useI18n()
const email = ref("")
const busy = ref(false)
const sent = ref(false)
const error = ref("")
// Cloudflare Turnstile（bot 避け）。鍵が無い環境では出さない。
const siteKey = ref(null)
const token = ref("")
const ts = ref(null)
onMounted(async () => {
  try {
    siteKey.value = (await api.get("/auth/methods")).data.turnstile_site_key || null
  } catch {}
})

async function submit() {
  error.value = ""
  busy.value = true
  try {
    await api.post("/auth/forgot-password", { email: email.value, locale: locale.value, turnstile: token.value })
    sent.value = true
  } catch (e) {
    error.value = e.response?.status === 429
      ? t("forgot.tooMany")
      : e.response?.data?.turnstile_failed ? t("login.help.checkFailed") : t("forgot.failed")
    ts.value?.reset()
  } finally {
    busy.value = false
  }
}
</script>
