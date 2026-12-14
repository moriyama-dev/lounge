<template>
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4 relative">
    <div v-if="!pcOffer" class="absolute top-5 right-5">
      <LangSwitch />
    </div>
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-7">
        <img src="/logo.png" alt="Takumi" class="h-16 w-16 object-contain mb-4" />
        <h1 class="font-serif text-3xl font-semibold text-ink text-center leading-tight">Takumi Web Services</h1>
        <div class="takumi-gold-rule mt-3"></div>
        <p v-if="!pcOffer" class="text-sm text-gray-500 mt-3">{{ t("login.subtitle") }}</p>
        <!-- SNS Service の入口から来た人に、ログインのあとどうなるかを先に知らせる -->
        <p v-if="toSnsService && !pcOffer" class="text-sm text-navy bg-sand border border-mist rounded-xl px-4 py-2.5 mt-3 text-center leading-relaxed">
          {{ t("login.snsServiceNext") }}
        </p>
      </div>
      <!-- スマホの QR でパソコンにログインした直後。共用 PC なら断れるようにする -->
      <div v-if="pcOffer" class="takumi-card p-8 space-y-4">
        <h2 class="font-semibold text-ink text-lg">{{ t("login.offerPc.title") }}</h2>
        <p class="text-sm text-gray-600 leading-relaxed">{{ t("login.offerPc.lead") }}</p>
        <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 leading-relaxed">
          {{ t("login.offerPc.shared") }}
        </p>
        <p v-if="pcOfferMessage" :class="pcOfferFailed ? 'text-red-500' : 'text-green-700'" class="text-sm">{{ pcOfferMessage }}</p>
        <div class="flex flex-col gap-2">
          <button type="button" @click="registerThisComputer" :disabled="pcOfferBusy || pcOfferDone"
            class="btn-takumi w-full py-3 font-medium disabled:opacity-50 cursor-pointer">
            🔑 {{ pcOfferBusy ? t("login.offerPc.registering") : t("login.offerPc.register") }}
          </button>
          <button type="button" @click="declineThisComputer" :disabled="pcOfferBusy || pcOfferDone"
            class="w-full py-2.5 text-sm text-gray-600 hover:text-navy border border-mist rounded-xl disabled:opacity-50 cursor-pointer">
            {{ t("login.offerPc.decline") }}
          </button>
        </div>
        <p class="text-xs text-gray-500 leading-relaxed">{{ t("login.offerPc.declineHint") }}</p>
      </div>
      <div v-else class="takumi-card p-8">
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
        </template>

        <!-- パスキーが使えないブラウザで、client はパスワードでも入れないとき。
             パスワードの欄を見せても顧客は入れないので、開き直してもらう案内だけを出す -->
        <p v-if="noPasskeyNotice" class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 leading-relaxed">
          {{ t("login.noPasskey") }}
        </p>

        <!-- ログインできないとき（顧客向け）。登録済みのアドレスなら developer に知らせる。
             応答は登録の有無に関係なく同じ（CLAUDE.md §22） -->
        <div :class="canUsePasskey || noPasskeyNotice ? 'mt-5' : 'mb-6'">
          <button type="button" @click="helpOpen = !helpOpen" :aria-expanded="helpOpen" aria-controls="login-help"
            class="text-sm text-navy hover:text-gold underline underline-offset-4 cursor-pointer">
            {{ t("login.help.toggle") }} <span aria-hidden="true">{{ helpOpen ? "▴" : "▾" }}</span>
          </button>
          <div v-if="helpOpen" id="login-help" class="mt-3 bg-sand border border-mist rounded-xl p-4 space-y-3 text-sm text-gray-700 leading-relaxed">
            <!-- QR の案内は「パスキーでログイン」のボタンがあるときだけ（無いのに「押すと」と書かない） -->
            <p v-if="canUsePasskey"><span class="font-semibold text-ink">{{ t("login.help.pcTitle") }}</span><br />{{ t("login.help.pcBody") }}</p>
            <p><span class="font-semibold text-ink">{{ t("login.help.deviceTitle") }}</span><br />{{ t("login.help.deviceBody") }}</p>
            <p v-if="helpSent" class="text-green-800 bg-green-50 border border-green-200 rounded-xl px-3 py-2.5">{{ t("login.help.sent") }}</p>
            <form v-else @submit.prevent="sendHelp" class="space-y-3">
              <div>
                <label for="help-email" class="block text-xs font-medium text-gray-700 mb-1">{{ t("login.help.email") }}</label>
                <input id="help-email" v-model="helpEmail" type="email" required autocomplete="email"
                  class="w-full bg-white border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
              </div>
              <TurnstileWidget v-if="turnstileSiteKey" ref="helpTurnstile" :site-key="turnstileSiteKey" @token="(v) => (helpToken = v)" />
              <p v-if="helpError" class="text-red-500 text-sm">{{ helpError }}</p>
              <button type="submit" :disabled="helpBusy || (turnstileSiteKey && !helpToken)"
                class="btn-takumi w-full py-2.5 font-medium disabled:opacity-50 cursor-pointer">
                {{ helpBusy ? t("login.help.sending") : turnstileSiteKey && !helpToken ? t("login.help.checking") : t("login.help.send") }}
              </button>
            </form>
            <!-- アドレスが分からない・メールが届かないときの連絡先。登録の有無に関係なく常に同じ文を出す -->
            <p class="text-xs text-gray-500">{{ t("login.help.noEmail") }}</p>
          </div>
        </div>

        <!-- パスワード。最初から開いておくのは、パスワードで入る人が顧客にもいるときだけ
             （デモ＝採用担当向け／パスキーが使えないブラウザで、client もパスワードで入れる移行期間）。
             それ以外は一番下の目立たない見出しの下に畳む（developer 用。押すたびに開閉する） -->
        <template v-if="passwordAlwaysOpen">
          <div v-if="canUsePasskey" class="flex items-center gap-3 my-6 text-xs text-gray-400">
            <span class="flex-1 border-t border-mist"></span>{{ t("login.or") }}<span class="flex-1 border-t border-mist"></span>
          </div>
          <p class="text-sm font-medium text-gray-700 mb-3">{{ t("login.passwordHeading") }}</p>
        </template>
        <div v-else-if="passwordToggleReady" class="mt-8 pt-4 border-t border-mist/70 text-center">
          <button type="button" @click="togglePassword" :aria-expanded="passwordOpen" aria-controls="login-password-form"
            class="text-xs text-gray-400 hover:text-navy underline cursor-pointer">
            {{ clientPassword ? t("login.passwordToggle") : t("login.passwordAdminToggle") }}
            <span aria-hidden="true">{{ passwordOpen ? "▴" : "▾" }}</span>
          </button>
        </div>

        <form v-if="showPassword" id="login-password-form" @submit.prevent="handleLogin" class="space-y-5"
          :class="passwordAlwaysOpen ? '' : 'mt-5'">
          <div>
            <label for="login-email" class="block text-sm font-medium text-gray-700 mb-1.5">{{ t("login.email") }}</label>
            <input id="login-email" ref="emailInput" v-model="email" type="email" required autocomplete="username"
              class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <div>
            <label for="login-password" class="block text-sm font-medium text-gray-700 mb-1.5">{{ t("login.password") }}</label>
            <input id="login-password" v-model="password" type="password" required autocomplete="current-password"
              class="w-full bg-sand border border-mist rounded-xl px-4 py-2.5 text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <p v-if="error" class="text-red-500 text-sm">{{ error }}</p>
          <button type="submit" :disabled="loading"
            class="btn-takumi w-full py-2.5 font-medium disabled:opacity-50">
            {{ loading ? t("login.signingIn") : t("login.signIn") }}
          </button>
          <router-link v-if="!isDemo" to="/forgot-password"
            class="block text-center text-xs text-gray-400 hover:text-navy underline">{{ t("login.forgot") }}</router-link>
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
      <InstallAppCard v-if="!pcOffer" />
    </div>
  </div>
</template>

<script setup>
import InstallAppCard from "../components/InstallAppCard.vue"
import { ref, computed, onMounted, nextTick } from "vue"
import api from "../api"
import { useRouter, useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import { useAuthStore } from "../stores/auth"
import LangSwitch from "../components/LangSwitch.vue"
import TurnstileWidget from "../components/TurnstileWidget.vue"
import { DEMO_ACCOUNTS, IS_DEMO } from "../demo"
import {
  passkeySupported, inAppBrowser, wasCancelled, alreadyOnDevice,
  registerPasskey, shouldOfferThisComputer, declinePcOffer,
} from "../services/passkey"

const { t, locale } = useI18n()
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

// パスワードの欄を最初から開いておくのは、顧客にもパスワードで入る人がいるときだけ:
// デモ（採用担当向け）と、パスキーが使えないブラウザで client もパスワードで入れる移行期間
// （本番の CLIENT_PASSWORD_LOGIN=true）。それ以外は一番下の見出しで開閉する。見出しの文言は、
// 移行期間は client 向け、止めた後は「管理者用」。
// client のパスワードを止めた後は、パスキーが使えないブラウザでも畳んでおく。開いていると顧客が
// メールアドレスとパスワードを入れてしまい、入れないうえに、無いボタンを案内されていた（2026-12-13）。
const clientPassword = ref(false)
const methodsLoaded = ref(false)
const passwordOpen = ref(false)
const emailInput = ref(null)
const passwordAlwaysOpen = computed(() => isDemo || (!canUsePasskey && clientPassword.value))
const showPassword = computed(() => passwordAlwaysOpen.value || passwordOpen.value)
// パスキーが使えないブラウザでは、/auth/methods の答えで開く・畳むが決まる。届くまでは出さない（ちらつき避け）。
const passwordToggleReady = computed(() => canUsePasskey || methodsLoaded.value)
// アプリ内ブラウザには、開き直す案内が別に出る（inApp）ので重ねない。
const noPasskeyNotice = computed(() =>
  !canUsePasskey && !isDemo && !inApp && methodsLoaded.value && !clientPassword.value)
const turnstileSiteKey = ref(null)
onMounted(async () => {
  try {
    const { data } = await api.get("/auth/methods")
    clientPassword.value = !!data.client_password
    turnstileSiteKey.value = data.turnstile_site_key || null
  } catch {}
  methodsLoaded.value = true
})

async function togglePassword() {
  passwordOpen.value = !passwordOpen.value
  if (!passwordOpen.value) return
  await nextTick()
  emailInput.value?.focus()
}

// 「ログインできないとき」。?help=1 で開いた状態から始める（パスワードを忘れた画面からの案内用）。
const route = useRoute()
const helpOpen = ref(route.query.help === "1")
const helpEmail = ref("")
const helpToken = ref("")
const helpBusy = ref(false)
const helpSent = ref(false)
const helpError = ref("")
const helpTurnstile = ref(null)

async function sendHelp() {
  helpError.value = ""
  helpBusy.value = true
  try {
    await api.post("/auth/login-help", { email: helpEmail.value, turnstile: helpToken.value, locale: locale.value })
    helpSent.value = true
  } catch (e) {
    const r = e.response
    helpError.value = r?.status === 429
      ? t("login.help.tooMany")
      : r?.data?.turnstile_failed ? t("login.help.checkFailed") : t("login.help.failed")
    helpTurnstile.value?.reset()
  } finally {
    helpBusy.value = false
  }
}

// SNS Service（別のアプリ）の入口から来た人は、ログインのあとそこへ戻す（router/index.js）。
const toSnsService = route.query.next === "sns-service"

function home() {
  if (toSnsService) return "/sns-service"
  return auth.isDeveloper ? "/dashboard" : "/client/dashboard"
}

async function handlePasskey() {
  passkeyError.value = ""
  error.value = ""
  passkeyBusy.value = true
  try {
    const attachment = await auth.loginWithPasskey()
    if (await shouldOfferThisComputer(attachment, auth.user?.id)) pcOffer.value = true
    else router.push(home())
  } catch (e) {
    if (!wasCancelled(e)) passkeyError.value = t("login.passkeyFailed")
  } finally {
    passkeyBusy.value = false
  }
}

// 「このパソコンにも登録しますか？」（スマホの QR でパソコンに入った直後だけ出る）
const pcOffer = ref(false)
const pcOfferBusy = ref(false)
const pcOfferDone = ref(false)
const pcOfferMessage = ref("")
const pcOfferFailed = ref(false)

async function registerThisComputer() {
  pcOfferMessage.value = ""
  pcOfferFailed.value = false
  pcOfferBusy.value = true
  try {
    await registerPasskey({ thisDeviceOnly: true })
    finishPcOffer(t("login.offerPc.done"))
  } catch (e) {
    // このアカウントのパスキーが既にこの端末にある（Google パスワードマネージャーの同期など）。登録済みと同じ扱い。
    if (alreadyOnDevice(e)) finishPcOffer(t("login.offerPc.done"))
    // 認証の画面を閉じたときは、もう一度押すか「登録しない」を選べるよう、ここに留まる。
    else if (!wasCancelled(e)) {
      pcOfferFailed.value = true
      pcOfferMessage.value = t("login.offerPc.failed")
    }
  } finally {
    pcOfferBusy.value = false
  }
}

function finishPcOffer(message) {
  pcOfferDone.value = true
  pcOfferMessage.value = message
  setTimeout(() => router.push(home()), 1500)
}

function declineThisComputer() {
  declinePcOffer(auth.user?.id)
  router.push(home())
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
    // SNS Service へ向かう途中の人には、パスキーの案内を挟まない（次に普通にログインしたときに出る）。
    router.push(!toSnsService && await shouldSuggestPasskey() ? "/settings/passkeys?welcome=1" : home())
  } catch (e) {
    error.value = e.response?.status === 429
      ? t("login.locked")
      : e.response?.data?.passkey_required
        // 「上の『パスキーでログイン』を押して」は、そのボタンが出ているときだけ言う。
        ? t(canUsePasskey ? "login.passkeyRequired" : "login.passkeyRequiredNoPasskey")
        : e.response?.data?.message || t("login.failed")
  } finally {
    loading.value = false
  }
}
</script>
