<template>
  <div class="flex flex-col h-full min-h-0">
    <div class="px-4 h-12 shrink-0 border-b border-white/10 flex items-center justify-between">
      <h2 class="text-sm font-medium text-white font-sans tracking-normal">{{ t('meeting.chat.title') }}</h2>
      <button type="button" @click="$emit('close')" class="p-1.5 rounded-lg text-white/50 hover:text-white hover:bg-white/10 cursor-pointer"
        :aria-label="t('meeting.close')"><MeetingIcon name="close" :size="17" /></button>
    </div>

    <div ref="scroller" class="flex-1 overflow-y-auto p-3 space-y-3 select-text" aria-live="polite">
      <p v-if="!messages.length" class="text-white/40 text-xs text-center py-6 leading-relaxed px-2">{{ t('meeting.chat.empty') }}</p>

      <div v-for="(m, i) in messages" :key="i" :class="m.mine ? 'text-right' : ''">
        <div class="text-[11px] text-white/45 mb-0.5">
          {{ m.mine ? t('meeting.chat.me') : m.name }}
          <span v-if="m.direct" class="text-gold">{{ m.mine ? t('meeting.chat.directTo', { name: m.toName || '' }) : t('meeting.chat.directToMe') }}</span>
          · {{ time(m.at) }}
        </div>
        <div class="inline-block px-3 py-1.5 rounded-xl text-sm text-left break-words whitespace-pre-wrap max-w-full"
          :class="m.mine ? 'bg-indigo-500 text-white' : 'bg-white/10 text-white'">
          <a v-if="m.url" :href="m.url" :download="m.fileName" class="underline inline-flex items-center gap-1.5">
            <MeetingIcon name="download" :size="15" />{{ m.fileName }}（{{ formatSize(m.size || 0) }}）
          </a>
          <span v-else>{{ m.text }}</span>
        </div>
      </div>

      <div v-if="transfer" class="text-[11px] text-white/50 text-center">{{ t('meeting.chat.transferring', { name: transfer.name, pct: transfer.pct }) }}</div>
    </div>

    <form class="p-3 border-t border-white/10 space-y-2" @submit.prevent="send">
      <label class="flex items-center gap-2 text-xs text-white/55">
        <span class="shrink-0">{{ t('meeting.chat.to') }}</span>
        <select v-model="to" class="mtg-select !py-1 !text-xs flex-1" :aria-label="t('meeting.chat.to')">
          <option :value="0">{{ t('meeting.chat.everyone') }}</option>
          <option v-for="p in targets" :key="p.userId" :value="p.userId">{{ t('meeting.chat.onlyTo', { name: p.name }) }}</option>
          <option v-if="gone" :value="gone.userId">{{ t('meeting.chat.onlyToGone', { name: gone.name }) }}</option>
        </select>
      </label>
      <div class="flex items-end gap-1.5">
        <textarea ref="input" v-model="draft" rows="1" :placeholder="t(targets.length ? 'meeting.chat.placeholder' : 'meeting.chat.nobody')" maxlength="4000"
          class="flex-1 min-w-0 resize-none max-h-28 bg-white/10 text-white text-sm rounded-xl px-3 py-2 placeholder:text-white/35
                 focus:outline-none focus:ring-2 focus:ring-gold/60 select-text"
          @keydown.enter.exact="onEnter" @input="grow"></textarea>
        <button type="button" @click="fileInput?.click()" :title="t('meeting.chat.sendFile')" :aria-label="t('meeting.chat.sendFile')"
          class="p-2 rounded-lg text-white/60 hover:text-white hover:bg-white/10 cursor-pointer"><MeetingIcon name="clip" :size="19" /></button>
        <input ref="fileInput" type="file" class="hidden" @change="onFilePicked" />
        <button type="submit" :disabled="!draft.trim() || !!gone || !targets.length" :aria-label="t('meeting.chat.send')"
          class="p-2 rounded-lg bg-gold text-ink disabled:opacity-40 cursor-pointer"><MeetingIcon name="send" :size="19" /></button>
      </div>
      <p v-if="gone || error" class="text-xs text-amber-300" role="alert">{{ gone ? t('meeting.chat.targetGone', { name: gone.name }) : error }}</p>
    </form>
  </div>
</template>

<script setup>
/*
 * ミーティング中のチャット（§32）。相手のブラウザへ直接届き、サーバーには残らない。
 * 宛先を 1 人に絞ると、その人のブラウザにだけ送る。
 * 残したいやり取りは、メッセージ（§31）の方に書く。
 */
import { ref, computed, watch, nextTick, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { activeDateLocale } from '../../i18n'
import { formatSize, enterSends } from '../../services/messages'
import MeetingIcon from './MeetingIcon.vue'

const props = defineProps({
  messages: { type: Array, required: true },
  // 宛先に選べる相手（チャットがつながっている人）: [{ userId, name }]
  targets: { type: Array, default: () => [] },
  transfer: { type: Object, default: null },
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'send', 'file'])
const { t } = useI18n()

const draft = ref('')
const to = ref(0)
const scroller = ref(null)
const input = ref(null)
const fileInput = ref(null)

/*
 * 宛先に選んでいた人が、いなくなったとき。
 * 宛先を黙って「全員」に戻すと、1 人だけに書いたつもりの文が全員に届いてしまう。
 * 戻さずに、送れないことを伝えて、選び直してもらう。
 */
const lastNames = new Map()
const gone = computed(() => {
  if (!to.value || props.targets.some((p) => p.userId === to.value)) return null
  return { userId: to.value, name: lastNames.get(to.value) || '' }
})

function time(iso) {
  return iso ? new Date(iso).toLocaleTimeString(activeDateLocale(), { hour: '2-digit', minute: '2-digit' }) : ''
}

function send() {
  const text = draft.value.trim()
  // 相手がまだつながっていない間は、書いた文を消さずに待つ（送ったつもりで消えるのを防ぐ）。
  if (!text || gone.value || !props.targets.length) return
  emit('send', { text, to: to.value || null })
  draft.value = ''
  nextTick(grow)
}

function onEnter(e) {
  // 変換の確定の Enter では送らない。指で打つ端末では Enter は改行（メッセージの入力欄と同じ）。
  if (e.isComposing || !enterSends()) return
  e.preventDefault()
  send()
}

function grow() {
  const el = input.value
  if (!el) return
  el.style.height = 'auto'
  el.style.height = Math.min(el.scrollHeight, 112) + 'px'
}

function onFilePicked(e) {
  const file = e.target.files?.[0]
  e.target.value = ''
  if (file && !gone.value) emit('file', { file, to: to.value || null })
}

function toBottom() {
  nextTick(() => { if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight })
}

watch(() => props.messages.length, toBottom)
watch(() => props.targets, (list) => { for (const p of list) lastNames.set(p.userId, p.name) }, { immediate: true })
onMounted(() => { toBottom(); input.value?.focus() })
</script>
