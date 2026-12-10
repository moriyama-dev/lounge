<template>
  <nav ref="navRef"
    class="bg-white/85 backdrop-blur border-b border-mist px-4 sm:px-6 py-3 flex justify-between items-center gap-3 sm:gap-4 sticky top-0 z-40"
    style="box-shadow: 0 8px 20px rgba(16,35,58,0.05)">
    <div class="flex items-center gap-6 xl:gap-8 min-w-0">
      <router-link :to="auth.isClient ? '/client/dashboard' : '/dashboard'" class="flex items-center gap-2.5 shrink-0">
        <img src="/logo.png" alt="Takumi" class="h-8 w-8 object-contain shrink-0" />
        <span class="font-serif text-xl font-semibold tracking-tight text-ink leading-none whitespace-nowrap">Takumi<span class="text-gold hidden sm:inline"> Web Services</span></span>
      </router-link>
      <!-- Inline menu: only when there is room. Narrower widths use the hamburger.
           管理人は項目が多く、xl（1280px）では右側のベル・名前と重なるので 2xl（1536px）から横に並べる。 -->
      <div class="hidden gap-5" :class="bp.inline">
        <router-link v-for="l in navLinks" :key="l.to" :to="l.to" active-class="text-indigo-600 font-medium"
          class="text-sm text-gray-600 hover:text-indigo-600 transition whitespace-nowrap">{{ l.icon }}{{ t(l.key) }}</router-link>
      </div>
    </div>
    <div class="flex items-center gap-3 sm:gap-4 shrink-0">
      <!-- Notification Bell -->
      <div class="relative" ref="bellRef">
        <button @click="toggleNotifications" class="relative cursor-pointer focus:outline-none">
          <span class="text-lg">🔔</span>
          <span v-if="unreadCount > 0"
            class="absolute -top-1 -right-1 bg-red-500 text-white text-xs rounded-full w-4 h-4 flex items-center justify-center leading-none">
            {{ unreadCount > 9 ? '9+' : unreadCount }}
          </span>
        </button>

        <!-- Dropdown -->
        <div v-if="showNotifications"
          class="absolute right-0 top-8 w-80 bg-white rounded-xl shadow-lg border z-50 overflow-hidden">
          <div class="flex justify-between items-center px-4 py-3 border-b">
            <span class="font-semibold text-sm text-gray-700">{{ t("notif.title") }}</span>
            <button v-if="unreadCount > 0" @click="markAllRead"
              class="text-xs text-indigo-500 hover:text-indigo-700">{{ t("notif.markAllRead") }}</button>
          </div>
          <div class="max-h-80 overflow-y-auto">
            <div v-if="notifications.length === 0" class="px-4 py-6 text-center text-sm text-gray-400">
              {{ t("notif.empty") }}
            </div>
            <div v-for="n in notifications" :key="n.id"
              @click="markRead(n)"
              class="px-4 py-3 border-b last:border-0 cursor-pointer hover:bg-gray-50 transition"
              :class="{ 'bg-indigo-50': !n.read_at }">
              <div class="text-sm text-gray-800">{{ notifMessage(n) }}</div>
              <div class="text-xs text-gray-400 mt-1">{{ formatDate(n.created_at) }}</div>
            </div>
          </div>
          <router-link to="/settings/notifications" @click="showNotifications = false"
            class="block px-4 py-2.5 border-t text-xs text-center text-indigo-500 hover:bg-gray-50">
            📱 {{ t("notif.settingsLink") }}
          </router-link>
        </div>
      </div>

      <div class="hidden sm:block"><LangSwitch /></div>
      <router-link to="/settings/passkeys" :title="t('nav.passkeys')"
        class="hidden sm:block text-sm text-gray-700 hover:text-indigo-600 font-medium truncate max-w-[8rem] lg:max-w-[12rem]">{{ auth.user?.name }}</router-link>
      <button @click="logout" class="text-sm text-gray-400 hover:text-red-500 transition whitespace-nowrap shrink-0 cursor-pointer">{{ t("nav.logout") }}</button>

      <!-- Hamburger: collapses the menu below the breakpoint so the bar never overflows -->
      <button v-if="navLinks.length" @click="toggleMenu" :class="bp.collapsed"
        class="text-2xl leading-none text-gray-600 hover:text-indigo-600 transition shrink-0 cursor-pointer focus:outline-none"
        :aria-expanded="showMenu" aria-label="Menu">☰</button>
    </div>

    <!-- Collapsed menu panel (below the breakpoint) -->
    <div v-if="showMenu" :class="bp.collapsed"
      class="absolute top-full left-0 right-0 bg-white border-b border-mist flex flex-col px-4 sm:px-6 py-2"
      style="box-shadow: 0 8px 20px rgba(16,35,58,0.05)">
      <router-link v-for="l in navLinks" :key="l.to" :to="l.to" @click="showMenu = false"
        active-class="text-indigo-600 font-medium"
        class="text-sm text-gray-600 hover:text-indigo-600 transition py-2">{{ l.icon }}{{ t(l.key) }}</router-link>
      <!-- 管理人は上の「⚙ 設定」と同じ行き先なので出さない -->
      <router-link v-if="!auth.isDeveloper" to="/settings/passkeys" @click="showMenu = false"
        active-class="text-indigo-600 font-medium"
        class="text-sm text-gray-600 hover:text-indigo-600 transition py-2 border-t border-mist mt-1">🔑 {{ t("nav.passkeys") }}</router-link>
      <!-- Language switch for very narrow widths where it is hidden from the bar -->
      <div class="sm:hidden pt-2 mt-1 border-t border-mist"><LangSwitch /></div>
    </div>
  </nav>
</template>

<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../stores/auth'
import { activeDateLocale } from '../i18n'
import LangSwitch from './LangSwitch.vue'
import { formatMoney } from '../services/money'
import api from '../api'

const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()
const route = useRoute()
const unreadCount = ref(0)
const notifications = ref([])
const showNotifications = ref(false)
const bellRef = ref(null)
const navRef = ref(null)
const showMenu = ref(false)

// メニュー項目はロールごとに1か所で定義し、横並びと折りたたみの両方で使う。
const navLinks = computed(() => {
  if (auth.isDeveloper) return [
    { to: '/dashboard', key: 'nav.dashboard' },
    { to: '/companies', key: 'nav.companies' },
    { to: '/clients', key: 'nav.clients' },
    { to: '/requests', key: 'nav.requests' },
    { to: '/projects', key: 'nav.projects' },
    { to: '/boards', key: 'nav.boards' },
    { to: '/messages', key: 'nav.messages' },
    { to: '/billing', key: 'nav.billing' },
    { to: '/feedback', key: 'nav.feedback' },
    // 「ログインの設定」への入口。名前を押すと開くことに気づきにくいため、管理人にだけメニューにも出す。
    // 「この顧客として見る」の間は auth.user が顧客になるので、顧客と同じく出ない。
    { to: '/settings/passkeys', key: 'nav.settings', icon: '⚙ ' },
  ]
  if (auth.isClient) return [
    { to: '/client/dashboard', key: 'nav.dashboard' },
    { to: '/requests', key: 'nav.requests' },
    { to: '/projects', key: 'nav.projects' },
    { to: '/boards', key: 'nav.boards' },
    { to: '/messages', key: 'nav.messages' },
    { to: '/billing', key: 'nav.billing' },
    { to: '/feedback', key: 'nav.feedback' },
  ]
  return []
})

// Tailwind が拾えるように、クラス名は省略せずに書く。
const bp = computed(() => auth.isDeveloper
  ? { inline: '2xl:flex', collapsed: '2xl:hidden' }
  : { inline: 'xl:flex', collapsed: 'xl:hidden' })

function toggleMenu() {
  showMenu.value = !showMenu.value
}

async function loadNotifications() {
  if (!auth.isAuthenticated) return
  try {
    const res = await api.get('/notifications')
    const notifs = res.data?.data || res.data || []
    notifications.value = notifs
    unreadCount.value = notifs.filter(n => !n.read_at).length
  } catch {}
}

function toggleNotifications() {
  showNotifications.value = !showNotifications.value
}

async function markRead(n) {
  if (!n.read_at) {
    try {
      await api.patch(`/notifications/${n.id}/read`)
      n.read_at = new Date().toISOString()
      unreadCount.value = notifications.value.filter(x => !x.read_at).length
    } catch {}
  }
  const path = notifPath(n)
  if (path) {
    showNotifications.value = false
    router.push(path)
  }
}

function notifPath(n) {
  const d = n.data || {}
  if (n.type === 'message_received') {
    return auth.isClient
      ? '/client/projects/' + d.project_id + '/messages'
      : '/messages?project=' + d.project_id
  }
  if (n.type === 'task_pending_review') {
    return auth.isClient
      ? '/client/tasks/' + d.task_id
      : '/projects/' + d.project_id
  }
  if (n.type === 'task_approved' || n.type === 'task_rejected') {
    return '/projects/' + d.project_id
  }
  if (n.type === 'invoice_sent') {
    // 請求書は「料金」ページ配下の1枚に集約した（開発者・顧客で同じ画面）。
    return '/billing/invoices/' + d.invoice_id
  }
  if (n.type === 'invoice_paid') return '/billing/invoices/' + d.invoice_id + '/receipt'
  if (n.type === 'call_scheduled') {
    // 予約通話は案件ページの「通話」タブから入る。
    return '/projects/' + d.project_id
  }
  if (n.type.startsWith('subscription_')) {
    return '/billing?tab=Subscriptions'
  }
  if (n.type === 'invitation_accepted' || n.type === 'passkey_link_used' || n.type === 'passkey_added') return '/clients'
  if (n.type === 'own_passkey_added' || n.type === 'own_email_changed' || n.type === 'own_password_changed') return '/settings/passkeys'
  if (n.type === 'email_changed' || n.type === 'login_help') return '/clients'
  // 依頼キュー。PushNotifier::url と揃える。
  if (n.type.startsWith('request_')) return '/requests/' + d.request_id
  if (n.type.startsWith('queue_')) return '/requests?company=' + d.company_id
  if (n.type.startsWith('testimonial_') || n.type === 'referral_received') return '/feedback'
  return null
}

async function markAllRead() {
  try {
    await api.post('/notifications/read-all')
    notifications.value.forEach(n => { if (!n.read_at) n.read_at = new Date().toISOString() })
    unreadCount.value = 0
  } catch {}
}

function notifMessage(n) {
  const d = n.data || {}
  if (n.type === 'message_received') {
    return t('notif.messageReceived', { name: d.sender_name, project: d.project_title, excerpt: d.excerpt })
  }
  if (n.type === 'task_pending_review') return t('notif.taskPendingReview', { title: d.task_title })
  if (n.type === 'task_approved') return t('notif.taskApproved', { title: d.task_title })
  if (n.type === 'task_rejected') {
    return d.comment
      ? t('notif.taskRejectedComment', { title: d.task_title, comment: d.comment })
      : t('notif.taskRejected', { title: d.task_title })
  }
  if (n.type === 'invoice_sent') return t('notif.invoiceSent', { number: d.invoice_number })
  if (n.type === 'invoice_paid') return t('notif.invoicePaid', { number: d.invoice_number })
  if (n.type === 'invitation_accepted') return t('notif.invitationAccepted', { company: d.company_name, name: d.actor_name })
  if (n.type === 'passkey_link_used') return t('notif.passkeyLinkUsed', { name: d.actor_name })
  if (n.type === 'own_passkey_added') return t('notif.ownPasskeyAdded', { device: d.device })
  if (n.type === 'passkey_added') return t('notif.passkeyAdded', { name: d.actor_name, device: d.device })
  if (n.type === 'own_email_changed') return t('notif.ownEmailChanged', { email: d.email })
  if (n.type === 'email_changed') return t('notif.emailChanged', { name: d.actor_name, old: d.old_email, email: d.email })
  if (n.type === 'login_help') return t('notif.loginHelp', { name: d.company ? `${d.actor_name}・${d.company}` : d.actor_name, email: d.email })
  if (n.type === 'own_password_changed') return t('notif.ownPasswordChanged')
  if (n.type === 'call_scheduled') {
    return t('notif.callScheduled', { host: d.host_name, at: formatDate(d.scheduled_at) })
  }
  if (n.type === 'subscription_created') return t('notif.subscriptionCreated', { name: d.subscription_name })
  if (n.type === 'subscription_started') return t('notif.subscriptionStarted', { name: d.subscription_name })
  if (n.type === 'subscription_canceled') return t('notif.subscriptionCanceled', { name: d.subscription_name })
  if (n.type === 'subscription_payment_failed') {
    return t('notif.subscriptionPaymentFailed', {
      name: d.subscription_name,
      amount: formatMoney(d.amount, { currency: d.currency || 'CAD' }),
    })
  }
  if (n.type === 'subscription_amount_changed') {
    const amount = formatMoney(d.amount, { currency: d.currency || 'CAD' })
    return d.effective_at
      ? t('notif.subscriptionAmountChanged', {
        name: d.subscription_name,
        amount,
        date: new Date(d.effective_at).toLocaleDateString(activeDateLocale(), { year: 'numeric', month: 'short', day: 'numeric' }),
      })
      : t('notif.subscriptionAmountChangedNext', { name: d.subscription_name, amount })
  }
  if (n.type === 'subscription_bank_failed') {
    return t(auth.isDeveloper ? 'notif.subscriptionBankFailedDeveloper' : 'notif.subscriptionBankFailed', { name: d.subscription_name })
  }
  const req = { title: d.request_title, company: d.company_name, name: d.actor_name, excerpt: d.excerpt, rating: d.rating }
  if (n.type === 'request_created') return t('notif.requestCreated', req)
  if (n.type === 'request_started') return t('notif.requestStarted', req)
  if (n.type === 'request_delivered') return t('notif.requestDelivered', req)
  if (n.type === 'request_revision') return t('notif.requestRevision', req)
  if (n.type === 'request_approved') return d.rating ? t('notif.requestApprovedRating', req) : t('notif.requestApproved', req)
  if (n.type === 'request_comment') return t('notif.requestComment', req)
  if (n.type === 'request_on_hold') return t('notif.requestOnHold', req)
  if (n.type === 'request_cancelled') return t('notif.requestCancelled', req)
  if (n.type === 'queue_paused') return t('notif.queuePaused', req)
  if (n.type === 'queue_resumed') return t('notif.queueResumed', req)
  if (n.type === 'testimonial_received') return t('notif.testimonialReceived', req)
  if (n.type === 'testimonial_updated') return t('notif.testimonialUpdated', req)
  if (n.type === 'testimonial_deleted') return t('notif.testimonialDeleted', req)
  if (n.type === 'referral_received') return t('notif.referralReceived', { company: d.company_name, name: d.referred_name })
  return d.message || d.body || n.type
}

function formatDate(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString(activeDateLocale())
}

function handleClickOutside(e) {
  if (bellRef.value && !bellRef.value.contains(e.target)) {
    showNotifications.value = false
  }
  if (navRef.value && !navRef.value.contains(e.target)) {
    showMenu.value = false
  }
}

/*
 * スマホの通知から開いたとき（URL に ?notif=ID が付く）。Service Worker からは
 * API トークンが見えないので、既読はここで付ける。付けたら URL から外す。
 */
watch(() => route.query.notif, async (id) => {
  if (!id || !auth.isAuthenticated) return
  try { await api.patch(`/notifications/${id}/read`) } catch {}
  const { notif, ...rest } = route.query
  router.replace({ query: rest })
  await loadNotifications()
}, { immediate: true })

onMounted(async () => {
  await loadNotifications()
  document.addEventListener('click', handleClickOutside)
})

onUnmounted(() => {
  document.removeEventListener('click', handleClickOutside)
})

async function logout() {
  // 確認用アカウントのタブ: そのタブのログインだけを終える（同じブラウザの developer のログインはそのまま）。
  const testing = !!auth.testingAs
  await auth.logout()
  router.push(testing ? '/test-login' : '/login')
}
</script>
