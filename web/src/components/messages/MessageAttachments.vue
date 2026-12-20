<template>
  <div v-if="items.length" class="flex flex-wrap gap-2 mt-2">
    <template v-for="a in items" :key="a.id">
      <button v-if="a.is_image" type="button" @click="zoom(a)" :title="a.filename"
        class="block rounded-lg overflow-hidden border border-gray-200 bg-gray-50 cursor-zoom-in">
        <img v-if="urls[a.id]" :src="urls[a.id]" :alt="a.filename" class="max-h-40 max-w-[16rem] object-contain" />
        <span v-else class="flex w-40 h-24 items-center justify-center text-xs text-gray-400">{{ failed[a.id] ? t('messages.loadFailed') : '…' }}</span>
      </button>
      <button v-else type="button" @click="open(a)"
        class="flex items-center gap-2 border border-gray-200 rounded-lg px-3 py-2 bg-white hover:bg-gray-50 cursor-pointer max-w-full">
        <span class="text-xs font-semibold text-red-700 bg-red-50 rounded px-1.5 py-0.5 shrink-0">PDF</span>
        <span class="text-sm text-gray-700 truncate max-w-[14rem]">{{ a.filename }}</span>
        <span class="text-xs text-gray-400 shrink-0">{{ formatSize(a.size) }}</span>
      </button>
    </template>

    <!-- 画像を大きく見る -->
    <Teleport to="body">
      <div v-if="zoomed" class="fixed inset-0 z-50 bg-black/80 flex flex-col items-center justify-center p-4" @click.self="zoomed = null">
        <img :src="urls[zoomed.id]" :alt="zoomed.filename" class="max-w-full max-h-[85vh] object-contain rounded" />
        <div class="mt-3 flex gap-3">
          <a :href="urls[zoomed.id]" :download="zoomed.filename" class="text-sm text-white underline">{{ t('messages.download') }}</a>
          <button type="button" @click="zoomed = null" class="text-sm text-white underline cursor-pointer">{{ t('messages.close') }}</button>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<script setup>
import { ref, reactive, watch, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import { attachmentUrl, openAttachment, formatSize } from '../../services/messages'

const props = defineProps({ items: { type: Array, default: () => [] } })
const { t } = useI18n()
const urls = reactive({})
const failed = reactive({})
const zoomed = ref(null)

watch(() => props.items, (list) => {
  for (const a of list) {
    if (!a.is_image || urls[a.id]) continue
    attachmentUrl(a.id).then((u) => { urls[a.id] = u }).catch(() => { failed[a.id] = true })
  }
}, { immediate: true })

function zoom(a) {
  if (urls[a.id]) zoomed.value = a
}

async function open(a) {
  try { await openAttachment(a) } catch { failed[a.id] = true }
}

function onKey(e) {
  if (e.key === 'Escape') zoomed.value = null
}
window.addEventListener('keydown', onKey)
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>
