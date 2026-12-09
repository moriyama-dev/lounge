<template>
  <!-- 確認用アカウントでのログイン。設定の画面のボタンが開いた新しいタブで、# のあとの券をログインに替える。 -->
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4 py-10">
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-6">
        <img src="/logo.png" alt="Takumi" class="h-14 w-14 object-contain mb-3" />
        <h1 class="font-serif text-2xl font-semibold text-ink text-center leading-tight">Takumi Web Services</h1>
        <div class="takumi-gold-rule mt-3"></div>
      </div>
      <div class="takumi-card p-7 text-center">
        <div v-if="state === 'loading'" class="text-gray-400 py-6">{{ t("testLogin.signingIn") }}</div>
        <template v-else>
          <div class="text-4xl mb-3">{{ state === 'failed' ? '⚠️' : '🧪' }}</div>
          <h2 class="text-lg font-bold text-gray-800 mb-2">{{ t(`testLogin.${state}Title`) }}</h2>
          <p class="text-gray-500 text-sm leading-relaxed">{{ t(`testLogin.${state}Body`) }}</p>
          <button type="button" @click="closeTab"
            class="mt-5 bg-indigo-600 text-white text-sm px-4 py-2 rounded-lg hover:bg-indigo-700 cursor-pointer">
            {{ t("testLogin.closeTab") }}
          </button>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import api, { saveViewAsSession } from "../api"
import { useAuthStore } from "../stores/auth"

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const state = ref("loading") // loading | failed | ended

onMounted(async () => {
  const ticket = window.location.hash.slice(1)
  // 券は 1 回きりだが、履歴やアドレスバーに残さない。
  if (ticket) history.replaceState(history.state, "", "/test-login")

  if (!ticket) {
    if (auth.testingAs) return router.replace("/client/dashboard")
    state.value = "ended"
    return
  }

  // 開いた元のタブの「この顧客として見る」がこのタブに写っていることがあるので消す。
  saveViewAsSession(null)
  try {
    const { data } = await api.post("/auth/test-login", { ticket })
    auth.startTestLogin(data)
    router.replace("/client/dashboard")
  } catch {
    state.value = "failed"
  }
})

function closeTab() {
  window.close()
}
</script>
