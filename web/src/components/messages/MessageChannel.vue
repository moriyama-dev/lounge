<template>
  <div class="relative flex-1 min-h-0 flex flex-col" @dragover.prevent="dragging = canPost" @dragleave.self="dragging = false" @drop.prevent="onDrop">
    <div ref="threadEl" class="flex-1 overflow-y-auto p-3 md:p-5" @scroll="onScroll">
      <div v-if="loading" class="text-center text-gray-400 text-sm py-8">…</div>
      <div v-else-if="loadError" class="text-center text-red-600 text-sm py-8">{{ t('messages.loadFailed') }}</div>

      <template v-else>
        <!-- 空のとき：何を書けばいいかを伝える -->
        <div v-if="messages.length === 0" class="max-w-md mx-auto text-center py-10">
          <div class="text-4xl mb-3">💬</div>
          <p class="text-sm text-gray-600 leading-relaxed">{{ emptyText }}</p>
        </div>

        <div class="space-y-5">
          <template v-for="(msg, i) in messages" :key="msg.id">
            <div v-if="i === dividerIndex" class="flex items-center gap-3 text-xs font-semibold text-amber-800">
              <span class="flex-1 h-px bg-gold"></span>{{ t('messages.newDivider') }}<span class="flex-1 h-px bg-gold"></span>
            </div>
            <MessageItem :msg="msg" :me="me" :is-developer="isDeveloper" :last-read-id="lastReadId" :limits="limits"
              :can-request="requestCompanies.length > 0" :can-move="moveOptions.length > 0"
              @reply="startReply" @changed="replaceMessage" @to-request="openRequest" @move="openMove" @refresh="refresh" />
          </template>
        </div>
      </template>
    </div>

    <!-- 新着へ／最新へ -->
    <button v-if="showJump" type="button" @click="scrollToBottom(true)"
      class="absolute left-1/2 -translate-x-1/2 bottom-28 z-10 bg-ink text-white text-xs rounded-full px-4 py-2 shadow-lg cursor-pointer">
      {{ hasUnseen ? t('messages.jumpNew') : t('messages.jumpLatest') }}
    </button>

    <!-- ドラッグ中 -->
    <div v-if="dragging" class="absolute inset-2 z-20 border-2 border-dashed border-indigo-400 bg-indigo-50/80 rounded-xl flex items-center justify-center text-indigo-700 text-sm pointer-events-none">
      {{ t('messages.dropHere') }}
    </div>

    <div class="border-t p-3 md:p-4">
      <p v-if="notice" class="text-xs text-green-700 mb-2">
        {{ notice.text }}
        <router-link v-if="notice.to" :to="notice.to" class="underline ml-1">{{ t('messages.open') }}</router-link>
      </p>
      <div v-if="!canPost && !loading" class="text-sm text-gray-500 text-center py-2">{{ t('messages.closed') }}</div>
      <template v-else>
        <div v-if="replyTo" class="flex items-center justify-between gap-2 text-xs text-gray-600 bg-gray-50 rounded-lg px-3 py-1.5 mb-2">
          <span class="truncate">↩ {{ t('messages.replyingTo', { name: personName(replyTo.user, t) }) }}：{{ excerpt(replyTo.body) }}</span>
          <button type="button" @click="replyTo = null" class="text-gray-400 hover:text-gray-700 cursor-pointer" :aria-label="t('common.cancel')">✕</button>
        </div>
        <MessageComposer ref="composer" :placeholder="placeholder" :draft-user="draftUser" :draft-key="key"
          :limits="limits" :send="send" />
      </template>
    </div>

    <!-- プロジェクトへ移す（developer） -->
    <div v-if="moving" class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4" @click.self="moving = null">
      <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6">
        <h2 class="font-serif text-lg font-semibold text-ink mb-2">{{ t('messages.moveTitle') }}</h2>
        <p class="text-sm text-gray-600 mb-4">{{ t('messages.moveLead') }}</p>
        <div v-if="moveOptions.length === 0" class="text-sm text-gray-500 mb-4">{{ t('messages.moveNoProjects') }}</div>
        <select v-else v-model="moveTarget" class="w-full border rounded-lg px-3 py-2 mb-4 focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option v-for="p in moveOptions" :key="p.id" :value="p.id">{{ p.title }}（{{ p.subtitle }}）</option>
        </select>
        <p v-if="moveError" class="text-sm text-red-600 mb-3">{{ moveError }}</p>
        <div class="flex justify-end gap-2">
          <button type="button" @click="moving = null" class="px-4 py-2 border rounded-lg text-sm text-gray-600 cursor-pointer">{{ t('common.cancel') }}</button>
          <button type="button" :disabled="!moveTarget || moveBusy" @click="confirmMove"
            class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm hover:bg-indigo-700 disabled:opacity-40 cursor-pointer">{{ t('messages.moveConfirm') }}</button>
        </div>
      </div>
    </div>

    <RequestFormModal v-if="requestFrom" :companies="requestCompanies" :company-id="requestCompanies[0]?.id"
      :project-id="channel.kind === 'project' ? channel.id : null"
      :preset-title="firstLine(requestFrom.body)" :preset-description="requestFrom.body"
      @close="requestFrom = null" @saved="onRequestSaved" />
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '../../api'
import { useAuthStore } from '../../stores/auth'
import { personName } from '../../services/people'
import { channelBase, channelKey, DEFAULT_LIMITS } from '../../services/messages'
import MessageItem from './MessageItem.vue'
import MessageComposer from './MessageComposer.vue'
import RequestFormModal from '../RequestFormModal.vue'

const props = defineProps({
  // { kind: 'project' | 'dm', id, title, subtitle, companies?: [{id,name}], company_id? }
  channel: { type: Object, required: true },
  // developer が「プロジェクトへ移す」で選べる先（会話の一覧のプロジェクトの行）
  projects: { type: Array, default: () => [] },
})
const emit = defineEmits(['read', 'posted'])
const { t } = useI18n()
const auth = useAuthStore()

const POLL_MS = 15000
const messages = ref([])
const limits = ref(DEFAULT_LIMITS)
const canPost = ref(true)
const loading = ref(true)
const loadError = ref(false)
const lastReadId = ref(0)
const threadEl = ref(null)
const composer = ref(null)
const replyTo = ref(null)
const dragging = ref(false)
const showJump = ref(false)
const hasUnseen = ref(false)
const notice = ref(null)
const moving = ref(null)
const moveTarget = ref(null)
const moveBusy = ref(false)
const moveError = ref('')
const requestFrom = ref(null)

const me = computed(() => auth.user?.id ?? null)
const isDeveloper = computed(() => auth.isDeveloper)
const key = computed(() => channelKey(props.channel))
// 「この顧客として見る」の間は書きかけを残さない（その人の端末ではないため）。
const draftUser = computed(() => (auth.viewingAs ? null : me.value))

const placeholder = computed(() => props.channel.kind === 'dm'
  ? (isDeveloper.value ? t('messages.placeholderDmDev', { name: props.channel.title }) : t('messages.placeholderDm'))
  : t('messages.placeholderProject'))
const emptyText = computed(() => props.channel.kind === 'dm'
  ? (isDeveloper.value ? t('messages.emptyDmDev', { name: props.channel.title }) : t('messages.emptyDm'))
  : t('messages.empty'))

// 「ここから新しいメッセージ」の線：開いたときに読んでいなかった、ほかの人の最初のメッセージの前。
const dividerIndex = computed(() => {
  const isNewTree = (m) => (m.kind === 'text' && m.id > lastReadId.value && m.user?.id !== me.value)
    || (m.replies || []).some(isNewTree)
  return messages.value.findIndex(isNewTree)
})

const moveOptions = computed(() => {
  const ids = (props.channel.companies || []).map((c) => c.id)
  return props.projects.filter((p) => ids.includes(p.company_id))
})

const requestCompanies = computed(() => props.channel.kind === 'dm'
  ? (props.channel.companies || [])
  : [{ id: props.channel.company_id, name: props.channel.subtitle }].filter((c) => c.id))

let timer = null

async function load({ first = false } = {}) {
  const wasNearBottom = nearBottom()
  const before = maxId(messages.value)
  try {
    const res = await api.get(`${channelBase(props.channel)}/messages`)
    const meta = res.data?.meta || {}
    if (first) lastReadId.value = meta.last_read_id || 0
    limits.value = { ...DEFAULT_LIMITS, ...meta }
    canPost.value = meta.can_post !== false
    messages.value = res.data?.data || []
    loadError.value = false
    emit('read', key.value)
  } catch {
    if (first) loadError.value = true
    return
  } finally {
    if (first) loading.value = false
  }
  await nextTick()
  if (first) {
    const firstNew = threadEl.value?.querySelector('[data-new="1"]')
    if (firstNew) firstNew.scrollIntoView({ block: 'center' })
    else scrollToBottom()
  } else if (maxId(messages.value) > before) {
    if (wasNearBottom) scrollToBottom()
    else { hasUnseen.value = true; showJump.value = true }
  }
}

function maxId(list) {
  let max = 0
  const walk = (ms) => ms.forEach((m) => { if (m.id > max) max = m.id; walk(m.replies || []) })
  walk(list)
  return max
}

function nearBottom() {
  const el = threadEl.value
  return !el || el.scrollHeight - el.scrollTop - el.clientHeight < 120
}

function scrollToBottom(smooth = false) {
  const el = threadEl.value
  if (!el) return
  el.scrollTo({ top: el.scrollHeight, behavior: smooth ? 'smooth' : 'auto' })
  showJump.value = false
  hasUnseen.value = false
}

function onScroll() {
  if (nearBottom()) { showJump.value = false; hasUnseen.value = false }
  else if (threadEl.value && threadEl.value.scrollHeight - threadEl.value.scrollTop - threadEl.value.clientHeight > 400) showJump.value = true
}

function startPolling() {
  stopPolling()
  timer = setInterval(() => {
    if (document.visibilityState === 'visible') load()
  }, POLL_MS)
}
function stopPolling() {
  if (timer) clearInterval(timer)
  timer = null
}
function onVisible() {
  if (document.visibilityState === 'visible' && !loading.value) load()
}

async function open() {
  loading.value = true
  loadError.value = false
  messages.value = []
  replyTo.value = null
  notice.value = null
  showJump.value = false
  await load({ first: true })
  startPolling()
}

watch(key, open)
onMounted(() => {
  open()
  document.addEventListener('visibilitychange', onVisible)
})
onBeforeUnmount(() => {
  stopPolling()
  document.removeEventListener('visibilitychange', onVisible)
})

async function send({ body, files }) {
  const base = `${channelBase(props.channel)}/messages`
  const parentId = replyTo.value?.id || null
  if (files.length) {
    const form = new FormData()
    form.append('body', body)
    if (parentId) form.append('parent_id', parentId)
    files.forEach((f) => form.append('files[]', f))
    await api.post(base, form)
  } else {
    await api.post(base, { body, parent_id: parentId })
  }
  replyTo.value = null
  notice.value = null
  emit('posted', key.value)
  await load()
  scrollToBottom()
}

function startReply(msg) {
  replyTo.value = msg
  composer.value?.focus()
}

function excerpt(text) {
  const s = (text || '').replace(/\s+/g, ' ')
  return s.length > 40 ? s.slice(0, 40) + '…' : s
}

function firstLine(text) {
  const line = (text || '').split('\n').find((l) => l.trim()) || ''
  return line.length > 80 ? line.slice(0, 80) : line
}

/** リアクション・編集の結果で、木の中の 1 通を入れ替える。 */
function replaceMessage(updated) {
  const swap = (list) => list.map((m) => (m.id === updated.id ? { ...updated, replies: updated.replies ?? m.replies } : { ...m, replies: swap(m.replies || []) }))
  messages.value = swap(messages.value)
}

function onDrop(e) {
  dragging.value = false
  if (!canPost.value) return
  composer.value?.addFiles(Array.from(e.dataTransfer?.files || []))
}

function openMove(msg) {
  moving.value = msg
  moveTarget.value = moveOptions.value[0]?.id || null
  moveError.value = ''
}

async function confirmMove() {
  moveBusy.value = true
  moveError.value = ''
  try {
    await api.post(`/messages/${moving.value.id}/move`, { project_id: moveTarget.value })
    const target = moveOptions.value.find((p) => p.id === moveTarget.value)
    moving.value = null
    notice.value = { text: t('messages.moved', { project: target?.title || '' }), to: `/messages?project=${target?.id}` }
    await load()
  } catch {
    moveError.value = t('messages.actionFailed')
  } finally {
    moveBusy.value = false
  }
}

function openRequest(msg) {
  requestFrom.value = msg
}

function onRequestSaved(req) {
  requestFrom.value = null
  notice.value = { text: t('messages.requestCreated'), to: req?.id ? `/requests/${req.id}` : '/requests' }
}

/** ミーティングの予定を作った・取り消した後。目印を出し直し、親には一覧（進行中・予定）を取り直してもらう。 */
async function refresh() {
  await load()
  emit('posted', key.value)
}

// 親（一覧の行が押されたとき）から入力欄へ。ミーティングを予約した後は、目印が出るように読み直す。
defineExpose({ focus: () => composer.value?.focus(), reload: () => load().then(() => scrollToBottom()) })
</script>
