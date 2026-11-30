<template>
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4 relative">
    <div class="absolute top-5 right-5">
      <LangSwitch />
    </div>
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-7">
        <img src="/logo.png" alt="Takumi" class="h-16 w-16 object-contain mb-4" />
        <h1 class="font-serif text-3xl font-semibold text-ink text-center leading-tight">Takumi Web Services</h1>
        <div class="takumi-gold-rule mt-3"></div>
        <p class="text-sm text-gray-500 mt-3">{{ t("login.subtitle") }}</p>
      </div>
      <div class="takumi-card p-8">
        <!-- アプリ内ブラウザ（LINE・WhatsApp など）ではパスキーが失敗しやすいので、開き直してもらう -->
        <div v-if="inApp" class="mb-5 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 space-y-2">
          <p>{{ t("passkeys.inApp", { app: inApp }) }}</p>
          <button type="button" @click="copyLink" class="text-xs font-semibold text-amber-900 underline cursor-pointer">
            {{ copied ? t("passkeys.copied") : t("passkeys.copyLink") }}
          </button>
        </div>

        <!-- パスキー（顔・指紋など）。生体認証はタップで始める（自動では始めない） -->
        <template v-if="canUsePasskey">
          <button type="button" @click="handlePasskey" :disabled="passkeyBusy || loading"
            class="btn-takumi w-full py-3 font-medium disabled:opacity-50 cursor-pointer">
            🔑 {{ passkeyBusy ? t("login.passkeyBusy") : t("login.passkeyButton") }}
          </button>
          <p class="text-xs text-gray-500 mt-2 leading-relaxed">{{ t("login.passkeyHint") }}</p>
          <p v-if="passkeyError" class="text-red-500 text-sm mt-2">{{ passkeyError }}</p>
          <template v-if="showPassword">
            <div class="flex items-center gap-3 my-6 text-xs text-gray-400">
              <span class="flex-1 border-t border-mist"></span>{{ t("login.or") }}<span class="flex-1 border-t border-mist"></span>
            </div>
            <p class="text-sm font-medium text-gray-700 mb-3">{{ t("login.passwordHeading") }}</p>
          </template>
          <!-- client はパスキーだけ。パスワードは developer 用なので畳んでおく（メールアドレスを入力させない） -->
          <div v-else class="mt-6 text-center">
            <button type="button" @click="passwordOpen = true"
              class="text-xs text-gray-400 hover:text-navy underline cursor-pointer">{{ t("login.passwordAdminToggle") }}</button>
          </div>
        </template>

        <form v-if="showPassword || !canUsePasskey" @submit.prevent="handleLogin" class="space-y-5">
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1.5">{{ t("login.email") }}</label>
            <input v-model="email" type="email" required
              class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1.5">{{ t("login.password") }}</label>
            <input v-model="password" type="password" required
              class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <p v-if="error" class="text-red-500 text-sm">{{ error }}</p>
          <button type="submit" :disabled="loading"
            class="btn-takumi w-full py-2.5 font-medium disabled:opacity-50">
            {{ loading ? t("login.signingIn") : t("login.signIn") }}
          </button>
        </form>
      </div>

      <!-- 採用担当・見学者向けの公開デモアカウント（デモサイトのみ表示） -->
      <div v-if="isDemo" class="takumi-card p-5 mt-5">
        <p class="text-sm font-semibold text-ink">{{ t("login.demo.heading") }}</p>
        <p class="text-xs text-gray-500 mt-1 mb-3">{{ t("login.demo.lead") }}</p>
        <div class="space-y-2">
          <div v-for="acc in demoAccounts" :key="acc.role"
            class="flex items-center justify-between gap-3 bg-sand border border-mist rounded-xl px-3 py-2">
            <div class="min-w-0">
              <div class="text-xs font-medium text-navy">{{ t(acc.labelKey) }}</div>
              <div class="text-xs text-gray-500 truncate">{{ acc.email }} / {{ acc.password }}</div>
            </div>
            <button type="button" @click="useDemo(acc)"
              class="shrink-0 text-xs font-semibold text-gold hover:text-navy transition whitespace-nowrap">
              {{ t("login.demo.fill") }}
            </button>
          </div>
        </div>
      </div>
      <!-- スマホにアプリとして追加（ログイン前から案内する） -->
      <InstallAppCard />
    </div>
  </div>
</template>

<script setup>
import InstallAppCard from "../components/InstallAppCard.vue"
import { ref, computed, onMounted } from "vue"
import api from "../api"
import { useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useAuthStore } from "../stores/auth"
import LangSwitch from "../components/LangSwitch.vue"
import { DEMO_ACCOUNTS, IS_DEMO } from "../demo"
import { passkeySupported, inAppBrowser, wasCancelled } from "../services/passkey"

const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()
const email = ref("")
const password = ref("")
const error = ref("")
const loading = ref(false)
const demoAccounts = DEMO_ACCOUNTS
const isDemo = IS_DEMO
const canUsePasskey = passkeySupported()
const inApp = inAppBrowser()
const passkeyBusy = ref(false)
const passkeyError = ref("")
const copied = ref(false)

// client がパスワードで入れるか（移行期間の本番とデモだけ true）。入れないなら、パスワードの欄は
// developer 用として畳む。分かるまでは畳んでおく（切り替え後に一瞬出て消えるのを避ける）。
const clientPassword = ref(false)
const passwordOpen = ref(false)
const showPassword = computed(() => isDemo || clientPassword.value || passwordOpen.value)
onMounted(async () => {
  if (isDemo) return
  try {
    const { data } = await api.get("/auth/methods")
    clientPassword.value = !!data.client_password
  } catch {}
})

function home() {
  return auth.isDeveloper ? "/dashboard" : "/client/dashboard"
}

async function handlePasskey() {
  passkeyError.value = ""
  error.value = ""
  passkeyBusy.value = true
  try {
    await auth.loginWithPasskey()
    router.push(home())
  } catch (e) {
    if (!wasCancelled(e)) passkeyError.value = t("login.passkeyFailed")
  } finally {
    passkeyBusy.value = false
  }
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(window.location.href)
    copied.value = true
  } catch {}
}

// パスワードで入った人に、この端末へのパスキー登録を一度だけ案内する。
// デモ（採用担当向け）は対象外。
async function shouldSuggestPasskey() {
  if (!canUsePasskey || isDemo) return false
  await auth.fetchUser()
  return auth.user && auth.user.has_passkey === false
}

function useDemo(acc) {
  email.value = acc.email
  password.value = acc.password
}

async function handleLogin() {
  error.value = ""
  loading.value = true
  try {
    await auth.login(email.value, password.value)
    router.push(await shouldSuggestPasskey() ? "/settings/passkeys?welcome=1" : home())
  } catch (e) {
    error.value = e.response?.status === 429
      ? t("login.locked")
      : e.response?.data?.passkey_required
        ? t("login.passkeyRequired")
        : e.response?.data?.message || t("login.failed")
  } finally {
    loading.value = false
  }
}
</script>
