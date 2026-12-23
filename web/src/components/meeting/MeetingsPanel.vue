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

        <!-- 中身は、上のメニューの「ミーティング」のページ（/meetings）と同じ物。開くたびに作り直す（始める先を、いま開いているやり取りに合わせる）。 -->
        <div class="overflow-y-auto p-5">
          <MeetingsBoard :meetings="meetings" :channels="channels" :selected-key="selectedKey"
            @changed="emit('changed')" @navigate="show = false" />
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
/*
 * メッセージの画面の、見出しの右の「ミーティング」（§32）。
 * ボタンと、押すと開く窓。窓の中身（始める・予約する・進行中と予定・最近）は MeetingsBoard.vue。
 * 一覧（meetings）は親が定期的に取り直して渡す。
 */
import { ref, computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import MeetingIcon from './MeetingIcon.vue'
import MeetingsBoard from './MeetingsBoard.vue'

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

const show = ref(false)
const liveCount = computed(() => props.meetings.filter((c) => c.status === 'live').length)

// 開いたときに、一覧を取り直してもらう。
watch(show, (open) => { if (open) emit('changed') })
</script>
