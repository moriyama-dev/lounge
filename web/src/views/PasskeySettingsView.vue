<template>
  <div class="max-w-2xl mx-auto px-4 py-8 space-y-6">
    <div>
      <h1 class="text-2xl font-bold text-gray-800">{{ t("account.pageTitle") }}</h1>
      <p class="text-sm text-gray-500 mt-1">{{ t("passkeys.lead") }}</p>
    </div>

    <!-- パスワードでログインした直後の案内（LoginView から ?welcome=1 で来る） -->
    <section v-if="welcome" class="bg-amber-50 border border-amber-200 rounded-xl px-6 py-5">
      <h2 class="font-semibold text-gray-800">{{ t("passkeys.welcomeTitle") }}</h2>
      <p class="text-sm text-gray-600 mt-1">{{ t("passkeys.welcomeLead") }}</p>
    </section>

    <section class="bg-white rounded-xl shadow px-6 py-5 space-y-4">
      <div v-if="inApp" class="text-sm text-amber-800 bg-amber-50 rounded-lg px-3 py-2 space-y-1">
        <p>{{ t("passkeys.inApp", { app: inApp }) }}</p>
        <button type="button" @click="copyLink" class="text-xs font-semibold underline cursor-pointer">
          {{ copied ? t("passkeys.copied") : t("passkeys.copyLink") }}
        </button>
      </div>

      <p v-if="!supported" class="text-sm text-gray-500">{{ t("passkeys.unsupported") }}</p>

      <div v-else class="flex flex-wrap items-center gap-3">
        <button @click="add" :disabled="busy"
          class="bg-indigo-600 text-white text-sm px-4 py-2 rounded-lg hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">
          🔑 {{ busy ? t("passkeys.adding") : t("passkeys.add") }}
        </button>
        <button v-if="welcome" @click="later"
          class="text-sm text-gray-500 hover:text-gray-700 px-2 py-2 cursor-pointer">
          {{ t("passkeys.later") }}
        </button>
      </div>

      <ReauthPrompt v-if="reauth" :method="reauth" @done="reauthDone" />

      <p v-if="status" class="text-sm" :class="statusError ? 'text-red-600' : 'text-emerald-700'">{{ status }}</p>

      <ul class="text-xs text-gray-500 space-y-1.5 list-disc pl-5">
        <li>{{ t("passkeys.tipIphone") }}</li>
        <li>{{ t("passkeys.tipPc") }}</li>
      </ul>
    </section>

    <!-- 別の端末（スマホなど）を追加：自分用のパスキー追加リンクを QR コードで出す（10 分・1回きり） -->
    <section class="bg-white rounded-xl shadow px-6 py-5 space-y-4">
      <div>
        <h2 class="font-semibold text-gray-700">{{ t("passkeys.other.title") }}</h2>
        <p class="text-sm text-gray-500 mt-1">{{ t("passkeys.other.lead") }}</p>
      </div>

      <button v-if="!link" @click="issueLink" :disabled="linkBusy"
        class="bg-indigo-600 text-white text-sm px-4 py-2 rounded-lg hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">
        📱 {{ linkBusy ? t("passkeys.other.issuing") : t("passkeys.other.show") }}
      </button>

      <ReauthPrompt v-if="linkReauth" :method="linkReauth" @done="linkReauthDone" />

      <div v-if="link" class="flex flex-col sm:flex-row gap-5 items-start">
        <canvas ref="qrCanvas" class="rounded-lg border border-gray-200 shrink-0" :aria-label="t('passkeys.other.qrAlt')"></canvas>
        <div class="space-y-3 text-sm text-gray-600 min-w-0">
          <ol class="list-decimal pl-5 space-y-1">
            <li>{{ t("passkeys.other.step1") }}</li>
            <li>{{ t("passkeys.other.step2") }}</li>
            <li>{{ t("passkeys.other.step3") }}</li>
          </ol>
          <p class="text-xs text-gray-500">{{ t("passkeys.other.expires", { time: expiresClock, left: remaining }) }}</p>
          <p class="text-xs text-amber-800 bg-amber-50 rounded-lg px-3 py-2">{{ t("passkeys.other.secret") }}</p>
          <div class="flex flex-wrap gap-2">
            <button type="button" @click="copyOwnLink"
              class="text-xs border border-gray-300 px-3 py-1.5 rounded-lg hover:bg-gray-50 cursor-pointer">
              {{ linkCopied ? t("passkeys.copied") : t("passkeys.copyLink") }}
            </button>
            <button type="button" @click="cancelLink"
              class="text-xs border border-gray-300 px-3 py-1.5 rounded-lg hover:bg-gray-50 cursor-pointer">
              {{ t("passkeys.other.cancel") }}
            </button>
          </div>
        </div>
      </div>

      <p v-if="linkStatus" class="text-sm" :class="linkError ? 'text-red-600' : 'text-emerald-700'">{{ linkStatus }}</p>
    </section>

    <section class="bg-white rounded-xl shadow px-6 py-5">
      <h2 class="font-semibold text-gray-700 mb-3">{{ t("passkeys.listTitle") }}</h2>

      <div v-if="loading" class="text-sm text-gray-400">{{ t("common.loading") }}</div>
      <p v-else-if="!passkeys.length" class="text-sm text-gray-500">{{ t("passkeys.none") }}</p>

      <ul v-else class="divide-y divide-gray-100">
        <li v-for="p in passkeys" :key="p.id" class="py-3 flex flex-wrap items-center gap-x-4 gap-y-2">
          <div class="min-w-0 flex-1">
            <div class="text-sm font-medium text-gray-800 truncate">
              {{ p.name }}
              <span v-if="p.synced" :title="t('passkeys.syncedHelp')"
                class="ml-1 text-[11px] font-normal text-emerald-700 bg-emerald-50 rounded px-1.5 py-0.5">{{ t("passkeys.synced") }}</span>
            </div>
            <div class="text-xs text-gray-400 mt-0.5">
              {{ t("passkeys.registeredAt") }} {{ formatDate(p.created_at) }} ・
              {{ t("passkeys.lastUsed") }} {{ p.last_used_at ? formatDate(p.last_used_at) : t("passkeys.never") }}
            </div>
          </div>
          <div class="flex gap-2 shrink-0">
            <button @click="rename(p)" :disabled="busy"
              class="text-xs border border-gray-300 px-3 py-1.5 rounded-lg hover:bg-gray-50 disabled:opacity-50 cursor-pointer">
              {{ t("passkeys.rename") }}
            </button>
            <button @click="remove(p)" :disabled="busy"
              class="text-xs border border-red-200 text-red-600 px-3 py-1.5 rounded-lg hover:bg-red-50 disabled:opacity-50 cursor-pointer">
              {{ t("passkeys.remove") }}
            </button>
          </div>
        </li>
      </ul>
    </section>

    <!-- ログイン用メールアドレス（全員）。新しいアドレスに届くリンク＋この画面に出る 6 桁のコードで切り替える。§21 -->
    <section class="bg-white rounded-xl shadow px-6 py-5 space-y-4">
      <div>
        <h2 class="font-semibold text-gray-700">{{ t("account.email.title") }}</h2>
        <p class="text-sm text-gray-500 mt-1">{{ auth.isDeveloper ? t("account.email.leadDeveloper") : t("account.email.leadClient") }}</p>
      </div>
      <p class="text-sm text-gray-700">{{ t("account.email.current") }} <span class="font-semibold break-all">{{ auth.user?.email }}</span></p>

      <!-- 確認待ち：コードを大きく出す -->
      <div v-if="emailPending" class="rounded-xl border-2 border-indigo-200 bg-indigo-50 px-5 py-4 space-y-3">
        <p class="text-sm text-gray-700">{{ t("account.email.sentTo") }} <span class="font-semibold break-all">{{ emailPending.new_email }}</span></p>
        <div>
          <p class="text-xs font-semibold text-indigo-800">{{ t("account.email.codeLabel") }}</p>
          <p class="font-mono text-4xl font-bold tracking-[0.2em] text-indigo-900 mt-1" data-testid="email-code">{{ emailPending.code }}</p>
        </div>
        <ol class="text-sm text-gray-600 list-decimal pl-5 space-y-1">
          <li>{{ t("account.email.pendingStep1") }}</li>
          <li>{{ t("account.email.pendingStep2") }}</li>
        </ol>
        <p class="text-xs text-gray-500">{{ t("account.email.expires", { time: clock(emailPending.expires_at), attempts: emailPending.attempts_left }) }}</p>
        <button type="button" @click="cancelEmailChange"
          class="text-xs border border-gray-300 bg-white px-3 py-1.5 rounded-lg hover:bg-gray-50 cursor-pointer">{{ t("account.email.cancel") }}</button>
      </div>

      <form v-else-if="emailEditing" @submit.prevent="requestEmailChange" class="space-y-3">
        <label class="block text-sm font-medium text-gray-700" for="new-email">{{ t("account.email.newLabel") }}</label>
        <input id="new-email" v-model="newEmail" type="email" required autocomplete="email"
          class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-300" />
        <div class="flex flex-wrap gap-2">
          <button type="submit" :disabled="emailBusy"
            class="bg-indigo-600 text-white text-sm px-4 py-2 rounded-lg hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">
            ✉️ {{ emailBusy ? t("account.email.sending") : t("account.email.send") }}
          </button>
          <button type="button" @click="emailEditing = false; emailReauth = null"
            class="text-sm text-gray-500 hover:text-gray-700 px-2 py-2 cursor-pointer">{{ t("common.cancel") }}</button>
        </div>
      </form>

      <button v-else type="button" @click="emailEditing = true; sayEmail('')"
        class="text-sm border border-gray-300 px-4 py-2 rounded-lg hover:bg-gray-50 cursor-pointer">{{ t("account.email.change") }}</button>

      <ReauthPrompt v-if="emailReauth" :method="emailReauth" @done="emailReauthDone" />
      <p v-if="emailStatus" class="text-sm" :class="emailError ? 'text-red-600' : 'text-emerald-700'">{{ emailStatus }}</p>

      <details class="text-xs text-gray-500">
        <summary class="cursor-pointer select-none">{{ t("account.email.howTitle") }}</summary>
        <ol class="list-decimal pl-5 space-y-1 mt-2">
          <li>{{ t("account.email.how1") }}</li>
          <li>{{ t("account.email.how2") }}</li>
          <li>{{ t("account.email.how3") }}</li>
        </ol>
        <p class="mt-2">{{ t("account.email.why") }}</p>
      </details>
    </section>

    <!-- パスワード（developer だけ）。§21 -->
    <section v-if="auth.isDeveloper" class="bg-white rounded-xl shadow px-6 py-5 space-y-4">
      <div>
        <h2 class="font-semibold text-gray-700">{{ t("account.password.title") }}</h2>
        <p class="text-sm text-gray-500 mt-1">{{ t("account.password.lead") }}</p>
      </div>
      <form @submit.prevent="savePassword" class="space-y-3 max-w-sm">
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1" for="pw-new">{{ t("account.password.new") }}</label>
          <input id="pw-new" v-model="newPassword" type="password" required minlength="12" autocomplete="new-password"
            class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-300" />
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1" for="pw-confirm">{{ t("account.password.confirm") }}</label>
          <input id="pw-confirm" v-model="newPasswordConfirm" type="password" required minlength="12" autocomplete="new-password"
            class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-300" />
        </div>
        <p class="text-xs text-gray-500">{{ t("account.password.rule") }}</p>
        <button type="submit" :disabled="passwordBusy"
          class="bg-indigo-600 text-white text-sm px-4 py-2 rounded-lg hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">
          {{ passwordBusy ? t("account.password.saving") : t("account.password.save") }}
        </button>
      </form>
      <ReauthPrompt v-if="passwordReauth" :method="passwordReauth" @done="passwordReauthDone" />
      <p v-if="passwordStatus" class="text-sm" :class="passwordError ? 'text-red-600' : 'text-emerald-700'">{{ passwordStatus }}</p>
    </section>

    <!-- 確認用アカウントでログイン（developer だけ） -->
    <TestAccountsPanel v-if="auth.isDeveloper" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount, nextTick } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import api from "../api"
import { useAuthStore } from "../stores/auth"
import { activeDateLocale } from "../i18n"
import { passkeySupported, inAppBrowser, registerPasskey, wasCancelled, reauthMethod } from "../services/passkey"
import ReauthPrompt from "../components/ReauthPrompt.vue"
import TestAccountsPanel from "../components/TestAccountsPanel.vue"

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const supported = passkeySupported()
const inApp = inAppBrowser()
const passkeys = ref([])
const loading = ref(true)
const busy = ref(false)
const status = ref("")
const statusError = ref(false)
const copied = ref(false)
const welcome = computed(() => route.query.welcome === "1")
// ログインから 10 分を過ぎていて本人確認が要るとき、その方法（"passkey" / "login"）。
const reauth = ref(null)
// 本人確認の後に続ける削除（削除は認証の画面を出さないので、確認できたらそのまま続ける）。
const pendingRemoval = ref(null)

function home() {
  return auth.isDeveloper ? "/dashboard" : "/client/dashboard"
}

function formatDate(v) {
  return new Date(v).toLocaleDateString(activeDateLocale(), { year: "numeric", month: "short", day: "numeric" })
}

function say(text, isError = false) {
  status.value = text
  statusError.value = isError
}

async function load() {
  try {
    const res = await api.get("/passkeys")
    passkeys.value = res.data.data
  } finally {
    loading.value = false
  }
}

async function add() {
  say("")
  reauth.value = null
  pendingRemoval.value = null
  busy.value = true
  try {
    const created = await registerPasskey()
    passkeys.value = [created, ...passkeys.value]
    if (auth.user) auth.user.has_passkey = true
    say(t("passkeys.added"))
    if (welcome.value) setTimeout(() => router.push(home()), 1800)
  } catch (e) {
    if (reauthMethod(e)) reauth.value = reauthMethod(e)
    else if (e?.name === "InvalidStateError") say(t("passkeys.alreadyRegistered"), true)
    else if (!wasCancelled(e)) say(t("passkeys.addFailed"), true)
  } finally {
    busy.value = false
  }
}

function later() {
  router.push(home())
}

async function rename(p) {
  const name = window.prompt(t("passkeys.renamePrompt"), p.name)?.trim()
  if (!name || name === p.name) return
  busy.value = true
  try {
    const res = await api.patch(`/passkeys/${p.id}`, { name: name.slice(0, 60) })
    p.name = res.data.data.name
  } finally {
    busy.value = false
  }
}

async function remove(p, confirmed = false) {
  const key = passkeys.value.length === 1 ? "passkeys.removeLastConfirm" : "passkeys.removeConfirm"
  if (!confirmed && !window.confirm(t(key, { name: p.name }))) return
  say("")
  reauth.value = null
  busy.value = true
  try {
    await api.delete(`/passkeys/${p.id}`)
    passkeys.value = passkeys.value.filter((x) => x.id !== p.id)
    if (auth.user) auth.user.has_passkey = passkeys.value.length > 0
  } catch (e) {
    if (reauthMethod(e)) {
      reauth.value = reauthMethod(e)
      pendingRemoval.value = p
    } else say(t("passkeys.removeFailed"), true)
  } finally {
    busy.value = false
  }
}

// 本人確認ができた。削除の途中ならそのまま続け、追加はもう一度押してもらう（認証の画面はタップ1回に1つ）。
function reauthDone() {
  reauth.value = null
  const p = pendingRemoval.value
  pendingRemoval.value = null
  if (p) remove(p, true)
  else say(t("reauth.doneTapAgain"))
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(window.location.href)
    copied.value = true
  } catch {}
}

onMounted(load)

// ---- 別の端末（スマホなど）を追加 ----------------------------------------------
// サーバーが 10 分・1回きりのリンクを出す（POST /passkeys/link。ログインか本人確認から 10 分以内だけ）。
// QR を表示している間は登録済みの一覧を見に行き、スマホで登録されたら QR を閉じる。
const link = ref(null) // { url, expires_at }
const linkBusy = ref(false)
const linkReauth = ref(null)
const linkStatus = ref("")
const linkError = ref(false)
const linkCopied = ref(false)
const qrCanvas = ref(null)
const now = ref(Date.now())
let timer = null

const expiresClock = computed(() => link.value
  ? new Date(link.value.expires_at).toLocaleTimeString(activeDateLocale(), { hour: "2-digit", minute: "2-digit" })
  : "")
const remaining = computed(() => {
  if (!link.value) return ""
  const sec = Math.max(0, Math.round((new Date(link.value.expires_at).getTime() - now.value) / 1000))
  return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, "0")}`
})

function sayLink(text, isError = false) {
  linkStatus.value = text
  linkError.value = isError
}

function stopWatching() {
  clearInterval(timer)
  timer = null
}

async function issueLink() {
  sayLink("")
  linkReauth.value = null
  linkBusy.value = true
  try {
    const { data } = await api.post("/passkeys/link")
    link.value = data
    linkCopied.value = false
    await nextTick()
    const QRCode = (await import("qrcode")).default
    await QRCode.toCanvas(qrCanvas.value, data.url, { width: 220, margin: 2 })
    watchForNewPasskey()
  } catch (e) {
    if (reauthMethod(e)) linkReauth.value = reauthMethod(e)
    else sayLink(t("passkeys.other.failed"), true)
  } finally {
    linkBusy.value = false
  }
}

// 本人確認ができたら、そのまま発行する（発行は認証の画面を出さないので、続けて呼べる）。
function linkReauthDone() {
  linkReauth.value = null
  issueLink()
}

function watchForNewPasskey() {
  stopWatching()
  const before = new Set(passkeys.value.map((p) => p.id))
  let tick = 0
  timer = setInterval(async () => {
    now.value = Date.now()
    if (link.value && now.value >= new Date(link.value.expires_at).getTime()) {
      link.value = null
      stopWatching()
      sayLink(t("passkeys.other.expired"), true)
      return
    }
    if (++tick % 3) return // 一覧は 3 秒ごと
    try {
      const res = await api.get("/passkeys")
      const added = res.data.data.find((p) => !before.has(p.id))
      if (added) {
        passkeys.value = res.data.data
        link.value = null
        stopWatching()
        sayLink(t("passkeys.other.done", { name: added.name }))
      }
    } catch {}
  }, 1000)
}

async function copyOwnLink() {
  try {
    await navigator.clipboard.writeText(link.value.url)
    linkCopied.value = true
  } catch {}
}

async function cancelLink() {
  stopWatching()
  link.value = null
  sayLink("")
  try {
    await api.delete("/passkeys/link")
  } catch {}
}

onBeforeUnmount(stopWatching)

// ---- ログイン用メールアドレス（§21） ---------------------------------------------
// 変更を頼むと、新しいアドレスにリンクが届き、この画面に 6 桁のコードが出る。リンク先でコードを入れると切り替わる。
// 確認待ちの間は 5 秒ごとに様子を見て、切り替わったら表示を更新する。
const emailPending = ref(null) // { new_email, code, expires_at, attempts_left }
const emailEditing = ref(false)
const newEmail = ref("")
const emailBusy = ref(false)
const emailReauth = ref(null)
const emailStatus = ref("")
const emailError = ref(false)
let emailTimer = null

function sayEmail(text, isError = false) {
  emailStatus.value = text
  emailError.value = isError
}

function clock(v) {
  return new Date(v).toLocaleTimeString(activeDateLocale(), { hour: "2-digit", minute: "2-digit" })
}

async function loadEmailChange() {
  try {
    const { data } = await api.get("/account/email-change")
    setPending(data.data)
  } catch {}
}

function setPending(p) {
  emailPending.value = p
  clearInterval(emailTimer)
  emailTimer = p ? setInterval(checkEmailChange, 5000) : null
}

async function checkEmailChange() {
  const before = auth.user?.email
  try {
    const { data } = await api.get("/account/email-change")
    if (data.data) {
      emailPending.value = data.data
      return
    }
    setPending(null)
    await auth.fetchUser()
    if (auth.user?.email !== before) sayEmail(t("account.email.changed", { email: auth.user.email }))
    else sayEmail(t("account.email.ended"), true)
  } catch {}
}

async function requestEmailChange() {
  sayEmail("")
  emailReauth.value = null
  emailBusy.value = true
  try {
    const { data } = await api.post("/account/email-change", { email: newEmail.value, locale: locale.value })
    emailEditing.value = false
    newEmail.value = ""
    setPending(data.data)
  } catch (e) {
    const res = e.response
    if (reauthMethod(e)) emailReauth.value = reauthMethod(e)
    else if (res?.data?.email_taken) sayEmail(t("account.email.taken"), true)
    else if (res?.data?.same_email) sayEmail(t("account.email.same"), true)
    else if (res?.data?.mail_failed) sayEmail(t("account.email.mailFailed"), true)
    else if (res?.data?.demo_locked) sayEmail(t("account.demoLocked"), true)
    else if (res?.status === 429) sayEmail(t("account.email.tooMany"), true)
    else if (res?.status === 422) sayEmail(t("account.email.invalid"), true)
    else sayEmail(t("account.email.failed"), true)
  } finally {
    emailBusy.value = false
  }
}

// 本人確認ができたら、そのまま送る（送るのは認証の画面を出さないので、続けて呼べる）。
function emailReauthDone() {
  emailReauth.value = null
  requestEmailChange()
}

async function cancelEmailChange() {
  setPending(null)
  sayEmail("")
  try {
    await api.delete("/account/email-change")
  } catch {}
}

// ---- パスワード（developer だけ。§21） -------------------------------------------
const newPassword = ref("")
const newPasswordConfirm = ref("")
const passwordBusy = ref(false)
const passwordReauth = ref(null)
const passwordStatus = ref("")
const passwordError = ref(false)

function sayPassword(text, isError = false) {
  passwordStatus.value = text
  passwordError.value = isError
}

async function savePassword() {
  sayPassword("")
  passwordReauth.value = null
  if (newPassword.value !== newPasswordConfirm.value) {
    sayPassword(t("account.password.mismatch"), true)
    return
  }
  passwordBusy.value = true
  try {
    await api.put("/account/password", {
      password: newPassword.value, password_confirmation: newPasswordConfirm.value, locale: locale.value,
    })
    newPassword.value = ""
    newPasswordConfirm.value = ""
    sayPassword(t("account.password.saved"))
  } catch (e) {
    const res = e.response
    if (reauthMethod(e)) passwordReauth.value = reauthMethod(e)
    else if (res?.data?.demo_locked) sayPassword(t("account.demoLocked"), true)
    else if (res?.status === 422) sayPassword(t("account.password.weak"), true)
    else sayPassword(t("account.password.failed"), true)
  } finally {
    passwordBusy.value = false
  }
}

function passwordReauthDone() {
  passwordReauth.value = null
  savePassword()
}

onMounted(loadEmailChange)
onBeforeUnmount(() => clearInterval(emailTimer))
</script>
