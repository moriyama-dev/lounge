<template>
  <!-- 本人確認（ログインから 10 分を過ぎてから、パスキーの追加・削除などをしようとしたとき） -->
  <div class="text-sm bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 space-y-2">
    <template v-if="method === 'login'">
      <p class="text-amber-900">{{ t("reauth.loginLead") }}</p>
      <button type="button" @click="relogin"
        class="text-xs font-semibold bg-white border border-amber-300 text-amber-900 rounded-lg px-3 py-1.5 hover:bg-amber-100 cursor-pointer">
        {{ t("reauth.loginButton") }}
      </button>
    </template>
    <template v-else>
      <p class="text-amber-900">{{ t("reauth.lead") }}</p>
      <button type="button" @click="confirm" :disabled="busy"
        class="text-xs font-semibold bg-white border border-amber-300 text-amber-900 rounded-lg px-3 py-1.5 hover:bg-amber-100 disabled:opacity-50 cursor-pointer">
        🔑 {{ busy ? t("reauth.busy") : t("reauth.button") }}
      </button>
      <p v-if="failed" class="text-xs text-red-600">{{ t("reauth.failed") }}</p>
    </template>
  </div>
</template>

<script setup>
import { ref } from "vue"
import { useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useAuthStore } from "../stores/auth"
import { reauthenticate, wasCancelled } from "../services/passkey"

defineProps({ method: { type: String, default: "passkey" } })
const emit = defineEmits(["done"])
const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const busy = ref(false)
const failed = ref(false)

async function confirm() {
  failed.value = false
  busy.value = true
  try {
    await reauthenticate()
    emit("done")
  } catch (e) {
    if (!wasCancelled(e)) failed.value = true
  } finally {
    busy.value = false
  }
}

// パスキーが1つも無い人は、ログインし直してもらう（ログイン直後の 10 分は確認なしで追加できる）。
async function relogin() {
  await auth.logout()
  router.push("/login")
}
</script>
