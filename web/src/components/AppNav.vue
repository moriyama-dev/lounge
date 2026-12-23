<template>
  <nav ref="navRef"
    class="bg-white/85 backdrop-blur border-b border-mist px-4 sm:px-6 py-3 flex justify-between items-center gap-3 sm:gap-4 sticky top-0 z-40"
    style="box-shadow: 0 8px 20px rgba(16,35,58,0.05)">
    <!-- 幅が足りないときに縮むのは、右側の名前だけ（「…」で切れる）。メニューは縮めない（縮めると右側のベルや名前に重なる）。 -->
    <div class="flex items-center gap-6 xl:gap-8 shrink-0">
      <router-link :to="auth.isClient ? '/client/dashboard' : '/dashboard'" class="flex items-center gap-2.5 shrink-0">
        <img src="/logo.png" alt="Takumi" class="h-8 w-8 object-contain shrink-0" />
        <span class="font-serif text-xl font-semibold tracking-tight text-ink leading-none whitespace-nowrap">Takumi<span class="text-gold hidden sm:inline"> Web Services</span></span>
      </router-link>
      <!-- Inline menu: only when there is room. Narrower widths use the hamburger.
           管理人は項目が多く、xl（1280px）では右側のベル・名前と重なるので 2xl（1536px）から横に並べる。
           まれに使うもの（イメージ・推薦・紹介・SNS Service）は「その他」の中。 -->
      <div class="hidden gap-5 items-center" :class="bp.inline">
        <router-link v-for="l in primaryLinks" :key="l.to" :to="l.to" active-class="text-indigo-600 font-medium"
          class="relative inline-flex items-center gap-1 text-sm text-gray-600 hover:text-indigo-600 transition whitespace-nowrap">{{ l.icon }}{{ t(l.key) }}<span v-if="l.to === '/messages' && messageUnread > 0"
            class="min-w-[1.125rem] h-[1.125rem] px-1 rounded-full bg-red-600 text-white text-[11px] font-bold leading-none inline-flex items-center justify-center"
            :aria-label="t('nav.unreadMessages', { n: messageUnread })">{{ messageUnread > 99 ? '99+' : messageUnread }}</span><span v-if="l.to === '/meetings' && meetingLive > 0"
            class="meeting-live-dot shrink-0 ml-0.5" role="img" :title="t('meeting.liveNow')" :aria-label="t('meeting.liveNow')" data-test="nav-meeting-live"></span></router-link>
        <!-- まれに使うものは「その他」にまとめる（項目を減らす・右側のベルや言語の切り替えと重ならないように） -->
        <!-- 外枠を flex にし、▾ は行の高さに影響しない小さな字にして、ほかの項目と文字の高さをそろえる -->
        <div v-if="hasMore" class="relative flex items-center" ref="moreRef">
          <button type="button" @click="showMore = !showMore" :aria-expanded="showMore" aria-haspopup="true"
            class="inline-flex items-center gap-1 text-sm hover:text-indigo-600 transition whitespace-nowrap cursor-pointer focus:outline-none"
            :class="moreActive ? 'text-indigo-600 font-medium' : 'text-gray-600'"><span>{{ t("nav.more") }}</span><span aria-hidden="true" class="text-[10px] leading-none">▾</span></button>
          <div v-if="showMore"
            class="absolute left-0 top-8 min-w-[11rem] bg-white rounded-xl shadow-lg border z-50 py-1 flex flex-col">
            <router-link v-for="l in moreLinks" :key="l.to" :to="l.to" @click="showMore = false"
              active-class="text-indigo-600 font-medium"
              class="px-4 py-2 text-sm text-gray-600 hover:text-indigo-600 hover:bg-gray-50 transition whitespace-nowrap">{{ t(l.key) }}</router-link>
            <!-- 別のアプリ（SNS Service）を新しいタブで開く。設定のある環境でだけ出る。 -->
            <button v-if="auth.user?.sns_service" type="button" @click="openSnsService"
              class="px-4 py-2 text-sm text-left text-gray-600 hover:text-indigo-600 hover:bg-gray-50 transition whitespace-nowrap cursor-pointer">{{ t("nav.snsService") }} ↗</button>
          </div>
        </div>
      </div>
    </div>
    <div class="flex items-center gap-3 sm:gap-4 min-w-0">
      <!-- Notification Bell -->
      <div class="relative shrink-0" ref="bellRef">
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
              <div class="text-xs text-gray-400 mt-1">{{ formatDateTime(n.created_at) }}</div>
            </div>
          </div>
          <router-link to="/settings/notifications" @click="showNotifications = false"
            class="block px-4 py-2.5 border-t text-xs text-center text-indigo-500 hover:bg-gray-50">
            📱 {{ t("notif.settingsLink") }}
          </router-link>
        </div>
      </div>

      <div class="hidden sm:block shrink-0"><LangSwitch /></div>
      <router-link to="/settings/passkeys" :title="t('nav.passkeys')"
        class="hidden sm:block min-w-0 text-sm text-gray-700 hover:text-indigo-600 font-medium truncate max-w-[8rem] lg:max-w-[12rem]">{{ auth.user?.name }}</router-link>
      <button @click="logout" class="text-sm text-gray-400 hover:text-red-500 transition whitespace-nowrap shrink-0 cursor-pointer">{{ t("nav.logout") }}</button>

      <!-- Hamburger: collapses the menu below the breakpoint so the bar never overflows -->
      <button v-if="navLinks.length" @click="toggleMenu" :class="bp.collapsed"
        class="text-2xl leading-none text-gray-600 hover:text-indigo-600 transition shrink-0 cursor-pointer focus:outline-none"
        :aria-expanded="showMenu" aria-label="Menu"><span class="relative inline-block">☰<span v-if="messageUnread > 0"
          class="absolute -top-0.5 -right-1 w-2.5 h-2.5 rounded-full bg-red-600 ring-2 ring-white" aria-hidden="true"></span></span></button>
    </div>

    <!-- Collapsed menu panel (below the breakpoint) -->
    <div v-if="showMenu" :class="bp.collapsed"
      class="absolute top-full left-0 right-0 bg-white border-b border-mist flex flex-col px-4 sm:px-6 py-2"
      style="box-shadow: 0 8px 20px rgba(16,35,58,0.05)">
      <router-link v-for="l in primaryLinks" :key="l.to" :to="l.to" @click="showMenu = false"
        active-class="text-indigo-600 font-medium"
        class="flex items-center gap-2 text-sm text-gray-600 hover:text-indigo-600 transition py-2">{{ l.icon }}{{ t(l.key) }}<span v-if="l.to === '/messages' && messageUnread > 0"
          class="min-w-[1.125rem] h-[1.125rem] px-1 rounded-full bg-red-600 text-white text-[11px] font-bold leading-none inline-flex items-center justify-center"
          :aria-label="t('nav.unreadMessages', { n: messageUnread })">{{ messageUnread > 99 ? '99+' : messageUnread }}</span><span v-if="l.to === '/meetings' && meetingLive > 0"
          class="meeting-live-dot shrink-0" role="img" :title="t('meeting.liveNow')" :aria-label="t('meeting.liveNow')"></span></router-link>
      <!-- まれに使うものは「その他」を押すと開く -->
      <template v-if="hasMore">
        <button type="button" @click="showMoreMobile = !showMoreMobile" :aria-expanded="showMoreMobile"
          class="flex justify-between items-center text-sm text-left hover:text-indigo-600 transition py-2 cursor-pointer focus:outline-none"
          :class="moreActive ? 'text-indigo-600 font-medium' : 'text-gray-600'">
          <span>{{ t("nav.more") }}</span><span aria-hidden="true">{{ showMoreMobile ? "▴" : "▾" }}</span>
        </button>
        <div v-if="showMoreMobile" class="flex flex-col pl-4 ml-1 border-l-2 border-mist">
          <router-link v-for="l in moreLinks" :key="l.to" :to="l.to" @click="showMenu = false"
            active-class="text-indigo-600 font-medium"
            class="text-sm text-gray-600 hover:text-indigo-600 transition py-2">{{ t(l.key) }}</router-link>
          <button v-if="auth.user?.sns_service" type="button" @click="openSnsService"
            class="text-sm text-left text-gray-600 hover:text-indigo-600 transition py-2 cursor-pointer">{{ t("nav.snsService") }} ↗</button>
        </div>
      </template>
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
import LangSwitch from './LangSwitch.vue'
import { notifMessage as notifMessageOf, notifPath as notifPathOf, formatDateTime } from '../services/notifications'
import { fetchMyMeetings } from '../services/meetings'
import api from '../api'

const { t, locale } = useI18n()
const auth = useAuthStore()
const router = useRouter()
const route = useRoute()
const unreadCount = ref(0)
const messageUnread = ref(0) // メッセージの未読の合計（「なんでも相談」とプロジェクトのやり取り）
const meetingLive = ref(0) // 自分が呼ばれている、進行中のミーティングの数（あれば「ミーティング」に緑の点）
const notifications = ref([])
const showNotifications = ref(false)
const bellRef = ref(null)
const navRef = ref(null)
const showMenu = ref(false)
const moreRef = ref(null)
const showMore = ref(false) // パソコンの幅の「その他」
const showMoreMobile = ref(false) // ☰ の中の「その他」

// メニュー項目はロールごとに1か所で定義し、横並びと折りたたみの両方で使う。
const navLinks = computed(() => {
  // ミーティング（§32）。メッセージと料金の間に置く（2026-12-22 から）。開くのは /meetings のページ。
  // 「この顧客として見る」の間は出さない（メッセージの画面のボタンと同じ。閲覧専用で、始めることも入ることもできない）。
  const meeting = auth.viewingAs ? [] : [{ to: '/meetings', key: 'nav.meetings' }]
  if (auth.isDeveloper) return [
    { to: '/dashboard', key: 'nav.dashboard' },
    { to: '/companies', key: 'nav.companies' },
    { to: '/clients', key: 'nav.clients' },
    { to: '/requests', key: 'nav.requests' },
    { to: '/projects', key: 'nav.projects' },
    { to: '/messages', key: 'nav.messages' },
    ...meeting,
    { to: '/billing', key: 'nav.billing' },
    // 「ログインの設定」への入口。名前を押すと開くことに気づきにくいため、管理人にだけメニューにも出す。
    // 「この顧客として見る」の間は auth.user が顧客になるので、顧客と同じく出ない。
    { to: '/settings/passkeys', key: 'nav.settings', icon: '⚙ ' },
    // ここから下は「その他」の中（顧客のメニューと同じ並び）。
    { to: '/boards', key: 'nav.boards', more: true },
    { to: '/feedback', key: 'nav.feedback', more: true },
  ]
  if (auth.isClient) return [
    { to: '/client/dashboard', key: 'nav.dashboard' },
    { to: '/requests', key: 'nav.requests' },
    { to: '/projects', key: 'nav.projects' },
    { to: '/messages', key: 'nav.messages' },
    ...meeting,
    { to: '/billing', key: 'nav.billing' },
    // ここから下は「その他」の中（まれに使うもの）。イメージは各プロジェクトのタブからも開ける。
    { to: '/boards', key: 'nav.boards', more: true },
    { to: '/feedback', key: 'nav.feedback', more: true },
  ]
  return []
})
const primaryLinks = computed(() => navLinks.value.filter((l) => !l.more))
const moreLinks = computed(() => navLinks.value.filter((l) => l.more))
const hasMore = computed(() => moreLinks.value.length > 0)
// SNS Service（別のアプリ）も「その他」の中に入れる。
// 今いる画面が「その他」の中のものなら、「その他」に色を付ける（どこにいるか分かるように）。
const moreActive = computed(() => moreLinks.value.some((l) => route.path === l.to || route.path.startsWith(l.to + '/')))

// SNS Service（別のアプリ）を新しいタブで開く。入場券は押すたびにサーバーが作る（60 秒・一度きり）。
// 通信を待ってから window.open するとブラウザがポップアップとして止めるので、先に空のタブを開き、
// URL が届いたらそこへ移動させる。タブを開けなかった環境（アプリ内ブラウザなど）では同じタブで開く。
async function openSnsService() {
  showMenu.value = false
  showMore.value = false
  const tab = window.open('', '_blank')
  try {
    const { data } = await api.post('/sns-service/launch', { locale: locale.value })
    if (tab) {
      tab.opener = null
      tab.location.replace(data.url)
    } else {
      window.location.assign(data.url)
    }
  } catch (e) {
    tab?.close()
    // 「この顧客として見る」の間の 403 は、api/index.js が「閲覧専用」と出すのでここでは何もしない。
    if (!e.response?.data?.view_as) alert(t('nav.snsServiceFailed'))
  }
}

// Tailwind が拾えるように、クラス名は省略せずに書く。
const bp = computed(() => auth.isDeveloper
  ? { inline: '2xl:flex', collapsed: '2xl:hidden' }
  : { inline: 'xl:flex', collapsed: 'xl:hidden' })

function toggleMenu() {
  showMenu.value = !showMenu.value
  // 「その他」の中の画面にいるときは、開いた状態で見せる。
  if (showMenu.value) showMoreMobile.value = moreActive.value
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

/*
 * メッセージの未読の合計。メッセージの画面と同じ /conversations の unread を足す（読んだことにはしない）。
 * 画面を移るたび・メッセージを読んだとき（lounge:messages-read）・表示中は 60 秒ごとに数え直す。
 */
let unreadBusy = false
async function loadMessageUnread() {
  if (!auth.isAuthenticated || unreadBusy) return
  unreadBusy = true
  try {
    const res = await api.get('/conversations')
    messageUnread.value = (res.data?.data || []).reduce((n, c) => n + (c.unread || 0), 0)
  } catch {} finally { unreadBusy = false }
}

/*
 * 進行中のミーティングの数。メッセージの画面と同じ /meetings を見る（未読と同じく、画面を移るたび・表示中は 60 秒ごと）。
 * 着信そのもの（鳴らす）は IncomingCallToast が別に見ている。こちらは「今、進行中のものがある」と気づくための点だけ。
 */
let liveBusy = false
async function loadMeetingLive() {
  if (!auth.isAuthenticated || auth.viewingAs || liveBusy) return
  liveBusy = true
  try {
    meetingLive.value = (await fetchMyMeetings()).filter((c) => c.status === 'live').length
  } catch {} finally { liveBusy = false }
}
watch(() => route.path, () => { loadMessageUnread(); loadMeetingLive() })
let unreadTimer = null
const onMessagesRead = () => loadMessageUnread()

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
  return notifPathOf(n, { isClient: auth.isClient })
}

async function markAllRead() {
  try {
    await api.post('/notifications/read-all')
    notifications.value.forEach(n => { if (!n.read_at) n.read_at = new Date().toISOString() })
    unreadCount.value = 0
  } catch {}
}

function notifMessage(n) {
  return notifMessageOf(n, t, { isDeveloper: auth.isDeveloper })
}


function handleClickOutside(e) {
  if (bellRef.value && !bellRef.value.contains(e.target)) {
    showNotifications.value = false
  }
  if (moreRef.value && !moreRef.value.contains(e.target)) {
    showMore.value = false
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
  window.addEventListener('lounge:messages-read', onMessagesRead)
  loadMessageUnread()
  loadMeetingLive()
  unreadTimer = setInterval(() => {
    if (document.visibilityState !== 'visible') return
    loadMessageUnread()
    loadMeetingLive()
  }, 60000)
})

onUnmounted(() => {
  document.removeEventListener('click', handleClickOutside)
  window.removeEventListener('lounge:messages-read', onMessagesRead)
  clearInterval(unreadTimer)
})

async function logout() {
  // 確認用アカウントのタブ: そのタブのログインだけを終える（同じブラウザの developer のログインはそのまま）。
  const testing = !!auth.testingAs
  await auth.logout()
  router.push(testing ? '/test-login' : '/login')
}
</script>
