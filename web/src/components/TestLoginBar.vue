<template>
  <!-- 確認用アカウントでログインしたタブだけ、画面の下に出し続ける（developer の画面と取り違えないように）。 -->
  <div v-if="auth.testingAs"
    class="fixed bottom-4 left-1/2 -translate-x-1/2 z-50 w-[calc(100%-2rem)] max-w-xl rounded-xl bg-sky-300 text-ink shadow-lg px-4 py-2.5 flex items-center justify-between gap-3 text-sm">
    <span class="min-w-0">🧪 {{ t("testLogin.banner", { name: auth.testingAs.name }) }}</span>
    <button type="button" @click="exit" :disabled="leaving"
      class="shrink-0 bg-ink text-white rounded-lg px-3 py-1.5 text-xs font-semibold cursor-pointer disabled:opacity-50">
      {{ t("testLogin.exit") }}
    </button>
  </div>
</template>

<script setup>
import { ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import { useAuthStore } from "../stores/auth"

const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()
const leaving = ref(false)

// ログアウトしてタブを閉じる。スクリプトで開いたタブでなければ閉じられないので、そのときは終了の画面を出す。
async function exit() {
  leaving.value = true
  try {
    await auth.endTestLogin()
    window.close()
    router.replace("/test-login")
  } finally {
    leaving.value = false
  }
}
</script>
