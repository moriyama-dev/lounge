<template>
  <svg :width="size" :height="size" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
    <template v-for="(s, i) in shapes" :key="i">
      <path v-if="s.d" :d="s.d" :fill="s.fill ? 'currentColor' : 'none'" :stroke="s.fill ? 'none' : 'currentColor'" />
      <circle v-else-if="s.c" :cx="s.c[0]" :cy="s.c[1]" :r="s.c[2]" :fill="s.fill ? 'currentColor' : 'none'" :stroke="s.fill ? 'none' : 'currentColor'" />
      <rect v-else-if="s.r" :x="s.r[0]" :y="s.r[1]" :width="s.r[2]" :height="s.r[3]" :rx="s.r[4] || 0"
        :fill="s.fill ? 'currentColor' : 'none'" :stroke="s.fill ? 'none' : 'currentColor'" />
    </template>
  </svg>
</template>

<script setup>
/*
 * ミーティングの画面で使う線のアイコン（§32）。Lounge 用に描いたもので、外から持ってきた絵は無い。
 * 絵文字にしないのは、端末ごとに形と色が変わって、押せるボタンに見えにくいため
 * （反応と「手を挙げる」だけは、気持ちを伝える中身なので絵文字のまま）。
 */
import { computed } from 'vue'

const props = defineProps({
  name: { type: String, required: true },
  size: { type: [Number, String], default: 22 },
})

const SLASH = { d: 'M4 4l16 16' }

const ICONS = {
  mic: [{ r: [9, 3, 6, 11, 3] }, { d: 'M5.5 11a6.5 6.5 0 0 0 13 0' }, { d: 'M12 17.5V21' }, { d: 'M8.5 21h7' }],
  'mic-off': [{ r: [9, 3, 6, 11, 3] }, { d: 'M5.5 11a6.5 6.5 0 0 0 13 0' }, { d: 'M12 17.5V21' }, { d: 'M8.5 21h7' }, SLASH],
  video: [{ r: [3, 6, 12, 12, 2.5] }, { d: 'M15 10.5l5.5-3v9l-5.5-3z' }],
  'video-off': [{ r: [3, 6, 12, 12, 2.5] }, { d: 'M15 10.5l5.5-3v9l-5.5-3z' }, SLASH],
  share: [{ r: [3, 4, 18, 12, 2] }, { d: 'M8 20h8' }, { d: 'M12 13V7.5' }, { d: 'M9.5 10L12 7.5l2.5 2.5' }],
  people: [{ c: [9, 8, 3.2] }, { d: 'M3 19c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5' }, { c: [17, 9, 2.4] }, { d: 'M16.6 13.6c2.5.3 4.4 2 4.4 4.9' }],
  chat: [{ d: 'M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.5 4v-4H6.5A2.5 2.5 0 0 1 4 13.5z' }],
  record: [{ c: [12, 12, 8.5] }, { c: [12, 12, 3.6], fill: true }],
  stop: [{ c: [12, 12, 8.5] }, { r: [9, 9, 6, 6, 1], fill: true }],
  smile: [{ c: [12, 12, 9] }, { d: 'M8.5 14c.9 1.3 2.1 2 3.5 2s2.6-.7 3.5-2' }, { c: [9, 10, 0.9], fill: true }, { c: [15, 10, 0.9], fill: true }],
  more: [{ c: [6, 12, 1.5], fill: true }, { c: [12, 12, 1.5], fill: true }, { c: [18, 12, 1.5], fill: true }],
  up: [{ d: 'M6 14l6-6 6 6' }],
  down: [{ d: 'M6 10l6 6 6-6' }],
  check: [{ d: 'M5 12.5l4.5 4.5L19 7.5' }],
  grid: [{ r: [4, 4, 7, 7, 1.5] }, { r: [13, 4, 7, 7, 1.5] }, { r: [4, 13, 7, 7, 1.5] }, { r: [13, 13, 7, 7, 1.5] }],
  speaker: [{ r: [3, 5, 12, 14, 2] }, { r: [17, 5, 4, 4, 1] }, { r: [17, 10, 4, 4, 1] }, { r: [17, 15, 4, 4, 1] }],
  expand: [{ d: 'M4 9V5h4' }, { d: 'M20 9V5h-4' }, { d: 'M4 15v4h4' }, { d: 'M20 15v4h-4' }],
  shrink: [{ d: 'M9 4v4H5' }, { d: 'M15 4v4h4' }, { d: 'M9 20v-4H5' }, { d: 'M15 20v-4h4' }],
  info: [{ c: [12, 12, 9] }, { d: 'M12 11v5.5' }, { c: [12, 7.8, 0.9], fill: true }],
  settings: [{ d: 'M4 7h9' }, { d: 'M19 7h1' }, { c: [16, 7, 2.2] }, { d: 'M4 12h2' }, { d: 'M12 12h8' }, { c: [9, 12, 2.2] }, { d: 'M4 17h10' }, { d: 'M20 17h0' }, { c: [17, 17, 2.2] }],
  pin: [{ d: 'M9 4h6l-1 6 3 3H7l3-3z' }, { d: 'M12 13v7' }],
  close: [{ d: 'M6 6l12 12' }, { d: 'M18 6L6 18' }],
  link: [{ d: 'M10.5 13.5a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1.2 1.2' }, { d: 'M13.5 10.5a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1.2-1.2' }],
  bell: [{ d: 'M6 16v-5a6 6 0 0 1 12 0v5l1.5 2h-15z' }, { d: 'M10 20a2 2 0 0 0 4 0' }],
  send: [{ d: 'M4 12l16-8-6 16-3-6.5z' }],
  clip: [{ d: 'M8 12.5l6.2-6.2a3 3 0 0 1 4.3 4.3l-8 8a4.5 4.5 0 0 1-6.4-6.4l7.5-7.5' }],
  'user-x': [{ c: [10, 8, 3.5] }, { d: 'M3.5 20c0-3.6 2.9-6 6.5-6 1.2 0 2.3.3 3.3.7' }, { d: 'M16 15l5 5' }, { d: 'M21 15l-5 5' }],
  flip: [{ d: 'M4 9a8 8 0 0 1 14-3l2 2' }, { d: 'M20 4v4h-4' }, { d: 'M20 15a8 8 0 0 1-14 3l-2-2' }, { d: 'M4 20v-4h4' }],
  calendar: [{ r: [4, 5, 16, 15, 2] }, { d: 'M4 10h16' }, { d: 'M8 3v4' }, { d: 'M16 3v4' }],
  plus: [{ d: 'M12 5v14' }, { d: 'M5 12h14' }],
  volume: [{ d: 'M4 10v4h3l5 4V6l-5 4z' }, { d: 'M15.5 9a4 4 0 0 1 0 6' }, { d: 'M18 6.5a8 8 0 0 1 0 11' }],
  download: [{ d: 'M12 4v11' }, { d: 'M7.5 11l4.5 4.5 4.5-4.5' }, { d: 'M5 19h14' }],
  sparkle: [{ d: 'M11 4l1.7 4.3L17 10l-4.3 1.7L11 16l-1.7-4.3L5 10l4.3-1.7z' }, { d: 'M18 15l.8 2.2L21 18l-2.2.8L18 21l-.8-2.2L15 18l2.2-.8z' }],
  hangup: [{ d: 'M3.5 14.5c5-4.7 12-4.7 17 0l-1.8 2.7-3.7-1.4v-2.6c-2-.6-4-.6-6 0v2.6l-3.7 1.4z' }],
}

const shapes = computed(() => ICONS[props.name] || [])
</script>
