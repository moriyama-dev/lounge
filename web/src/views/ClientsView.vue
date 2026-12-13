<template>
  <div class="max-w-4xl mx-auto px-4 py-8">
    <!-- Header -->
    <div class="flex justify-between items-center mb-6">
      <h1 class="text-2xl font-bold text-gray-800">{{ t("nav.clients") }}</h1>
      <button @click="openInviteModal"
        class="flex items-center gap-2 bg-indigo-600 text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-indigo-700 transition">
        <span class="text-lg leading-none">+</span> {{ t("projects.inviteClient") }}
      </button>
    </div>

    <!-- Filter Tabs -->
    <div class="flex gap-1 bg-gray-100 p-1 rounded-xl mb-5 w-fit">
      <button v-for="tab in tabs" :key="tab.key" @click="activeTab = tab.key"
        :class="[
          'px-4 py-1.5 rounded-lg text-sm font-medium transition',
          activeTab === tab.key
            ? 'bg-white text-gray-800 shadow-sm'
            : 'text-gray-500 hover:text-gray-700'
        ]">
        {{ tab.label }}
        <span class="ml-1.5 text-xs bg-gray-200 px-1.5 py-0.5 rounded-full"
          :class="activeTab === tab.key ? 'bg-indigo-100 text-indigo-700' : ''">
          {{ tab.count }}
        </span>
      </button>
    </div>

    <!-- 利用を止めた人の一覧の説明 -->
    <p v-if="activeTab === 'stopped'" class="text-sm text-gray-500 mb-4">{{ t("clients.stoppedLead") }}</p>

    <!-- Search (active & all tabs) -->
    <div v-if="activeTab !== 'pending'" class="mb-5">
      <input v-model="search" :placeholder="t('clients.searchPlaceholder')"
        class="w-full border border-gray-300 rounded-lg px-4 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500 text-sm" />
    </div>

    <!-- Loading -->
    <div v-if="loading" class="text-center text-gray-400 py-16">{{ t("common.loading") }}</div>

    <!-- Active / All Clients List -->
    <template v-else-if="activeTab !== 'pending'">
      <div v-if="filteredClients.length === 0" class="text-center text-gray-400 py-16">
        <div class="text-5xl mb-4">👤</div>
        <p class="text-lg font-medium">{{ search ? t("clients.noResults") : (activeTab === 'stopped' ? t("clients.noStopped") : t("clients.noClients")) }}</p>
        <p v-if="search || activeTab !== 'stopped'" class="text-sm mt-1">{{ search ? t("clients.tryDifferent") : t("clients.inviteHint") }}</p>
      </div>
      <div v-else class="space-y-3">
        <div v-for="c in filteredClients" :key="c.id"
          class="bg-white rounded-xl shadow px-6 py-4 flex items-center justify-between gap-3">
          <div class="flex items-center gap-4 min-w-0">
            <div class="w-10 h-10 rounded-full bg-indigo-100 flex items-center justify-center text-indigo-600 font-bold text-sm flex-shrink-0">
              {{ initials(c.name) }}
            </div>
            <div class="min-w-0">
              <div class="font-semibold" :class="c.deactivated_at ? 'text-gray-400' : 'text-gray-800'">
                {{ c.name }}
                <span v-if="c.deactivated_at" class="ml-1 align-middle text-xs font-medium bg-gray-200 text-gray-600 px-2 py-0.5 rounded-full">{{ t("clients.stoppedBadge") }}</span>
              </div>
              <div class="text-sm text-gray-400 truncate" :title="c.email">{{ c.email }}</div>
              <div v-if="c.deactivated_at" class="text-xs text-gray-400 mt-0.5">{{ t("clients.stoppedOn", { date: formatDate(c.deactivated_at) }) }}</div>
              <div class="flex flex-wrap gap-1.5 mt-1">
                <span v-for="comp in c.companies" :key="comp.id"
                  class="inline-flex items-center text-xs bg-gray-100 text-gray-600 px-2 py-0.5 rounded-full">
                  {{ comp.name }}
                  <span v-if="comp.is_primary" class="ml-1 text-indigo-500">★</span>
                </span>
              </div>
            </div>
          </div>
          <div class="flex items-center gap-3 text-right flex-shrink-0">
            <div class="text-sm text-gray-500 hidden sm:block">
              <div class="font-medium text-gray-700">{{ totalProjects(c) }}</div>
              <div class="text-xs">{{ t("clients.projectsWord", totalProjects(c)) }}</div>
            </div>
            <div class="text-xs text-gray-400 hidden sm:block">
              {{ t("clients.joined") }}<br>{{ formatDate(c.created_at) }}
            </div>
            <!-- 利用を止めた人：再開だけ（鍵は戻らないので、再開のあとパスキー追加リンクを送る） -->
            <button v-if="c.deactivated_at" @click="reactivateClient(c)" :disabled="reactivating === c.id"
              class="text-xs text-indigo-700 border border-indigo-200 hover:bg-indigo-50 px-2 py-1.5 rounded-lg transition whitespace-nowrap cursor-pointer disabled:opacity-50">
              {{ t("clients.reactivate") }}
            </button>
            <template v-else>
            <!-- パスキー（顔・指紋でのログイン）。押すと一覧と取り消し -->
            <button @click="openPasskeys(c)" :title="t('clients.passkeys')"
              class="text-xs border px-2 py-1.5 rounded-lg transition whitespace-nowrap"
              :class="c.passkeys_count ? 'text-emerald-700 border-emerald-200 hover:bg-emerald-50' : 'text-amber-700 border-amber-200 hover:bg-amber-50'">
              🔑 {{ c.passkeys_count ? t("clients.passkeysCount", { count: c.passkeys_count }) : t("clients.noPasskey") }}
            </button>
            <!-- この顧客として見る（閲覧専用。顧客と全く同じ画面になる） -->
            <button @click="viewAsClient(c)" :disabled="viewAsLoading === c.id"
              class="text-xs text-indigo-700 border border-indigo-200 hover:bg-indigo-50 px-2 py-1.5 rounded-lg transition whitespace-nowrap cursor-pointer disabled:opacity-50">
              {{ t("viewAs.button") }}
            </button>
            <button @click="openEditModal(c)"
              class="text-xs text-gray-500 hover:text-indigo-600 border border-gray-200 hover:border-indigo-300 px-2 py-1.5 rounded-lg transition">
              {{ t("common.edit") }}
            </button>
            <button @click="confirmRemove(c)"
              class="text-xs text-gray-400 hover:text-red-500 border border-gray-200 hover:border-red-300 px-2 py-1.5 rounded-lg transition whitespace-nowrap">
              {{ t("clients.remove") }}
            </button>
            </template>
          </div>
        </div>
      </div>
    </template>

    <!-- Pending Invites List -->
    <template v-else>
      <div v-if="pendingInvites.length === 0" class="text-center text-gray-400 py-16">
        <div class="text-5xl mb-4">✉️</div>
        <p class="text-lg font-medium">{{ t("clients.noPendingInvites") }}</p>
        <p class="text-sm mt-1">{{ t("clients.pendingHint") }}</p>
      </div>
      <div v-else class="space-y-3">
        <div v-for="inv in pendingInvites" :key="inv.id"
          class="bg-white rounded-xl shadow px-6 py-4 flex items-center justify-between">
          <div class="flex items-center gap-4">
            <div class="w-10 h-10 rounded-full flex items-center justify-center flex-shrink-0"
              :class="inv.is_expired ? 'bg-red-50 text-red-400' : 'bg-amber-50 text-amber-500'">
              <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
              </svg>
            </div>
            <div>
              <div class="font-semibold text-gray-800">{{ inv.email || t("companies.noEmailSpecified") }}</div>
              <div class="text-sm text-gray-500">{{ inv.company.name }}</div>
              <div class="flex items-center gap-2 mt-1">
                <span :class="[
                  'text-xs px-2 py-0.5 rounded-full font-medium',
                  inv.is_expired
                    ? 'bg-red-100 text-red-600'
                    : 'bg-amber-100 text-amber-700'
                ]">
                  {{ inv.is_expired ? t("companies.statusExpired") : t("companies.statusPending") }}
                </span>
                <span class="text-xs text-gray-400">
                  {{ inv.is_expired ? t("companies.statusExpired") : t("companies.expires") }} {{ formatDate(inv.expires_at) }}
                </span>
              </div>
            </div>
          </div>
          <div class="flex items-center gap-2 flex-shrink-0">
            <button @click="confirmCancelInvite(inv)"
              class="text-xs text-gray-400 hover:text-red-500 border border-gray-200 hover:border-red-300 px-2 py-1.5 rounded-lg transition">
              {{ t("common.cancel") }}
            </button>
          </div>
        </div>
      </div>
    </template>

    <!-- ── Passkeys Modal（顧客のパスキーの一覧と取り消し） ── -->
    <div v-if="passkeyModal.client" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div class="bg-white rounded-xl shadow-xl w-full max-w-md max-h-[90vh] overflow-y-auto">
        <div class="px-6 py-4 border-b flex justify-between items-center">
          <h2 class="text-lg font-semibold text-gray-800">{{ t("clients.passkeysTitle", { name: passkeyModal.client.name }) }}</h2>
          <button @click="closePasskeys" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
        </div>
        <div class="px-6 py-5 space-y-3">
          <p class="text-xs text-gray-500">{{ t("clients.passkeysLead") }}</p>
          <div v-if="passkeyModal.loading" class="text-sm text-gray-400">{{ t("common.loading") }}</div>
          <p v-else-if="!passkeyModal.items.length" class="text-sm text-gray-500">{{ t("clients.passkeysNone") }}</p>
          <ul v-else class="divide-y divide-gray-100">
            <li v-for="p in passkeyModal.items" :key="p.id" class="py-2.5 flex items-center gap-3">
              <div class="min-w-0 flex-1">
                <div class="text-sm font-medium text-gray-800 truncate">
                  {{ p.name }}
                  <span v-if="p.synced" class="ml-1 text-[11px] font-normal text-emerald-700 bg-emerald-50 rounded px-1.5 py-0.5">{{ t("passkeys.synced") }}</span>
                </div>
                <div class="text-xs text-gray-400">
                  {{ t("passkeys.registeredAt") }} {{ formatDate(p.created_at) }} ・
                  {{ t("passkeys.lastUsed") }} {{ p.last_used_at ? formatDate(p.last_used_at) : t("passkeys.never") }}
                </div>
              </div>
              <button @click="revokePasskey(p)" :disabled="passkeyModal.busy"
                class="text-xs border border-red-200 text-red-600 px-3 py-1.5 rounded-lg hover:bg-red-50 disabled:opacity-50 shrink-0">
                {{ t("clients.revoke") }}
              </button>
            </li>
          </ul>
        </div>

        <!-- パスキー追加リンク（どの端末でも入れなくなったとき。新規の招待とは別物） -->
        <div v-if="!passkeyModal.loading" class="px-6 py-5 border-t space-y-3">
          <h3 class="text-sm font-semibold text-gray-800">🔗 {{ t("clients.linkTitle") }}</h3>
          <InviteLinkPanel v-if="passkeyModal.linkToken" :url="passkeyLinkUrl(passkeyModal.linkToken)" kind="recovery" />
          <template v-else>
            <p class="text-xs text-gray-500">{{ t("clients.linkLead") }}</p>
            <div v-if="passkeyModal.pendingLink" class="text-xs text-amber-800 bg-amber-50 rounded-lg px-3 py-2 flex items-center gap-2">
              <span class="flex-1">{{ t("clients.linkPending", { date: formatDate(passkeyModal.pendingLink.expires_at) }) }}</span>
              <button @click="cancelPasskeyLink" :disabled="passkeyModal.busy" class="underline font-semibold disabled:opacity-50">{{ t("clients.linkCancel") }}</button>
            </div>
            <label class="flex items-start gap-2 text-sm text-gray-700">
              <input v-model="passkeyModal.revokeExisting" type="checkbox" class="mt-1" />
              <span>
                {{ t("clients.linkRevoke") }}
                <span class="block text-xs text-gray-400">{{ t("clients.linkRevokeHelp") }}</span>
              </span>
            </label>
            <ReauthPrompt v-if="passkeyModal.reauth" :method="passkeyModal.reauth" @done="issuePasskeyLink(true)" />
            <p v-if="passkeyModal.error" class="text-sm text-red-500">{{ passkeyModal.error }}</p>
            <button @click="issuePasskeyLink()" :disabled="passkeyModal.busy"
              :class="passkeyModal.revokeExisting ? 'border-red-300 text-red-700 hover:bg-red-50' : 'border-indigo-300 text-indigo-700 hover:bg-indigo-50'"
              class="w-full text-sm border px-3 py-2 rounded-lg disabled:opacity-50 cursor-pointer">
              {{ t("clients.linkIssue") }}
            </button>
          </template>
        </div>
      </div>
    </div>

    <!-- ── Invite Modal ── -->
    <div v-if="inviteModal.open" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div class="bg-white rounded-xl shadow-xl w-full max-w-md">
        <div class="px-6 py-4 border-b flex justify-between items-center">
          <h2 class="text-lg font-semibold text-gray-800">{{ t("projects.inviteClient") }}</h2>
          <button @click="closeInviteModal" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
        </div>
        <div class="px-6 py-5 space-y-4">
          <div v-if="!inviteModal.generatedToken">
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("companies.company") }} <span class="text-red-500">*</span></label>
              <select v-model="inviteModal.companyId"
                class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <option value="">{{ t("projects.selectCompany") }}</option>
                <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
            <div>
              <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("invite.email") }} <span class="text-xs text-gray-400">{{ t("clients.optional") }}</span></label>
              <input v-model="inviteModal.email" type="email" placeholder="client@example.com"
                class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <p class="text-xs text-gray-400 mt-1">{{ t("clients.prefillsEmail") }}</p>
            </div>
            <div v-if="inviteModal.error" class="text-sm text-red-500 bg-red-50 rounded-lg p-3">{{ inviteModal.error }}</div>
          </div>

          <!-- Generated URL display -->
          <div v-else class="space-y-3">
            <InviteLinkPanel :url="inviteUrl(inviteModal.generatedToken)" />
            <button @click="resetInviteForm"
              class="text-sm text-indigo-600 hover:underline">{{ t("clients.inviteAnother") }}</button>
          </div>
        </div>
        <div class="px-6 py-4 border-t flex justify-end gap-3">
          <button @click="closeInviteModal"
            class="px-4 py-2 text-sm border rounded-lg hover:bg-gray-50">{{ t("common.close") }}</button>
          <button v-if="!inviteModal.generatedToken" @click="generateInvite"
            :disabled="!inviteModal.companyId || inviteModal.loading"
            class="px-4 py-2 text-sm bg-indigo-600 text-white rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
            {{ inviteModal.loading ? t("projects.generating") : t("projects.generateLink") }}
          </button>
        </div>
      </div>
    </div>

    <!-- ── Edit Modal ── -->
    <div v-if="editModal.open" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div class="bg-white rounded-xl shadow-xl w-full max-w-md">
        <div class="px-6 py-4 border-b flex justify-between items-center">
          <h2 class="text-lg font-semibold text-gray-800">{{ t("clients.editClient") }}</h2>
          <button @click="editModal.open = false" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
        </div>
        <div class="px-6 py-5 space-y-4">
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("companies.name") }}</label>
            <input v-model="editModal.name" type="text"
              class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("invite.email") }}</label>
            <input v-model="editModal.email" type="email"
              class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <div v-if="editModal.error" class="text-sm text-red-500 bg-red-50 rounded-lg p-3">{{ editModal.error }}</div>
        </div>
        <div class="px-6 py-4 border-t flex justify-end gap-3">
          <button @click="editModal.open = false" class="px-4 py-2 text-sm border rounded-lg hover:bg-gray-50">{{ t("common.cancel") }}</button>
          <button @click="saveEdit" :disabled="editModal.loading"
            class="px-4 py-2 text-sm bg-indigo-600 text-white rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
            {{ editModal.loading ? t("companies.saving") : t("companies.saveChanges") }}
          </button>
        </div>
      </div>
    </div>

    <!-- ── Remove Confirmation ── -->
    <div v-if="removing" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div class="bg-white rounded-xl shadow-xl p-6 w-full max-w-sm">
        <h2 class="text-lg font-semibold text-gray-800 mb-2">{{ t("clients.removeTitle") }}</h2>
        <i18n-t keypath="clients.removeBody" tag="p" scope="global" class="text-sm text-gray-500 mb-3">
          <template #name><strong>{{ removing.name }}</strong></template>
        </i18n-t>
        <ul class="text-sm text-gray-500 list-disc pl-5 space-y-1 mb-5">
          <li>{{ t("clients.removePoint1") }}</li>
          <li>{{ t("clients.removePoint2") }}</li>
          <li>{{ t("clients.removePoint3") }}</li>
        </ul>
        <div class="flex gap-3">
          <button @click="removing = null" class="flex-1 border rounded-lg py-2 text-sm">{{ t("common.cancel") }}</button>
          <button @click="removeClient" :disabled="removeLoading"
            class="flex-1 bg-red-500 text-white rounded-lg py-2 text-sm hover:bg-red-600 disabled:opacity-50">
            {{ removeLoading ? t("clients.removing") : t("clients.yesRemove") }}
          </button>
        </div>
      </div>
    </div>

    <!-- ── Cancel Invite Confirmation ── -->
    <div v-if="cancelingInvite" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
      <div class="bg-white rounded-xl shadow-xl p-6 w-full max-w-sm">
        <h2 class="text-lg font-semibold text-gray-800 mb-2">{{ t("clients.cancelInviteTitle") }}</h2>
        <i18n-t keypath="clients.cancelInviteBody" tag="p" scope="global" class="text-sm text-gray-500 mb-5">
          <template #email><strong>{{ cancelingInvite.email || t("clients.thisInvitation") }}</strong></template>
        </i18n-t>
        <div class="flex gap-3">
          <button @click="cancelingInvite = null" class="flex-1 border rounded-lg py-2 text-sm">{{ t("clients.keep") }}</button>
          <button @click="cancelInvite" :disabled="cancelLoading"
            class="flex-1 bg-red-500 text-white rounded-lg py-2 text-sm hover:bg-red-600 disabled:opacity-50">
            {{ cancelLoading ? t("clients.canceling") : t("clients.yesCancel") }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import api from '../api'
import { useAuthStore } from '../stores/auth'
import InviteLinkPanel from '../components/InviteLinkPanel.vue'
import ReauthPrompt from '../components/ReauthPrompt.vue'
import { reauthMethod } from '../services/passkey'
import { activeDateLocale } from '../i18n'

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const viewAsLoading = ref(null)
const clients = ref([])
const pendingInvites = ref([])
const companies = ref([])
const loading = ref(true)
const activeTab = ref('active')
const search = ref('')
const removing = ref(null)
const removeLoading = ref(false)
const cancelingInvite = ref(null)
const cancelLoading = ref(false)

const inviteModal = reactive({
  open: false,
  companyId: '',
  email: '',
  loading: false,
  error: null,
  generatedToken: null,
})

const passkeyModal = reactive({
  client: null, items: [], loading: false, busy: false,
  pendingLink: null, revokeExisting: false, linkToken: null, error: null,
  reauth: null, // ログインから 10 分を過ぎて本人確認が要るとき、その方法
})
const editModal = reactive({
  open: false,
  client: null,
  name: '',
  email: '',
  loading: false,
  error: null,
})

const tabs = computed(() => [
  { key: 'active', label: t('clients.tabActive'), count: clients.value.filter(c => !c.deactivated_at).length },
  { key: 'pending', label: t('clients.tabPending'), count: pendingInvites.value.length },
  // 利用を止めた人（担当者の交代・退職）。記録は残っていて、ここから再開できる。
  { key: 'stopped', label: t('clients.tabStopped'), count: clients.value.filter(c => c.deactivated_at).length },
])

const filteredClients = computed(() => {
  const q = search.value.toLowerCase()
  const shown = clients.value.filter(c => (activeTab.value === 'stopped') === !!c.deactivated_at)
  if (!q) return shown
  return shown.filter(c =>
    c.name.toLowerCase().includes(q) ||
    c.email.toLowerCase().includes(q) ||
    c.companies.some(comp => comp.name.toLowerCase().includes(q))
  )
})

onMounted(() => {
  fetchAll()
})

async function fetchAll() {
  loading.value = true
  try {
    const [clientsRes, invitesRes, companiesRes] = await Promise.all([
      api.get('/clients'),
      api.get('/invitations'),
      api.get('/companies'),
    ])
    clients.value = clientsRes.data?.data || clientsRes.data || []
    pendingInvites.value = invitesRes.data?.data || invitesRes.data || []
    companies.value = companiesRes.data?.data || companiesRes.data || []
  } finally {
    loading.value = false
  }
}

function totalProjects(c) {
  return c.companies.reduce((sum, comp) => sum + (comp.projects_count ?? 0), 0)
}

function initials(name) {
  return name.split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase()
}

function formatDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString(activeDateLocale(), { year: 'numeric', month: 'short', day: 'numeric' })
}

function inviteUrl(token) {
  return window.location.origin + '/invite/' + token
}

// Invite modal
function openInviteModal() {
  resetInviteForm()
  inviteModal.open = true
}

function closeInviteModal() {
  inviteModal.open = false
  if (inviteModal.generatedToken) fetchAll()
}

function resetInviteForm() {
  inviteModal.companyId = ''
  inviteModal.email = ''
  inviteModal.loading = false
  inviteModal.error = null
  inviteModal.generatedToken = null
}

async function generateInvite() {
  if (!inviteModal.companyId) return
  inviteModal.loading = true
  inviteModal.error = null
  try {
    const res = await api.post(`/companies/${inviteModal.companyId}/invitations`, {
      email: inviteModal.email || undefined,
    })
    inviteModal.generatedToken = res.data.token
    pendingInvites.value = [] // will refresh on close
  } catch (e) {
    inviteModal.error = e.response?.data?.message || t('projects.inviteFailed')
  } finally {
    inviteModal.loading = false
  }
}

// Edit modal
function openEditModal(c) {
  editModal.client = c
  editModal.name = c.name
  editModal.email = c.email
  editModal.error = null
  editModal.loading = false
  editModal.open = true
}

async function saveEdit() {
  editModal.loading = true
  editModal.error = null
  try {
    await api.put(`/clients/${editModal.client.id}`, {
      name: editModal.name,
      email: editModal.email,
    })
    const idx = clients.value.findIndex(c => c.id === editModal.client.id)
    if (idx !== -1) {
      clients.value[idx].name = editModal.name
      clients.value[idx].email = editModal.email
    }
    editModal.open = false
  } catch (e) {
    editModal.error = e.response?.data?.message || t('clients.saveFailed')
  } finally {
    editModal.loading = false
  }
}

// Remove client
async function openPasskeys(c) {
  Object.assign(passkeyModal, { client: c, items: [], pendingLink: null, revokeExisting: false, linkToken: null, error: null, reauth: null })
  passkeyModal.loading = true
  try {
    const res = await api.get(`/clients/${c.id}/passkeys`)
    passkeyModal.items = res.data.data
    passkeyModal.pendingLink = res.data.pending_link
  } finally {
    passkeyModal.loading = false
  }
}

function closePasskeys() {
  passkeyModal.client = null
}

async function revokePasskey(p) {
  if (!window.confirm(t("clients.revokeConfirm", { name: p.name }))) return
  passkeyModal.busy = true
  try {
    await api.delete(`/clients/${passkeyModal.client.id}/passkeys/${p.id}`)
    passkeyModal.items = passkeyModal.items.filter((x) => x.id !== p.id)
    passkeyModal.client.passkeys_count = passkeyModal.items.length
  } finally {
    passkeyModal.busy = false
  }
}

function passkeyLinkUrl(token) {
  return `${window.location.origin}/passkey-link/${token}`
}

// confirmed: 本人確認の後に続けるとき（確認の質問は済んでいる）。
async function issuePasskeyLink(confirmed = false) {
  const c = passkeyModal.client
  if (!confirmed && passkeyModal.revokeExisting
    && !window.confirm(t("clients.linkRevokeConfirm", { name: c.name, count: passkeyModal.items.length }))) return
  passkeyModal.busy = true
  passkeyModal.error = null
  passkeyModal.reauth = null
  try {
    const res = await api.post(`/clients/${c.id}/passkey-links`, { revoke_existing: passkeyModal.revokeExisting })
    passkeyModal.linkToken = res.data.token
    if (res.data.revoked_existing) {
      passkeyModal.items = []
      c.passkeys_count = 0
    }
  } catch (e) {
    // ログインから 10 分を過ぎている。本人確認の後に続ける。
    if (reauthMethod(e)) passkeyModal.reauth = reauthMethod(e)
    else passkeyModal.error = t("clients.linkFailed")
  } finally {
    passkeyModal.busy = false
  }
}

async function cancelPasskeyLink() {
  passkeyModal.busy = true
  try {
    await api.delete(`/clients/${passkeyModal.client.id}/passkey-links`)
    passkeyModal.pendingLink = null
  } finally {
    passkeyModal.busy = false
  }
}

async function viewAsClient(c) {
  viewAsLoading.value = c.id
  try {
    await auth.startViewAs(c)
    router.push('/client/dashboard')
  } catch {
    alert(t('viewAs.failed'))
  } finally {
    viewAsLoading.value = null
  }
}

function confirmRemove(c) {
  removing.value = c
}

async function removeClient() {
  removeLoading.value = true
  try {
    // アカウントは消さない（記録を残すため）。ログインとお知らせだけを止める。
    const res = await api.post(`/clients/${removing.value.id}/deactivate`)
    const row = clients.value.find(c => c.id === removing.value.id)
    if (row) {
      row.deactivated_at = res.data?.deactivated_at || new Date().toISOString()
      row.passkeys_count = 0
    }
    removing.value = null
  } catch (e) {
    alert(e.response?.data?.message || t('clients.removeFailed'))
  } finally {
    removeLoading.value = false
  }
}

// 利用を再開する。鍵は戻らないので、続けてパスキー追加リンクを送ってもらう。
const reactivating = ref(null)
async function reactivateClient(c) {
  if (!window.confirm(t('clients.reactivateConfirm', { name: c.name }))) return
  reactivating.value = c.id
  try {
    await api.post(`/clients/${c.id}/reactivate`)
    c.deactivated_at = null
    activeTab.value = 'active'
    alert(t('clients.reactivated', { name: c.name }))
  } catch (e) {
    alert(e.response?.data?.message || t('clients.reactivateFailed'))
  } finally {
    reactivating.value = null
  }
}

// Cancel invitation
function confirmCancelInvite(inv) {
  cancelingInvite.value = inv
}

async function cancelInvite() {
  cancelLoading.value = true
  try {
    await api.delete(`/invitations/${cancelingInvite.value.id}`)
    pendingInvites.value = pendingInvites.value.filter(i => i.id !== cancelingInvite.value.id)
    cancelingInvite.value = null
  } catch (e) {
    alert(e.response?.data?.message || t('clients.cancelFailed'))
  } finally {
    cancelLoading.value = false
  }
}
</script>
