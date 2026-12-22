<template>
  <audio ref="el" autoplay playsinline></audio>
</template>

<script setup>
/*
 * 相手の音を鳴らす、見えない部品（§32）。相手 1 人（と、音つきの共有画面 1 つ）につき 1 つ。
 *
 * 映像の枠（MeetingTile）は全部ミュートにして、音はここだけで鳴らす。枠は表示の切り替えや
 * ピン留めで作り直されるので、音まで一緒に持たせると、そのたびに声が途切れるため。
 * スピーカーを選べるブラウザでは、選んだ出力先（sinkId）から鳴らす。
 */
import { ref, watch, onMounted, onBeforeUnmount } from 'vue'

const props = defineProps({
  stream: { type: Object, default: null },
  sinkId: { type: String, default: null },
})
const emit = defineEmits(['blocked'])
const el = ref(null)

function attach() {
  if (!el.value) return
  if (el.value.srcObject !== props.stream) el.value.srcObject = props.stream || null
  if (!props.stream) return
  // 自動再生を止められたら、親が「クリックして音声を再生」を出す。
  el.value.play?.().catch(() => emit('blocked'))
}

function applySink() {
  if (!el.value?.setSinkId) return
  el.value.setSinkId(props.sinkId || '').catch(() => {})
}

onMounted(() => { applySink(); attach() })
watch(() => props.stream, attach)
watch(() => props.sinkId, applySink)
onBeforeUnmount(() => { if (el.value) el.value.srcObject = null })

defineExpose({ play: attach })
</script>
