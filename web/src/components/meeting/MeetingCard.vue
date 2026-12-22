<template>
  <div class="flex items-center gap-3 flex-wrap rounded-xl border px-3.5 py-2.5" :class="tone" :id="`msg-${msg.id}`">
    <span class="w-9 h-9 shrink-0 rounded-full flex items-center justify-center" :class="iconTone">
      <MeetingIcon :name="state === 'scheduled' ? 'calendar' : 'video'" :size="18" />
    </span>
    <div class="min-w-0 flex-1">
      <div class="text-sm font-medium text-gray-800">
        <span v-if="state === 'live'" class="meeting-live-dot mr-1.5 align-middle"></span>{{ headline }}
      </div>
      <div class="text-xs text-gray-500 truncate">{{ detail }}</div>
    </div>

    <button v-if="call?.is_host && state === 'scheduled' && !readOnly" type="button" :disabled="busy" @click="cancel"
      class="text-xs text-gray-400 hover:text-red-600 cursor-pointer disabled:opacity-50">{{ t('meeting.cancelSchedule') }}</button>
    <router-link v-if="call?.can_join && !readOnly" :to="meetingPath(call.id)" data-test="card-join"
      class="px-4 py-1.5 rounded-lg text-sm font-medium text-white"
      :class="state === 'live' ? 'bg-green-700 hover:bg-green-800' : 'bg-indigo-600 hover:bg-indigo-700'">
      {{ state === 'live' ? t('meeting.join') : t('meeting.open') }}
    </router-link>
  </div>
</template>

<script setup>
/*
 * やり取りの中に残る、ミーティングの目印（§32。messages.kind = 'call'）。
 * 進行中は「参加」、予定は「開く」、終わった後は何分だったか（誰も出なければ「応答なし」）。
 * 状態はサーバーが読むたびに作る（msg.call）。未読の数には数えない。
 */
import { ref, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../../stores/auth'
import { personName } from '../../services/people'
import { activeDateLocale } from '../../i18n'
import { endMeeting, formatMeetingTime, meetingMinutes, meetingPath } from '../../services/meetings'
import MeetingIcon from './MeetingIcon.vue'

const props = defineProps({
  msg: { type: Object, required: true },
})
const emit = defineEmits(['refresh'])
const { t } = useI18n()
const auth = useAuthStore()
const busy = ref(false)

const call = computed(() => props.msg.call)
// 記録が消えているミーティングは、終わったものとして出す。
const state = computed(() => call.value?.status || 'ended')
// 「この顧客として見る」の間は、見るだけ（入る・取り消すは出さない）。
const readOnly = computed(() => !!auth.viewingAs)
const who = computed(() => personName(props.msg.user, t, ''))

const tone = computed(() => ({
  live: 'border-green-200 bg-green-50/70',
  scheduled: 'border-indigo-100 bg-indigo-50/60',
}[state.value] || 'border-gray-200 bg-gray-50/70'))

const iconTone = computed(() => ({
  live: 'bg-green-700 text-white',
  scheduled: 'bg-indigo-600 text-white',
}[state.value] || 'bg-gray-200 text-gray-500'))

const headline = computed(() => {
  const title = call.value?.title
  if (state.value === 'live') return t('meeting.card.live', { name: who.value })
  if (state.value === 'scheduled') return title ? t('meeting.card.scheduledTitled', { title }) : t('meeting.card.scheduled')
  if (state.value === 'cancelled') return t('meeting.card.cancelledLong')
  return title ? t('meeting.card.endedTitled', { title }) : t('meeting.card.endedLong')
})

const detail = computed(() => {
  const at = (iso) => (iso ? new Date(iso).toLocaleString(activeDateLocale(), { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '')
  if (state.value === 'live') return [call.value?.title, t('meeting.card.since', { at: at(call.value?.started_at) })].filter(Boolean).join(' · ')
  if (state.value === 'scheduled') return t('meeting.card.scheduledBy', { name: who.value, at: formatMeetingTime(call.value?.scheduled_at) })
  if (state.value === 'cancelled') return t('meeting.card.scheduledBy', { name: who.value, at: formatMeetingTime(call.value?.scheduled_at) })

  const when = at(call.value?.started_at || props.msg.created_at)
  if (call.value && !call.value.answered) return `${when} · ${t('meeting.card.noAnswer')}`
  const minutes = meetingMinutes(call.value)
  return `${when} · ${minutes ? t('meeting.card.minutes', { n: minutes }) : t('meeting.card.ended')}`
})

async function cancel() {
  if (!window.confirm(t('meeting.cancelConfirm'))) return
  busy.value = true
  try {
    await endMeeting(call.value.id)
  } catch { /* 取り消せなかったときは、読み直した結果がそのまま出る */ }
  busy.value = false
  emit('refresh')
}
</script>
