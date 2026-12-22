<template>
  <div class="shrink-0">
    <button type="button" @click="show = true" data-test="meetings-open"
      class="flex items-center gap-2 pl-3.5 pr-4 py-2 rounded-full bg-white border border-mist text-sm font-medium text-gray-800 shadow-sm hover:bg-gray-50 cursor-pointer transition">
      <span class="relative text-indigo-600">
        <MeetingIcon name="video" :size="19" />
        <span v-if="liveCount" class="meeting-live-dot absolute -top-0.5 -right-1"></span>
      </span>
      {{ t('meeting.label') }}
      <span v-if="liveCount" class="text-xs text-green-700 font-semibold">{{ t('meeting.panel.liveCount', { n: liveCount }) }}</span>
    </button>

    <div v-if="show" class="fixed inset-0 bg-black/40 flex items-start sm:items-center justify-center z-40 p-3 sm:p-4" @click.self="show = false">
      <div class="bg-white rounded-xl shadow-xl w-full max-w-2xl max-h-[calc(100dvh-1.5rem)] flex flex-col" role="dialog" aria-modal="true" :aria-label="t('meeting.label')">
        <div class="flex items-center justify-between px-5 py-4 border-b border-mist shrink-0">
          <h2 class="font-serif text-xl font-semibold text-ink flex items-center gap-2"><MeetingIcon name="video" :size="22" />{{ t('meeting.label') }}</h2>
          <button type="button" @click="show = false" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-50 cursor-pointer" :aria-label="t('meeting.close')">
            <MeetingIcon name="close" :size="18" />
          </button>
        </div>

        <div class="overflow-y-auto p-5 space-y-6">
          <!-- 新しく始める -->
          <section>
            <h3 class="text-sm font-semibold text-gray-700 mb-2 font-sans tracking-normal">{{ t('meeting.panel.new') }}</h3>
            <div v-if="!channels.length" class="text-sm text-gray-400">{{ t('meeting.panel.noChannels') }}</div>
            <div v-else class="rounded-xl border border-mist p-4 bg-gray-50/60">
              <label class="block text-xs text-gray-500 mb-1" for="meeting-with">{{ t('meeting.panel.with') }}</label>
              <select id="meeting-with" v-model="pickedKey" class="w-full border border-mist rounded-lg px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <optgroup v-if="dmChannels.length" :label="t('messages.dmSection')">
                  <option v-for="c in dmChannels" :key="c.key" :value="c.key">{{ labelOf(c) }}</option>
                </optgroup>
                <optgroup v-if="projectChannels.length" :label="t('messages.projectSection')">
                  <option v-for="c in projectChannels" :key="c.key" :value="c.key">{{ labelOf(c) }}</option>
                </optgroup>
              </select>
              <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" :disabled="busy || !picked" @click="startNow(picked)" data-test="panel-start"
                  class="flex items-center gap-1.5 px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">
                  <MeetingIcon name="video" :size="17" />{{ pickedLive ? t('meeting.joinLive') : t('meeting.startNow') }}
                </button>
                <button type="button" :disabled="busy || !picked" @click="openSchedule(picked)" data-test="panel-schedule"
                  class="flex items-center gap-1.5 px-4 py-2 rounded-lg border border-mist bg-white text-sm text-gray-700 hover:bg-gray-50 disabled:opacity-50 cursor-pointer">
                  <MeetingIcon name="calendar" :size="17" />{{ t('meeting.scheduleItem') }}
                </button>
              </div>
              <p v-if="error && !modal" class="mt-2 text-sm text-red-600" role="alert">{{ error }}</p>
              <p class="mt-3 text-xs text-gray-400 leading-relaxed">{{ t('meeting.panel.help') }}</p>
            </div>
          </section>

          <!-- 進行中・予定 -->
          <section>
            <h3 class="text-sm font-semibold text-gray-700 mb-2 font-sans tracking-normal">{{ t('meeting.panel.upcoming') }}</h3>
            <p v-if="!upcoming.length" class="text-sm text-gray-400">{{ t('meeting.panel.noUpcoming') }}</p>
            <ul v-else class="space-y-2">
              <li v-for="c in upcoming" :key="c.id" class="rounded-xl border px-4 py-3 flex items-center gap-3 flex-wrap"
                :class="c.status === 'live' ? 'border-green-200 bg-green-50/60' : 'border-mist'">
                <div class="min-w-0 flex-1">
                  <div class="text-sm font-medium text-gray-800 truncate">{{ c.title || t('meeting.untitled') }}</div>
                  <div class="text-xs text-gray-500 truncate">
                    <span v-if="c.status === 'live'" class="text-green-700 font-semibold"><span class="meeting-live-dot mr-1.5 align-middle"></span>{{ t('meeting.liveNow') }}</span>
                    <span v-else>{{ formatMeetingTime(c.scheduled_at) }}</span>
                    · {{ callChannelLabel(c) }} · {{ names(c) }}
                  </div>
                </div>
                <button v-if="c.is_host && c.status === 'scheduled'" type="button" @click="cancel(c)" class="text-xs text-gray-400 hover:text-red-600 cursor-pointer">{{ t('meeting.cancelSchedule') }}</button>
                <button type="button" @click="join(c)" class="px-4 py-1.5 rounded-lg text-sm font-medium text-white cursor-pointer"
                  :class="c.status === 'live' ? 'bg-green-700 hover:bg-green-800' : 'bg-indigo-600 hover:bg-indigo-700'">
                  {{ c.status === 'live' ? t('meeting.join') : t('meeting.open') }}
                </button>
              </li>
            </ul>
          </section>

          <!-- 最近 -->
          <section v-if="recent.length">
            <h3 class="text-sm font-semibold text-gray-700 mb-2 font-sans tracking-normal">{{ t('meeting.panel.recent') }}</h3>
            <ul class="divide-y divide-mist rounded-xl border border-mist">
              <li v-for="c in recent" :key="c.id" class="px-4 py-2.5 flex items-center gap-3">
                <div class="min-w-0 flex-1">
                  <div class="text-sm text-gray-700 truncate">{{ c.title || t('meeting.untitled') }} <span class="text-gray-400">· {{ callChannelLabel(c) }}</span></div>
                  <div class="text-xs text-gray-400 truncate">{{ formatMeetingTime(c.started_at || c.scheduled_at || c.created_at) }} · {{ outcome(c) }}</div>
                </div>
                <router-link :to="channelPath(c.channel)" @click="show = false" class="text-xs text-indigo-600 hover:underline shrink-0">{{ t('meeting.panel.openChat') }}</router-link>
              </li>
            </ul>
          </section>
        </div>
      </div>
    </div>

    <MeetingScheduleModal v-if="modal" :channel="modal.channel" :channel-label="labelOf(modal.channel)" :mode="modal.mode" :busy="busy" :start-error="error"
      @close="modal = null" @scheduled="onScheduled" @start="(ids) => startNow(modal.channel, ids)" />
  </div>
</template>

<script setup>
/*
 * メッセージの画面の、見出しの右の「ミーティング」（§32）。
 * 相手を選んで今すぐ始める・予約する・進行中と予定に入る・最近の記録を見る、を 1 か所で。
 * 一覧（meetings）は親が定期的に取り直して渡す。
 */
import { ref, computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../../stores/auth'
import { personName } from '../../services/people'
import { channelPath, endMeeting, formatMeetingTime, meetingMinutes } from '../../services/meetings'
import MeetingIcon from './MeetingIcon.vue'
import MeetingScheduleModal from './MeetingScheduleModal.vue'
import { useMeetingLauncher } from './useMeetingLauncher'

const props = defineProps({
  // 自分が呼ばれているミーティング（GET /meetings）。
  meetings: { type: Array, default: () => [] },
  // 会話の一覧の行（GET /conversations）。利用を止めた相手は、始める先に出さない。
  channels: { type: Array, default: () => [] },
  // いま開いているやり取り（あれば、始める先の最初の選択にする）。
  selectedKey: { type: String, default: null },
})
const emit = defineEmits(['changed'])
const { t } = useI18n()
const auth = useAuthStore()
const { busy, error, modal, startNow, openSchedule, join } = useMeetingLauncher()

const show = ref(false)
const pickedKey = ref(null)

const usable = computed(() => props.channels.filter((c) => !c.deactivated))
const dmChannels = computed(() => usable.value.filter((c) => c.kind === 'dm'))
const projectChannels = computed(() => usable.value.filter((c) => c.kind === 'project'))
const picked = computed(() => usable.value.find((c) => c.key === pickedKey.value) || null)

const upcoming = computed(() => props.meetings.filter((c) => c.status === 'live' || c.status === 'scheduled'))
const recent = computed(() => props.meetings.filter((c) => c.status === 'ended' || c.status === 'cancelled').slice(0, 8))
const liveCount = computed(() => props.meetings.filter((c) => c.status === 'live').length)
const pickedLive = computed(() => picked.value && props.meetings.some((c) => c.status === 'live' && c.channel.kind === picked.value.kind && c.channel.id === picked.value.id))

function labelOf(c) {
  if (!c) return ''
  if (c.kind !== 'dm') return c.title || ''
  return auth.isDeveloper ? (c.title || '') : t('meeting.panel.dmClient')
}

function callChannelLabel(c) {
  if (c.channel.kind !== 'dm') return c.channel.title || ''
  return auth.isDeveloper ? (c.channel.title || '') : t('messages.dmTitle')
}

function names(c) {
  return (c.participants || []).filter((p) => !p.removed).map((p) => personName(p.user, t)).filter(Boolean).join(t('meeting.nameJoin'))
}

function outcome(c) {
  if (c.status === 'cancelled') return t('meeting.card.cancelled')
  const minutes = meetingMinutes(c)
  const answered = (c.participants || []).filter((p) => p.joined_at).length >= 2
  if (!answered) return t('meeting.card.noAnswer')
  return minutes ? t('meeting.card.minutes', { n: minutes }) : t('meeting.card.ended')
}

async function cancel(c) {
  if (!window.confirm(t('meeting.cancelConfirm'))) return
  try {
    await endMeeting(c.id)
  } catch { /* 取り消せなかったときは、一覧がそのまま残る */ }
  emit('changed')
}

function onScheduled() {
  modal.value = null
  emit('changed')
}

// 開くたびに、始める先を「いま開いているやり取り」に合わせる。
watch(show, (open) => {
  if (!open) { error.value = ''; return }
  const current = usable.value.find((c) => c.key === props.selectedKey)
  pickedKey.value = (current || dmChannels.value[0] || projectChannels.value[0])?.key || null
  emit('changed')
})
</script>
