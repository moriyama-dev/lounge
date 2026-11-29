<template>
  <div class="max-w-2xl mx-auto px-4 py-8 space-y-6">
    <div>
      <h1 class="text-2xl font-bold text-gray-800">{{ t("passkeys.title") }}</h1>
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

      <p v-if="status" class="text-sm" :class="statusError ? 'text-red-600' : 'text-emerald-700'">{{ status }}</p>

      <ul class="text-xs text-gray-500 space-y-1.5 list-disc pl-5">
        <li>{{ t("passkeys.tipIphone") }}</li>
        <li>{{ t("passkeys.tipPc") }}</li>
      </ul>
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
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import api from "../api"
import { useAuthStore } from "../stores/auth"
import { activeDateLocale } from "../i18n"
import { passkeySupported, inAppBrowser, registerPasskey, wasCancelled } from "../services/passkey"

const { t } = useI18n()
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
  busy.value = true
  try {
    const created = await registerPasskey()
    passkeys.value = [created, ...passkeys.value]
    if (auth.user) auth.user.has_passkey = true
    say(t("passkeys.added"))
    if (welcome.value) setTimeout(() => router.push(home()), 1800)
  } catch (e) {
    if (e?.name === "InvalidStateError") say(t("passkeys.alreadyRegistered"), true)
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

async function remove(p) {
  const key = passkeys.value.length === 1 ? "passkeys.removeLastConfirm" : "passkeys.removeConfirm"
  if (!window.confirm(t(key, { name: p.name }))) return
  busy.value = true
  try {
    await api.delete(`/passkeys/${p.id}`)
    passkeys.value = passkeys.value.filter((x) => x.id !== p.id)
    if (auth.user) auth.user.has_passkey = passkeys.value.length > 0
  } finally {
    busy.value = false
  }
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(window.location.href)
    copied.value = true
  } catch {}
}

onMounted(load)
</script>
