<template>
  <div class="relative shrink-0" ref="rootEl">
    <div class="flex items-stretch rounded-lg overflow-hidden" :class="live ? 'bg-green-700 text-white' : 'bg-indigo-600 text-white'">
      <button type="button" :disabled="busy || disabled" @click="primary" data-test="meeting-start"
        class="flex items-center gap-1.5 pl-3 pr-2.5 py-1.5 text-sm font-medium cursor-pointer disabled:opacity-50 transition"
        :class="live ? 'hover:bg-green-800' : 'hover:bg-indigo-700'" :title="disabled ? disabledReason : ''">
        <MeetingIcon name="video" :size="17" />
        <span class="hidden sm:inline">{{ live ? t('meeting.joinLive') : t('meeting.label') }}</span>
        <span class="sm:hidden">{{ live ? t('meeting.join') : t('meeting.labelShort') }}</span>
      </button>
      <button type="button" :disabled="busy || disabled" @click.stop="open = !open" :aria-label="t('meeting.moreOptions')" :aria-expanded="open"
        class="px-1.5 border-l border-white/25 cursor-pointer disabled:opacity-50 transition" :class="live ? 'hover:bg-green-800' : 'hover:bg-indigo-700'" data-test="meeting-menu">
        <MeetingIcon name="down" :size="14" />
      </button>
    </div>

    <div v-if="open" class="absolute right-0 top-full mt-1.5 z-30 w-60 bg-white rounded-xl border border-mist shadow-lg p-1.5 text-sm" @click.stop>
      <button v-if="live" type="button" class="launcher-item" @click="open = false; join(live)">
        <MeetingIcon name="video" :size="17" class="text-green-700" />
        <span>{{ t('meeting.joinLive') }}</span>
      </button>
      <button v-else type="button" class="launcher-item" @click="open = false; startNow(channel)" data-test="meeting-now">
        <MeetingIcon name="video" :size="17" class="text-indigo-600" />
        <span>{{ t('meeting.startNow') }}<span class="block text-xs text-gray-400">{{ t('meeting.startNowHelp') }}</span></span>
      </button>
      <button type="button" class="launcher-item" @click="open = false; openSchedule(channel)" data-test="meeting-schedule">
        <MeetingIcon name="calendar" :size="17" class="text-indigo-600" />
        <span>{{ t('meeting.scheduleItem') }}<span class="block text-xs text-gray-400">{{ t('meeting.scheduleHelp') }}</span></span>
      </button>
    </div>

    <p v-if="error && !modal" class="absolute right-0 top-full mt-1.5 z-20 w-64 bg-white border border-red-200 text-red-700 text-xs rounded-lg px-3 py-2 shadow" role="alert">{{ error }}</p>

    <MeetingScheduleModal v-if="modal" :channel="modal.channel" :channel-label="channelLabel" :mode="modal.mode" :busy="busy" :start-error="error"
      @close="modal = null" @scheduled="onScheduled" @start="(ids) => startNow(modal.channel, ids)" />
  </div>
</template>

<script setup>
/*
 * やり取りの見出しの右に置く「ミーティング」のボタン（§32）。
 * 押すと今すぐ始まる。▾ から「予約する」。そのやり取りで進行中のミーティングがあれば「参加」に変わる。
 */
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import MeetingIcon from './MeetingIcon.vue'
import MeetingScheduleModal from './MeetingScheduleModal.vue'
import { useMeetingLauncher } from './useMeetingLauncher'

const props = defineProps({
  // { kind: 'project' | 'dm', id }
  channel: { type: Object, required: true },
  channelLabel: { type: String, default: '' },
  // このやり取りで進行中の、自分が呼ばれているミーティング（無ければ null）。
  live: { type: Object, default: null },
  disabled: { type: Boolean, default: false },
  disabledReason: { type: String, default: '' },
})
const emit = defineEmits(['changed'])
const { t } = useI18n()
const { busy, error, modal, startNow, openSchedule, join } = useMeetingLauncher()

const open = ref(false)
const rootEl = ref(null)

function primary() {
  open.value = false
  if (props.live) join(props.live)
  else startNow(props.channel)
}

function onScheduled(call) {
  modal.value = null
  emit('changed', call)
}

function onDocClick(e) {
  if (!rootEl.value?.contains(e.target)) { open.value = false; error.value = '' }
}

onMounted(() => document.addEventListener('click', onDocClick))
onBeforeUnmount(() => document.removeEventListener('click', onDocClick))
</script>

<style scoped>
.launcher-item {
  display: flex;
  align-items: flex-start;
  gap: 0.625rem;
  width: 100%;
  padding: 0.5rem 0.625rem;
  border-radius: 0.5rem;
  text-align: left;
  color: var(--color-gray-800);
  cursor: pointer;
}
.launcher-item:hover {
  background: var(--color-gray-50);
}
</style>
