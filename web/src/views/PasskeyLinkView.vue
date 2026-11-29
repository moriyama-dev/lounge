<template>
  <!-- パスキー追加リンク（復旧）。どの端末でも入れなくなった人が、既存のアカウントにパスキーを足す。 -->
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4 py-10 relative">
    <div class="absolute top-5 right-5">
      <LangSwitch />
    </div>
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-6">
        <img src="/logo.png" alt="Takumi" class="h-14 w-14 object-contain mb-3" />
        <h1 class="font-serif text-2xl font-semibold text-ink text-center leading-tight">Takumi Web Services</h1>
        <div class="takumi-gold-rule mt-3"></div>
      </div>

      <div class="takumi-card p-7">
        <div v-if="loading" class="text-center text-gray-400 py-8">{{ t("common.loading") }}</div>

        <div v-else-if="problem" class="text-center py-2">
          <div class="text-4xl mb-3">⚠️</div>
          <h2 class="text-lg font-bold text-gray-800 mb-2">{{ t(`passkeyLink.${problem}Title`) }}</h2>
          <p class="text-gray-500 text-sm leading-relaxed">{{ t(`passkeyLink.${problem}Body`) }}</p>
          <router-link v-if="problem === 'used'" to="/login" class="inline-block mt-5 text-sm text-gold font-semibold hover:text-navy">
            {{ t("invite.goToLogin") }}
          </router-link>
        </div>

        <div v-else>
          <p class="text-center text-gray-700 text-sm mb-1">{{ t("passkeyLink.lead", { name: account.name }) }}</p>
          <p class="text-center text-xs text-gray-400 mb-4">{{ account.email }}</p>
          <p class="text-center text-xs text-gray-500 mb-6 leading-relaxed">{{ t("passkeyLink.sub") }}</p>

          <div v-if="inApp" class="mb-5 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 space-y-2">
            <p>{{ t("passkeys.inApp", { app: inApp }) }}</p>
            <button type="button" @click="copyLink" class="text-xs font-semibold text-amber-900 underline cursor-pointer">
              {{ copied ? t("passkeys.copied") : t("passkeys.copyLink") }}
            </button>
          </div>

          <div v-if="!supported" class="text-sm text-gray-600 bg-gray-50 rounded-xl px-4 py-3 space-y-2">
            <p>{{ t("passkeys.unsupported") }}</p>
            <button type="button" @click="copyLink" class="text-xs font-semibold text-navy underline cursor-pointer">
              {{ copied ? t("passkeys.copied") : t("passkeys.copyLink") }}
            </button>
          </div>

          <div v-else class="space-y-4">
            <p v-if="error" class="text-red-500 text-sm">{{ error }}</p>
            <button type="button" @click="handleCreate" :disabled="submitting"
              class="btn-takumi w-full py-3 font-medium disabled:opacity-50 cursor-pointer">
              🔑 {{ submitting ? t("passkeyLink.creating") : t("passkeyLink.create") }}
            </button>
            <ul class="text-xs text-gray-500 space-y-1.5 list-disc pl-5 pt-1">
              <li>{{ t("passkeyLink.tipNotYou") }}</li>
              <li>{{ t("invite.tipNoPassword") }}</li>
            </ul>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useAuthStore } from "../stores/auth"
import api from "../api"
import LangSwitch from "../components/LangSwitch.vue"
import { passkeySupported, inAppBrowser, addPasskeyWithLink, wasCancelled, alreadyOnDevice } from "../services/passkey"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const supported = passkeySupported()
const inApp = inAppBrowser()
const loading = ref(true)
const problem = ref("")     // "invalid" | "used" | "expired"
const account = ref({ name: "", email: "" })
const error = ref("")
const submitting = ref(false)
const copied = ref(false)

function problemFor(status) {
  if (status === 409) return "used"
  if (status === 410) return "expired"
  return "invalid"
}

onMounted(async () => {
  try {
    const res = await api.get(`/passkey-links/${route.params.token}`)
    account.value = { name: res.data.name, email: res.data.email }
  } catch (e) {
    problem.value = problemFor(e.response?.status)
  } finally {
    loading.value = false
  }
})

async function handleCreate() {
  error.value = ""
  submitting.value = true
  try {
    const data = await addPasskeyWithLink(route.params.token)
    await auth.startSession(data)
    router.push(data.user.role === "developer" ? "/dashboard" : "/client/dashboard")
  } catch (e) {
    const status = e.response?.status
    if (wasCancelled(e)) {
      // 認証画面を閉じた・時間切れ。もう一度押せるようにする。
    } else if (alreadyOnDevice(e)) {
      error.value = t("passkeyLink.existsOnDevice")
    } else if (status === 409 || status === 410 || status === 404) {
      problem.value = problemFor(status)
    } else {
      error.value = t("passkeyLink.failed")
    }
  } finally {
    submitting.value = false
  }
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(window.location.href)
    copied.value = true
  } catch {}
}
</script>
