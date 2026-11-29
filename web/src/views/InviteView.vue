<template>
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

        <!-- 使えない招待（存在しない・使用済み・期限切れ） -->
        <div v-else-if="problem" class="text-center py-2">
          <div class="text-4xl mb-3">⚠️</div>
          <h2 class="text-lg font-bold text-gray-800 mb-2">{{ t(`invite.${problem}Title`) }}</h2>
          <p class="text-gray-500 text-sm leading-relaxed">{{ t(`invite.${problem}Body`) }}</p>
          <router-link v-if="problem === 'used'" to="/login" class="inline-block mt-5 text-sm text-gold font-semibold hover:text-navy">
            {{ t("invite.goToLogin") }}
          </router-link>
        </div>

        <div v-else>
          <i18n-t keypath="invite.invitedTo" tag="p" scope="global" class="text-center text-gray-600 text-sm mb-2">
            <template #company><span class="font-semibold text-navy">{{ company }}</span></template>
          </i18n-t>
          <p class="text-center text-xs text-gray-500 mb-6 leading-relaxed">{{ t("invite.passkeyLead") }}</p>

          <!-- アプリ内ブラウザ（LINE・WhatsApp など）では失敗しやすいので、先に開き直してもらう -->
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

          <form v-else @submit.prevent="handleJoin" class="space-y-4">
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1.5">{{ t("invite.name") }}</label>
              <input v-model="form.name" type="text" required autocomplete="name"
                class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1.5">{{ t("invite.email") }}</label>
              <!-- 宛先を指定した招待は、そのメールでしか登録できない -->
              <input v-model="form.email" type="email" required autocomplete="email" :readonly="emailLocked"
                :class="emailLocked ? 'text-gray-500' : 'text-ink'"
                class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
            </div>
            <p v-if="error" class="text-red-500 text-sm">{{ error }}</p>
            <button type="submit" :disabled="submitting"
              class="btn-takumi w-full py-3 font-medium disabled:opacity-50 cursor-pointer">
              🔑 {{ submitting ? t("invite.creating") : t("invite.createJoin") }}
            </button>
            <ul class="text-xs text-gray-500 space-y-1.5 list-disc pl-5 pt-1">
              <li>{{ t("invite.tipPhone") }}</li>
              <li>{{ t("invite.tipNoPassword") }}</li>
            </ul>
          </form>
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
import { passkeySupported, inAppBrowser, joinWithPasskey, wasCancelled } from "../services/passkey"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const supported = passkeySupported()
const inApp = inAppBrowser()
const loading = ref(true)
const problem = ref("")     // "invalid" | "used" | "expired"
const company = ref("")
const emailLocked = ref(false)
const error = ref("")
const submitting = ref(false)
const copied = ref(false)
const form = ref({ name: "", email: "" })

function problemFor(status) {
  if (status === 409) return "used"
  if (status === 410) return "expired"
  return "invalid"
}

onMounted(async () => {
  try {
    const res = await api.get(`/invitations/${route.params.token}`)
    company.value = res.data.company.name
    if (res.data.email) {
      form.value.email = res.data.email
      emailLocked.value = true
    }
  } catch (e) {
    problem.value = problemFor(e.response?.status)
  } finally {
    loading.value = false
  }
})

async function handleJoin() {
  error.value = ""
  submitting.value = true
  try {
    const data = await joinWithPasskey(route.params.token, form.value.name.trim(), form.value.email.trim())
    await auth.startSession(data)
    router.push("/client/dashboard")
  } catch (e) {
    const status = e.response?.status
    if (wasCancelled(e)) {
      // 認証画面を閉じた・時間切れ。何も出さず、もう一度押せるようにする。
    } else if (status === 409 || status === 410 || status === 404) {
      problem.value = problemFor(status)
    } else if (status === 422) {
      // 検証の文言は英語で返るので、項目ごとに辞書の文に置き換える。
      const errors = e.response.data?.errors || {}
      error.value = errors.email ? t("invite.emailRejected")
        : errors.name ? t("invite.nameRequired")
        : e.response.data?.message?.includes("already registered") ? t("invite.emailRejected")
        : t("invite.passkeyFailed")
    } else {
      error.value = t("invite.registerFailed")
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
