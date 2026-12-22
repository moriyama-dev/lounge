<template>
  <div class="fixed inset-0 z-[70] bg-black/60 flex items-center justify-center p-3" @click.self="$emit('close')">
    <div class="w-full max-w-2xl max-h-[calc(100dvh-1.5rem)] flex flex-col rounded-2xl bg-[#16283e] text-white shadow-2xl border border-white/10"
      role="dialog" aria-modal="true" :aria-label="t('meeting.settings.title')">
      <div class="flex items-center justify-between px-5 py-3.5 border-b border-white/10 shrink-0">
        <h2 class="font-serif text-lg text-white">{{ t('meeting.settings.title') }}</h2>
        <button type="button" @click="$emit('close')" class="p-1.5 rounded-lg text-white/60 hover:text-white hover:bg-white/10 cursor-pointer"
          :aria-label="t('meeting.close')"><MeetingIcon name="close" :size="18" /></button>
      </div>

      <div class="flex flex-col sm:flex-row min-h-0 flex-1">
        <nav class="flex sm:flex-col gap-1 p-2 sm:p-3 sm:w-44 shrink-0 border-b sm:border-b-0 sm:border-r border-white/10 overflow-x-auto" role="tablist">
          <button v-for="item in tabs" :key="item.id" type="button" role="tab" :aria-selected="tab === item.id" @click="$emit('update:tab', item.id)"
            class="flex items-center gap-2 px-3 py-2 rounded-lg text-sm whitespace-nowrap cursor-pointer transition"
            :class="tab === item.id ? 'bg-white/15 text-white' : 'text-white/60 hover:bg-white/10 hover:text-white'">
            <MeetingIcon :name="item.icon" :size="17" />{{ item.label }}
          </button>
        </nav>

        <div class="flex-1 min-w-0 overflow-y-auto p-5 space-y-5">
          <!-- オーディオ -->
          <template v-if="tab === 'audio'">
            <div>
              <label class="mtg-label" for="mtg-mic">{{ t('meeting.settings.mic') }}</label>
              <select id="mtg-mic" class="mtg-select" :value="media.micId || ''" :disabled="!devices.mics.length"
                @change="$emit('select-mic', $event.target.value)">
                <option v-if="!devices.mics.length" value="">{{ t('meeting.settings.noDevice') }}</option>
                <option v-for="d in devices.mics" :key="d.id" :value="d.id">{{ d.label || t('meeting.settings.micN', { n: d.index }) }}</option>
              </select>
              <div class="mt-2.5 flex items-center gap-3">
                <span class="text-xs text-white/50 shrink-0">{{ t('meeting.settings.inputLevel') }}</span>
                <div class="flex-1 h-2 rounded-full bg-white/10 overflow-hidden" role="meter" :aria-valuenow="Math.round(meter)" aria-valuemin="0" aria-valuemax="100">
                  <div class="h-full rounded-full bg-emerald-400 transition-[width] duration-100" :style="{ width: meter + '%' }"></div>
                </div>
              </div>
              <p v-if="media.micError" class="mt-2 text-xs text-amber-300">{{ t('meeting.deviceError.mic.' + media.micError) }}</p>
              <p v-else class="mt-2 text-xs text-white/40">{{ t('meeting.settings.micHelp') }}</p>
            </div>

            <div>
              <label class="mtg-label" for="mtg-speaker">{{ t('meeting.settings.speaker') }}</label>
              <div class="flex gap-2">
                <select v-if="speakerSelectable && devices.speakers.length" id="mtg-speaker" class="mtg-select flex-1"
                  :value="prefs.speakerId || devices.speakers[0]?.id || ''" @change="$emit('select-speaker', $event.target.value)">
                  <option v-for="d in devices.speakers" :key="d.id" :value="d.id">{{ d.label || t('meeting.settings.speakerN', { n: d.index }) }}</option>
                </select>
                <div v-else class="flex-1 mtg-select flex items-center text-white/50">{{ t('meeting.settings.speakerSystem') }}</div>
                <button type="button" @click="$emit('test-speaker')" class="mtg-ghost shrink-0">{{ t('meeting.settings.testSpeaker') }}</button>
              </div>
            </div>

            <label class="flex items-center gap-2.5 text-sm cursor-pointer">
              <input type="checkbox" class="mtg-check" :checked="!prefs.startMic" @change="$emit('pref', { startMic: !$event.target.checked })" />
              {{ t('meeting.settings.startMuted') }}
            </label>
          </template>

          <!-- ビデオ -->
          <template v-else-if="tab === 'video'">
            <div class="aspect-video rounded-xl bg-black overflow-hidden relative">
              <CallVideo v-if="preview" :stream="preview" muted :mirror="prefs.mirror && media.effect === 'none'" />
              <div v-else class="absolute inset-0 flex items-center justify-center text-sm text-white/50">{{ t('meeting.lobby.camOff') }}</div>
            </div>
            <div>
              <label class="mtg-label" for="mtg-cam">{{ t('meeting.settings.camera') }}</label>
              <select id="mtg-cam" class="mtg-select" :value="media.camId || ''" :disabled="!devices.cams.length"
                @change="$emit('select-cam', $event.target.value)">
                <option v-if="!devices.cams.length" value="">{{ t('meeting.settings.noDevice') }}</option>
                <option v-for="d in devices.cams" :key="d.id" :value="d.id">{{ d.label || t('meeting.settings.cameraN', { n: d.index }) }}</option>
              </select>
              <p v-if="media.camError" class="mt-2 text-xs text-amber-300">{{ t('meeting.deviceError.cam.' + media.camError) }}</p>
            </div>
            <label class="flex items-center gap-2.5 text-sm cursor-pointer">
              <input type="checkbox" class="mtg-check" :checked="prefs.mirror" @change="$emit('pref', { mirror: $event.target.checked })" />
              {{ t('meeting.settings.mirror') }}
            </label>
            <label class="flex items-center gap-2.5 text-sm cursor-pointer">
              <input type="checkbox" class="mtg-check" :checked="!prefs.startCam" @change="$emit('pref', { startCam: !$event.target.checked })" />
              {{ t('meeting.settings.startVideoOff') }}
            </label>
          </template>

          <!-- 背景とエフェクト -->
          <template v-else-if="tab === 'background'">
            <div class="aspect-video rounded-xl bg-black overflow-hidden relative">
              <CallVideo v-if="preview" :stream="preview" muted :mirror="prefs.mirror && media.effect === 'none'" />
              <div v-else class="absolute inset-0 flex items-center justify-center text-sm text-white/50 px-6 text-center">{{ t('meeting.settings.backgroundNeedsCam') }}</div>
            </div>

            <p v-if="!effectsAvailable" class="text-sm text-amber-300">{{ t('meeting.settings.effectUnavailable') }}</p>
            <template v-else>
              <div class="grid grid-cols-3 sm:grid-cols-5 gap-2">
                <button type="button" @click="choose('none')" class="mtg-bg" :class="{ 'mtg-bg-on': media.effect === 'none' }">
                  <span class="text-xs">{{ t('meeting.settings.bgNone') }}</span>
                </button>
                <button type="button" @click="choose('blur')" class="mtg-bg" :class="{ 'mtg-bg-on': media.effect === 'blur' }">
                  <span class="text-xs">{{ t('meeting.settings.bgBlur') }}</span>
                </button>
                <button v-for="p in presets" :key="p.id" type="button" @click="usePreset(p)" class="mtg-bg"
                  :class="{ 'mtg-bg-on': media.effect === 'image' && chosen === p.id }" :style="{ background: p.css }" :aria-label="p.label" :title="p.label"></button>
                <button type="button" @click="bgInput?.click()" class="mtg-bg" :class="{ 'mtg-bg-on': media.effect === 'image' && chosen === 'upload' }">
                  <MeetingIcon name="plus" :size="18" /><span class="text-[11px] mt-0.5">{{ t('meeting.settings.bgUpload') }}</span>
                </button>
                <input ref="bgInput" type="file" accept="image/*" class="hidden" @change="onBackgroundPicked" />
              </div>

              <label v-if="media.effect === 'blur'" class="flex items-center gap-3 text-sm text-white/70">
                {{ t('meeting.settings.blurStrength') }}
                <input type="range" min="4" max="30" :value="media.blurPx" class="flex-1 accent-[#c8a46b]"
                  @input="$emit('effect', 'blur', { blurPx: Number($event.target.value) })" />
              </label>

              <p v-if="media.effectError" class="text-xs text-amber-300">{{ t('meeting.settings.effectUnavailable') }}</p>
              <p class="text-xs text-white/40">{{ t('meeting.settings.backgroundHelp') }}</p>
            </template>
          </template>

          <!-- ショートカット -->
          <template v-else>
            <p class="text-xs text-white/50">{{ t('meeting.settings.keysLead') }}</p>
            <dl class="divide-y divide-white/10 text-sm">
              <div v-for="k in keys" :key="k.keys" class="flex items-center justify-between gap-4 py-2">
                <dt class="text-white/80">{{ k.label }}</dt>
                <dd><kbd v-for="part in k.keys.split('+')" :key="part" class="mtg-kbd">{{ part }}</kbd></dd>
              </div>
            </dl>
          </template>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
/*
 * ミーティングの設定（オーディオ・ビデオ・背景とエフェクト・ショートカット）。§32
 * 待合と部屋の両方から開く。ここは表示と選択だけで、機器を動かすのは親（MeetingView）。
 */
import { ref, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import CallVideo from '../CallVideo.vue'
import MeetingIcon from './MeetingIcon.vue'

const props = defineProps({
  tab: { type: String, default: 'audio' },
  media: { type: Object, required: true },
  devices: { type: Object, required: true },
  prefs: { type: Object, required: true },
  preview: { type: Object, default: null },
  // 自分のマイクの音量（0〜1）。
  level: { type: Number, default: 0 },
  speakerSelectable: { type: Boolean, default: false },
  effectsAvailable: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'update:tab', 'select-mic', 'select-cam', 'select-speaker', 'test-speaker', 'effect', 'pref'])
const { t } = useI18n()

const bgInput = ref(null)
const chosen = ref(null)

const tabs = computed(() => [
  { id: 'audio', icon: 'mic', label: t('meeting.settings.audio') },
  { id: 'video', icon: 'video', label: t('meeting.settings.video') },
  { id: 'background', icon: 'sparkle', label: t('meeting.settings.background') },
  { id: 'keys', icon: 'settings', label: t('meeting.settings.keys') },
])

// 話し声（0.02〜0.3）が、帯の半分くらいまで振れるように伸ばす。
const meter = computed(() => Math.min(100, Math.round(Math.sqrt(Math.max(0, props.level)) * 180)))

const keys = computed(() => [
  { keys: 'Alt+A', label: t('meeting.keys.mute') },
  { keys: 'Space', label: t('meeting.keys.pushToTalk') },
  { keys: 'Alt+V', label: t('meeting.keys.video') },
  { keys: 'Alt+S', label: t('meeting.keys.share') },
  { keys: 'Alt+U', label: t('meeting.keys.people') },
  { keys: 'Alt+H', label: t('meeting.keys.chat') },
  { keys: 'Alt+Y', label: t('meeting.keys.hand') },
  { keys: 'Alt+R', label: t('meeting.keys.record') },
  { keys: 'Alt+F', label: t('meeting.keys.fullscreen') },
])

const presets = [
  { id: 'paper', label: 'Paper', css: 'linear-gradient(135deg,#fbf7ef,#e7ddcb)', stops: ['#fbf7ef', '#e7ddcb'] },
  { id: 'navy', label: 'Navy', css: 'linear-gradient(135deg,#173a63,#10233a)', stops: ['#173a63', '#10233a'] },
  { id: 'gold', label: 'Gold', css: 'linear-gradient(135deg,#d1b07f,#8a6b3d)', stops: ['#d1b07f', '#8a6b3d'] },
]

function choose(effect) {
  chosen.value = null
  emit('effect', effect, {})
}

function usePreset(preset) {
  // 色の背景は、その場で canvas に描いて画像にする（画像ファイルを同梱しないで済む）。
  const canvas = document.createElement('canvas')
  canvas.width = 1280
  canvas.height = 720
  const ctx = canvas.getContext('2d')
  const gradient = ctx.createLinearGradient(0, 0, canvas.width, canvas.height)
  gradient.addColorStop(0, preset.stops[0])
  gradient.addColorStop(1, preset.stops[1])
  ctx.fillStyle = gradient
  ctx.fillRect(0, 0, canvas.width, canvas.height)

  const image = new Image()
  image.onload = () => { chosen.value = preset.id; emit('effect', 'image', { backgroundImage: image }) }
  image.src = canvas.toDataURL()
}

function onBackgroundPicked(e) {
  const file = e.target.files?.[0]
  e.target.value = ''
  if (!file || !file.type.startsWith('image/')) return
  // 選んだ画像は、このブラウザの中で背景に重ねるだけ。サーバーにも相手にも、画像そのものは送らない。
  const url = URL.createObjectURL(file)
  const image = new Image()
  image.onload = () => { chosen.value = 'upload'; emit('effect', 'image', { backgroundImage: image }) }
  image.onerror = () => URL.revokeObjectURL(url)
  image.src = url
}
</script>
