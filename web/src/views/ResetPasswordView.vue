<template>
  <!-- パスワードの再設定（developer）。「パスワードを忘れた」で届いたリンクから開く。 -->
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4 py-10 relative">
    <div class="absolute top-5 right-5">
      <LangSwitch />
    </div>
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-6">
        <img src="/logo.png" alt="Takumi" class="h-14 w-14 object-contain mb-3" />
        <h1 class="font-serif text-2xl font-semibold text-ink text-center leading-tight">Takumi Web Services</h1>
        <div class="takumi-gold-rule mt-3"></div>
        <p class="mt-3 text-sm text-gray-500">{{ t("reset.title") }}</p>
      </div>

      <div class="takumi-card p-7">
        <div v-if="done" class="space-y-4 text-sm text-gray-600 leading-relaxed">
          <p>{{ t("reset.done") }}</p>
          <router-link to="/login" class="inline-block text-gold font-semibold hover:text-navy">{{ t("invite.goToLogin") }}</router-link>
        </div>

        <div v-else-if="invalid" class="space-y-4 text-sm text-gray-600 leading-relaxed">
          <p>{{ t("reset.invalid") }}</p>
          <router-link to="/forgot-password" class="inline-block text-gold font-semibold hover:text-navy">{{ t("reset.again") }}</router-link>
        </div>

        <form v-else @submit.prevent="submit" class="space-y-5">
          <p class="text-xs text-gray-400 break-all">{{ email }}</p>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1.5" for="pw-new">{{ t("account.password.new") }}</label>
            <input id="pw-new" v-model="password" type="password" required minlength="12" autocomplete="new-password"
              class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1.5" for="pw-confirm">{{ t("account.password.confirm") }}</label>
            <input id="pw-confirm" v-model="confirmation" type="password" required minlength="12" autocomplete="new-password"
              class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <p class="text-xs text-gray-500">{{ t("account.password.rule") }}</p>
          <p v-if="error" class="text-red-500 text-sm">{{ error }}</p>
          <button type="submit" :disabled="busy" class="btn-takumi w-full py-2.5 font-medium disabled:opacity-50 cursor-pointer">
            {{ busy ? t("account.password.saving") : t("reset.save") }}
          </button>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import api from "../api"
import LangSwitch from "../components/LangSwitch.vue"

const { t, locale } = useI18n()
const route = useRoute()
const email = String(route.query.email || "")
const password = ref("")
const confirmation = ref("")
const busy = ref(false)
const done = ref(false)
const invalid = ref(false)
const error = ref("")

async function submit() {
  error.value = ""
  if (password.value !== confirmation.value) {
    error.value = t("account.password.mismatch")
    return
  }
  busy.value = true
  try {
    await api.post("/auth/reset-password", {
      token: route.params.token, email,
      password: password.value, password_confirmation: confirmation.value, locale: locale.value,
    })
    done.value = true
  } catch (e) {
    const res = e.response
    if (res?.data?.invalid_link) invalid.value = true
    else if (res?.status === 422) error.value = t("account.password.weak")
    else if (res?.status === 429) error.value = t("forgot.tooMany")
    else error.value = t("reset.failed")
  } finally {
    busy.value = false
  }
}
</script>
