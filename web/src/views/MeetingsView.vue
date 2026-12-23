<template>
  <div class="max-w-6xl mx-auto px-4 py-8">
    <h1 class="text-2xl font-bold text-gray-800 mb-6">{{ t('nav.meetings') }}</h1>
    <div v-if="loading" class="bg-white rounded-xl shadow text-gray-400 text-sm p-6 text-center">…</div>
    <MeetingsBoard v-else page :meetings="meetings" :channels="channels" @changed="loadMeetings" />
  </div>
</template>

<script setup>
/*
 * 上のメニューの「ミーティング」のページ（/meetings。§32-2）。
 * メッセージの画面の「ミーティング」の窓（MeetingsPanel.vue）と同じ中身（MeetingsBoard.vue）を、ページとして出す。
 * どの画面からでも、相手を選んで始める・予約する・進行中と予定に入る・最近の記録を見る、ができる。
 */
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../stores/auth'
import api from '../api'
import { fetchMyMeetings } from '../services/meetings'
import MeetingsBoard from '../components/meeting/MeetingsBoard.vue'

const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()

const loading = ref(true)
const meetings = ref([])
const channels = ref([])

async function loadMeetings() {
  try {
    meetings.value = await fetchMyMeetings()
  } catch {
    // 取れなくても、前の一覧のまま。次の周期で取り直す。
  }
}

async function loadChannels() {
  try {
    const res = await api.get('/conversations')
    channels.value = res.data?.data || []
  } catch {
    // 同上。
  }
}

let meetingTimer = null
let channelTimer = null
onMounted(async () => {
  // 「この顧客として見る」の間は、ミーティングを使えない（メッセージの画面と同じ。メニューにも出していない）。
  if (auth.viewingAs) { router.replace('/messages'); return }
  await Promise.all([loadMeetings(), loadChannels()])
  loading.value = false
  // 相手が始めたら「参加」がすぐ出るように、短い間隔で見る（メッセージの画面と同じ間隔）。
  meetingTimer = setInterval(() => { if (document.visibilityState === 'visible') loadMeetings() }, 15000)
  channelTimer = setInterval(() => { if (document.visibilityState === 'visible') loadChannels() }, 60000)
})
onBeforeUnmount(() => { clearInterval(meetingTimer); clearInterval(channelTimer) })
</script>
