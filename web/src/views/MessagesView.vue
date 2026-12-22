<template>
  <div class="max-w-6xl mx-auto px-4 py-8">
    <h1 class="text-2xl font-bold text-gray-800 mb-6">{{ t("messages.title") }}</h1>

    <!-- スマホの幅では、一覧とやり取りを 1 つずつ見せる（横に並べると入力欄が狭すぎる）。 -->
    <div class="flex gap-4 h-[calc(100dvh-12rem)] min-h-[28rem]">
      <!-- 一覧：なんでも相談 ＋ プロジェクト -->
      <nav class="w-full md:w-72 shrink-0 bg-white rounded-xl shadow overflow-y-auto"
        :class="selected ? 'hidden md:block' : 'block'">
        <div v-if="loadingList" class="text-gray-400 text-sm p-4 text-center">…</div>
        <template v-else>
          <div class="px-4 pt-4 pb-1 text-[11px] font-semibold tracking-wide text-gray-400 uppercase">{{ t("messages.dmSection") }}</div>
          <button v-for="c in dms" :key="c.key" type="button" @click="select(c)"
            class="w-full text-left px-4 py-2.5 flex items-start gap-3 hover:bg-gray-50 transition cursor-pointer"
            :class="selected?.key === c.key ? 'bg-indigo-50 border-l-4 border-l-indigo-500' : 'border-l-4 border-l-transparent'">
            <span class="text-lg leading-6 shrink-0">💬</span>
            <span class="min-w-0 flex-1">
              <span class="flex items-center gap-2">
                <span class="text-sm truncate" :class="c.unread ? 'font-bold text-gray-900' : 'font-medium text-gray-800'">{{ dmTitle(c) }}</span>
                <span v-if="c.unread" class="ml-auto shrink-0 min-w-5 h-5 px-1.5 rounded-full bg-red-600 text-white text-[11px] font-bold flex items-center justify-center">{{ c.unread }}</span>
              </span>
              <span class="block text-xs text-gray-400 truncate mt-0.5">{{ lastLine(c) || dmSubtitle(c) }}</span>
            </span>
          </button>
          <div v-if="isDeveloper && dms.length === 0" class="px-4 py-2 text-xs text-gray-400">{{ t("messages.noClients") }}</div>

          <div class="px-4 pt-5 pb-1 text-[11px] font-semibold tracking-wide text-gray-400 uppercase">{{ t("messages.projectSection") }}</div>
          <button v-for="p in projects" :key="p.key" type="button" @click="select(p)"
            class="w-full text-left px-4 py-2.5 flex items-start gap-3 hover:bg-gray-50 transition cursor-pointer"
            :class="selected?.key === p.key ? 'bg-indigo-50 border-l-4 border-l-indigo-500' : 'border-l-4 border-l-transparent'">
            <span class="text-gray-400 leading-6 shrink-0 w-5 text-center">#</span>
            <span class="min-w-0 flex-1">
              <span class="flex items-center gap-2">
                <span class="text-sm truncate" :class="p.unread ? 'font-bold text-gray-900' : 'font-medium text-gray-800'">{{ p.title }}</span>
                <span v-if="p.unread" class="ml-auto shrink-0 min-w-5 h-5 px-1.5 rounded-full bg-red-600 text-white text-[11px] font-bold flex items-center justify-center">{{ p.unread }}</span>
              </span>
              <span class="block text-xs text-gray-400 truncate mt-0.5">{{ lastLine(p) || p.subtitle }}</span>
            </span>
          </button>
          <div v-if="projects.length === 0" class="px-4 py-2 pb-4 text-xs text-gray-400">{{ t("messages.noProjects") }}</div>
        </template>
      </nav>

      <!-- やり取り -->
      <section class="flex-1 min-w-0 flex-col bg-white rounded-xl shadow overflow-hidden"
        :class="selected ? 'flex' : 'hidden md:flex'">
        <div v-if="!selected" class="flex-1 flex items-center justify-center text-gray-400">
          <div class="text-center">
            <div class="text-4xl mb-2">💬</div>
            <p class="text-sm">{{ t("messages.selectConversation") }}</p>
          </div>
        </div>

        <template v-else>
          <div class="px-4 md:px-5 py-3 border-b flex items-center gap-3">
            <button v-if="channels.length > 1" type="button" @click="backToList"
              class="md:hidden shrink-0 text-sm text-indigo-600 hover:text-indigo-800 cursor-pointer">← {{ t("messages.backToList") }}</button>
            <div class="min-w-0">
              <div class="font-semibold text-gray-800 truncate">
                <span v-if="selected.kind === 'dm'">💬 </span><span v-else class="text-gray-400"># </span>{{ selected.kind === 'dm' ? dmTitle(selected) : selected.title }}
              </div>
              <div class="text-xs text-gray-400 truncate">{{ selected.kind === 'dm' ? dmSubtitle(selected) : selected.subtitle }}</div>
            </div>
          </div>
          <MessageChannel :channel="selected" :projects="projects" @read="markRead" @posted="loadList" />
        </template>
      </section>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import api from '../api'
import { useAuthStore } from '../stores/auth'
import MessageChannel from '../components/messages/MessageChannel.vue'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const isDeveloper = computed(() => auth.isDeveloper)

const channels = ref([])
const loadingList = ref(true)
const selectedKey = ref(null)

const dms = computed(() => {
  const list = channels.value.filter((c) => c.kind === 'dm')
  if (!isDeveloper.value) return list
  // developer：未読があるもの → 最近やり取りしたもの → 名前の順。
  return [...list].sort((a, b) =>
    (b.unread > 0) - (a.unread > 0)
    || new Date(b.last?.created_at || 0) - new Date(a.last?.created_at || 0)
    || (a.title || '').localeCompare(b.title || ''))
})
const projects = computed(() => channels.value.filter((c) => c.kind === 'project'))
const selected = computed(() => channels.value.find((c) => c.key === selectedKey.value) || null)

function dmTitle(c) {
  if (!isDeveloper.value) return t('messages.dmTitle')
  return c.deactivated ? t('common.formerMember', { name: c.title }) : c.title
}

function dmSubtitle(c) {
  if (!isDeveloper.value) return t('messages.dmSubtitleClient')
  return [c.subtitle, t('messages.dmSubtitleDev')].filter(Boolean).join(' · ')
}

function lastLine(c) {
  if (!c.last) return ''
  if (c.last.kind === 'moved') return t('messages.movedShort')
  const who = c.last.mine ? t('messages.you') : c.last.user_name
  return `${who}: ${c.last.excerpt}`
}

async function loadList() {
  try {
    const res = await api.get('/conversations')
    channels.value = res.data?.data || []
  } catch {
    // 一覧が読めなくても、開いているやり取りはそのまま。
  } finally {
    loadingList.value = false
  }
}

function keyFromQuery() {
  if (route.query.dm) return `dm:${route.query.dm}`
  if (route.query.project) return `project:${route.query.project}`
  return null
}

function pickInitial() {
  const fromLink = keyFromQuery()
  if (fromLink && channels.value.some((c) => c.key === fromLink)) return fromLink
  // 顧客は、まず「なんでも相談」を開いておく（何も選ばれていない空の画面を出さない）。
  if (!isDeveloper.value) return dms.value[0]?.key || null
  // developer：パソコンの幅なら未読のあるものを開く。スマホの幅は一覧から。
  const wide = window.matchMedia?.('(min-width: 768px)').matches
  return wide ? (channels.value.find((c) => c.unread > 0)?.key || null) : null
}

function select(c) {
  selectedKey.value = c.key
  const [kind, id] = c.key.split(':')
  const query = kind === 'dm' ? { dm: id } : { project: id }
  if (route.query.dm !== query.dm || route.query.project !== query.project) router.replace({ query })
}

function backToList() {
  selectedKey.value = null
  router.replace({ query: {} })
}

function markRead(key) {
  const c = channels.value.find((x) => x.key === key)
  if (c) c.unread = 0
  // 上のメニューの「メッセージ」の未読の数を数え直してもらう（AppNav）。
  window.dispatchEvent(new Event('lounge:messages-read'))
}

let timer = null
onMounted(async () => {
  await loadList()
  selectedKey.value = pickInitial()
  timer = setInterval(() => { if (document.visibilityState === 'visible') loadList() }, 30000)
})
onBeforeUnmount(() => clearInterval(timer))

// この画面を開いたまま、別の通知を押したとき。
watch(() => [route.query.dm, route.query.project], () => {
  const key = keyFromQuery()
  if (key && key !== selectedKey.value && channels.value.some((c) => c.key === key)) selectedKey.value = key
})
</script>
