<template>
  <div class="mtg-tile group/tile" :class="{ 'mtg-tile-speaking': tile.speaking && !tile.contain }">
    <CallVideo v-if="tile.stream && tile.cam" :stream="tile.stream" muted :mirror="!!tile.mirror" :contain="!!tile.contain" />
    <div v-else class="w-full h-full flex items-center justify-center">
      <div class="rounded-full bg-white/10 flex items-center justify-center font-serif text-white/75"
        :class="compact ? 'w-12 h-12 text-lg' : 'w-24 h-24 text-4xl'">
        {{ initial }}
      </div>
    </div>

    <!-- 反応（数秒で消える） -->
    <transition name="mtg-pop">
      <div v-if="tile.reaction" :key="tile.reaction.id" class="absolute left-2 top-2 leading-none drop-shadow"
        :class="compact ? 'text-2xl' : 'text-5xl'">{{ tile.reaction.emoji }}</div>
    </transition>

    <div v-if="tile.hand" class="absolute right-2 top-2 rounded-full bg-gold text-ink flex items-center gap-1 font-semibold"
      :class="compact ? 'px-1.5 py-0.5 text-xs' : 'px-2.5 py-1 text-sm'" :title="t('meeting.handRaised')">
      ✋<span v-if="!compact">{{ t('meeting.handRaised') }}</span>
    </div>

    <div class="absolute left-2 bottom-2 flex items-center gap-1.5 rounded-md bg-black/60 text-white max-w-[calc(100%-1rem)]"
      :class="compact ? 'px-1.5 py-0.5 text-[11px]' : 'px-2 py-1 text-xs'">
      <span v-if="tile.mic === false" class="text-red-400 shrink-0" :title="t('meeting.muted')"><MeetingIcon name="mic-off" :size="compact ? 12 : 14" /></span>
      <span class="truncate">{{ tile.label || tile.name }}</span>
      <span v-if="tile.isHost && !compact" class="shrink-0 text-gold text-[10px]">{{ t('meeting.host') }}</span>
    </div>

    <!-- つながるまで。下の頭文字と重ならないように、枠ごと覆う。 -->
    <div v-if="tile.connecting" class="absolute inset-0 flex items-center justify-center gap-2 bg-[#0b1626] text-white/70 text-xs" role="status">
      <span class="w-2 h-2 rounded-full bg-gold animate-pulse"></span>{{ t('meeting.connecting') }}
    </div>

    <button v-if="pinnable" type="button" @click.stop="$emit('pin')"
      class="absolute right-2 bottom-2 h-7 px-2 rounded-md bg-black/60 text-white text-[11px] items-center gap-1 cursor-pointer
             hover:bg-black/80 focus-visible:flex"
      :class="pinned ? 'flex text-gold' : 'hidden group-hover/tile:flex'"
      :aria-pressed="pinned" :title="t(pinned ? 'meeting.unpin' : 'meeting.pin')">
      <MeetingIcon name="pin" :size="13" /><span v-if="!compact">{{ t(pinned ? 'meeting.unpin' : 'meeting.pin') }}</span>
    </button>
  </div>
</template>

<script setup>
/*
 * 1 人分の映像の枠（§32）。音は鳴らさない（MeetingAudio.vue が鳴らす）。
 * tile: { name, label?, stream, cam, mic, hand, speaking, connecting, mirror, contain, isHost, reaction }
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import CallVideo from '../CallVideo.vue'
import MeetingIcon from './MeetingIcon.vue'

const props = defineProps({
  tile: { type: Object, required: true },
  // 小さい枠（横に並ぶ帯）。名前だけを出して、文字の説明は省く。
  compact: { type: Boolean, default: false },
  pinnable: { type: Boolean, default: false },
  pinned: { type: Boolean, default: false },
})
defineEmits(['pin'])
const { t } = useI18n()

const initial = computed(() => String(props.tile.name || '?').trim().charAt(0).toUpperCase())
</script>
