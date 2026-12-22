<template>
  <div class="flex-1 overflow-y-auto flex items-center justify-center p-4 sm:p-8">
    <div class="w-full max-w-5xl grid md:grid-cols-[1.5fr_1fr] gap-6 md:gap-10 items-center">
      <!-- プレビュー -->
      <div>
        <div class="relative aspect-video rounded-2xl bg-black overflow-hidden shadow-2xl">
          <CallVideo v-if="preview && media.camOn" :stream="preview" muted :mirror="mirror && media.effect === 'none'" />
          <div v-else class="absolute inset-0 flex flex-col items-center justify-center gap-3">
            <div class="w-24 h-24 rounded-full bg-white/10 flex items-center justify-center font-serif text-4xl text-white/75">{{ initial }}</div>
            <p class="text-sm text-white/50">{{ t('meeting.lobby.camOff') }}</p>
          </div>

          <div class="absolute left-3 top-3 px-2.5 py-1 rounded-md bg-black/60 text-xs text-white/90 max-w-[70%] truncate">{{ name }}</div>

          <!-- マイクの音量。話すと動くので、「聞こえているか」が入る前に分かる。 -->
          <div class="absolute left-3 bottom-3 flex items-center gap-2 px-2.5 py-1.5 rounded-md bg-black/60 text-xs"
            :class="media.micOn ? 'text-white/80' : 'text-red-300'">
            <MeetingIcon :name="media.micOn ? 'mic' : 'mic-off'" :size="14" />
            <div v-if="media.micOn" class="w-16 h-1.5 rounded-full bg-white/20 overflow-hidden">
              <div class="h-full rounded-full bg-emerald-400 transition-[width] duration-100" :style="{ width: meter + '%' }"></div>
            </div>
            <span v-else>{{ t('meeting.muted') }}</span>
          </div>
        </div>

        <div class="mt-4 flex items-center justify-center gap-3">
          <button type="button" @click="$emit('toggle-mic')" class="mtg-round" :class="media.micOn ? 'mtg-round-on' : 'mtg-round-off'"
            :aria-pressed="!media.micOn" :title="t(media.micOn ? 'meeting.mute' : 'meeting.unmute')" data-test="lobby-mic">
            <MeetingIcon :name="media.micOn ? 'mic' : 'mic-off'" />
          </button>
          <button type="button" @click="$emit('toggle-cam')" class="mtg-round" :class="media.camOn ? 'mtg-round-on' : 'mtg-round-off'"
            :aria-pressed="!media.camOn" :title="t(media.camOn ? 'meeting.stopVideo' : 'meeting.startVideo')" data-test="lobby-cam">
            <MeetingIcon :name="media.camOn ? 'video' : 'video-off'" />
          </button>
          <button v-if="effectsAvailable" type="button" @click="$emit('settings', 'background')" class="mtg-round mtg-round-on"
            :class="{ 'text-gold': media.effect !== 'none' }" :title="t('meeting.settings.background')">
            <MeetingIcon name="sparkle" />
          </button>
          <button type="button" @click="$emit('settings', 'audio')" class="mtg-round mtg-round-on" :title="t('meeting.settings.title')">
            <MeetingIcon name="settings" />
          </button>
        </div>
      </div>

      <!-- 入る前の確認 -->
      <div class="text-center md:text-left">
        <p class="text-xs text-white/50 mb-1.5 truncate">{{ channelLabel }}</p>
        <h1 class="font-serif text-2xl sm:text-3xl text-white leading-snug break-words">{{ title }}</h1>

        <p class="mt-3 text-sm text-white/70">
          <template v-if="scheduledFor">
            <MeetingIcon name="calendar" :size="15" class="inline -mt-0.5 mr-1" />{{ t('meeting.lobby.scheduled', { at: scheduledFor }) }}
          </template>
          <template v-else-if="others.length">
            <span class="inline-block w-2 h-2 rounded-full bg-emerald-400 mr-1.5 align-middle"></span>{{ t('meeting.lobby.inRoom', { names: others.join(t('meeting.nameJoin')) }) }}
          </template>
          <template v-else>{{ t('meeting.lobby.nobody') }}</template>
        </p>

        <div v-if="media.micError || media.camError" class="mt-4 rounded-xl bg-amber-500/15 border border-amber-400/30 px-4 py-3 text-left text-xs text-amber-100 space-y-1.5">
          <p v-if="media.micError">{{ t('meeting.deviceError.mic.' + media.micError) }}</p>
          <p v-if="media.camError">{{ t('meeting.deviceError.cam.' + media.camError) }}</p>
          <p class="text-amber-100/70">{{ t('meeting.lobby.canJoinAnyway') }}</p>
        </div>

        <p v-if="error" class="mt-4 text-sm text-red-300" role="alert">{{ error }}</p>

        <div class="mt-6 flex flex-col sm:flex-row md:flex-col lg:flex-row gap-3 justify-center md:justify-start">
          <button type="button" :disabled="joining" @click="$emit('join')" data-test="lobby-join"
            class="px-8 py-3 rounded-full bg-gold text-ink font-semibold hover:bg-gold-soft disabled:opacity-60 cursor-pointer transition">
            {{ joining ? t('meeting.lobby.joining') : t('meeting.lobby.join') }}
          </button>
          <button type="button" @click="$emit('back')"
            class="px-6 py-3 rounded-full text-white/70 hover:text-white hover:bg-white/10 cursor-pointer transition">
            {{ t('meeting.lobby.back') }}
          </button>
        </div>

        <p class="mt-6 text-xs text-white/40 leading-relaxed">{{ t('meeting.lobby.privacy') }}</p>
      </div>
    </div>
  </div>
</template>

<script setup>
/*
 * 待合（入る前のプレビュー）。§32
 * 自分の映りとマイクを確かめてから「参加する」を押す。ここにいる間は、まだ誰にも映像も音も届かない。
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import CallVideo from '../CallVideo.vue'
import MeetingIcon from './MeetingIcon.vue'

const props = defineProps({
  title: { type: String, default: '' },
  channelLabel: { type: String, default: '' },
  name: { type: String, default: '' },
  media: { type: Object, required: true },
  preview: { type: Object, default: null },
  level: { type: Number, default: 0 },
  mirror: { type: Boolean, default: true },
  // いま部屋に入っている人の名前。
  others: { type: Array, default: () => [] },
  // まだ始まっていない予定のミーティングの、開始の時刻（表示用の文字）。
  scheduledFor: { type: String, default: '' },
  joining: { type: Boolean, default: false },
  error: { type: String, default: '' },
  effectsAvailable: { type: Boolean, default: false },
})
defineEmits(['join', 'back', 'toggle-mic', 'toggle-cam', 'settings'])
const { t } = useI18n()

const initial = computed(() => String(props.name || '?').trim().charAt(0).toUpperCase())
const meter = computed(() => Math.min(100, Math.round(Math.sqrt(Math.max(0, props.level)) * 180)))
</script>
