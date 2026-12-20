<template>
  <div class="min-w-0">
    <!-- 送る前のファイル -->
    <div v-if="files.length" class="flex flex-wrap gap-2 mb-2">
      <div v-for="(f, i) in files" :key="i" class="flex items-center gap-2 bg-gray-100 rounded-lg pl-1 pr-2 py-1 max-w-full">
        <img v-if="f.preview" :src="f.preview" alt="" class="w-9 h-9 rounded object-cover shrink-0" />
        <span v-else class="w-9 h-9 rounded bg-white flex items-center justify-center text-xs text-gray-500 shrink-0">PDF</span>
        <span class="text-xs text-gray-700 truncate max-w-[10rem]">{{ f.file.name }}</span>
        <button type="button" @click="removeFile(i)" :aria-label="t('messages.removeFile')"
          class="text-gray-400 hover:text-gray-700 text-sm cursor-pointer">✕</button>
      </div>
    </div>

    <div class="flex items-end gap-2">
      <button type="button" @click="fileInput?.click()" :title="t('messages.attach')" :aria-label="t('messages.attach')"
        class="shrink-0 w-10 h-10 rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-50 hover:text-gray-700 flex items-center justify-center cursor-pointer text-lg">📎</button>
      <input ref="fileInput" type="file" multiple class="hidden" :accept="limits.accept.join(',')" @change="onPick" />
      <textarea
        ref="textarea"
        v-model="body"
        rows="1"
        :placeholder="placeholder"
        :maxlength="10000"
        @keydown="onKeydown"
        @paste="onPaste"
        @input="autosize"
        class="flex-1 min-w-0 resize-none border border-gray-200 rounded-lg px-3 py-2 text-sm leading-6 focus:outline-none focus:ring-2 focus:ring-indigo-500 max-h-48"
      ></textarea>
      <button type="button" @click="submit" :disabled="sending || (!body.trim() && !files.length)"
        class="shrink-0 h-10 bg-indigo-600 text-white px-4 rounded-lg text-sm hover:bg-indigo-700 disabled:opacity-40 cursor-pointer disabled:cursor-default">
        {{ sending ? t('messages.sending') : (submitLabel || t('messages.send')) }}
      </button>
      <button v-if="cancellable" type="button" @click="$emit('cancel')"
        class="shrink-0 h-10 px-3 border border-gray-200 rounded-lg text-sm text-gray-500 cursor-pointer">{{ t('common.cancel') }}</button>
    </div>

    <p v-if="error" class="text-xs text-red-600 mt-1">{{ error }}</p>
    <p v-else-if="showHint" class="text-[11px] text-gray-400 mt-1">
      {{ sendsOnEnter ? t('messages.enterHint') : t('messages.pasteHint') }}
    </p>
  </div>
</template>

<script setup>
import { ref, watch, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { useI18n } from 'vue-i18n'
import { loadDraft, saveDraft, checkFiles, enterSends, DEFAULT_LIMITS } from '../../services/messages'

const props = defineProps({
  placeholder: { type: String, default: '' },
  // 書きかけを残す場所（null なら残さない）
  draftUser: { type: [Number, String], default: null },
  draftKey: { type: String, default: null },
  limits: { type: Object, default: () => DEFAULT_LIMITS },
  // 送る処理。({ body, files }) => Promise。失敗したら投げる。
  send: { type: Function, required: true },
  initial: { type: String, default: '' },
  submitLabel: { type: String, default: '' },
  cancellable: { type: Boolean, default: false },
  allowFiles: { type: Boolean, default: true },
  showHint: { type: Boolean, default: true },
  autofocus: { type: Boolean, default: false },
})
defineEmits(['cancel'])
const { t } = useI18n()

const body = ref(props.initial || loadDraft(props.draftUser, props.draftKey))
const files = ref([])
const sending = ref(false)
const error = ref('')
const textarea = ref(null)
const fileInput = ref(null)
const sendsOnEnter = enterSends()

// 置き場所が替わったら、その場所の書きかけに入れ替える。
watch(() => props.draftKey, (key, old) => {
  saveDraft(props.draftUser, old, body.value)
  body.value = loadDraft(props.draftUser, key)
  clearFiles()
  error.value = ''
  nextTick(autosize)
})

let draftTimer = null
watch(body, () => {
  clearTimeout(draftTimer)
  draftTimer = setTimeout(() => saveDraft(props.draftUser, props.draftKey, body.value), 400)
})

onMounted(() => {
  autosize()
  if (props.autofocus) textarea.value?.focus()
})
onBeforeUnmount(() => {
  clearTimeout(draftTimer)
  saveDraft(props.draftUser, props.draftKey, body.value)
  clearFiles()
})

function autosize() {
  const el = textarea.value
  if (!el) return
  el.style.height = 'auto'
  el.style.height = Math.min(el.scrollHeight, 192) + 'px'
}

function onKeydown(e) {
  if (e.key !== 'Enter' || e.shiftKey) return
  // 日本語入力の変換を確定する Enter では送らない。
  if (e.isComposing || e.keyCode === 229) return
  if (!sendsOnEnter && !(e.metaKey || e.ctrlKey)) return
  e.preventDefault()
  submit()
}

function onPaste(e) {
  if (!props.allowFiles) return
  const pasted = Array.from(e.clipboardData?.files || [])
  if (pasted.length) {
    e.preventDefault()
    addFiles(pasted)
  }
}

function onPick(e) {
  addFiles(Array.from(e.target.files || []))
  e.target.value = ''
}

/** 外から（画面へのドラッグ＆ドロップ）も呼ぶ。 */
function addFiles(list) {
  if (!props.allowFiles || !list.length) return
  const next = [...files.value.map((f) => f.file), ...list]
  const problem = checkFiles(next, props.limits)
  if (problem) {
    error.value = t(problem.key, problem.params)
    return
  }
  error.value = ''
  for (const file of list) {
    files.value.push({ file, preview: file.type.startsWith('image/') ? URL.createObjectURL(file) : null })
  }
}

function removeFile(i) {
  const [f] = files.value.splice(i, 1)
  if (f?.preview) URL.revokeObjectURL(f.preview)
}

function clearFiles() {
  files.value.forEach((f) => f.preview && URL.revokeObjectURL(f.preview))
  files.value = []
}

async function submit() {
  if (sending.value || (!body.value.trim() && !files.value.length)) return
  sending.value = true
  error.value = ''
  try {
    await props.send({ body: body.value, files: files.value.map((f) => f.file) })
    body.value = ''
    saveDraft(props.draftUser, props.draftKey, '')
    clearFiles()
    await nextTick()
    autosize()
    textarea.value?.focus()
  } catch (e) {
    const data = e?.response?.data
    if (e?.response?.status === 429) error.value = t('messages.tooFast')
    else if (data?.attachment_quota) error.value = t('messages.quotaReached')
    else if (e?.response?.status === 403 && data?.view_as) error.value = ''
    else if (e?.response?.status === 422 && Object.keys(data?.errors || {}).some((k) => k.startsWith('files'))) error.value = t('messages.fileRejected')
    else if (e?.response?.status === 422 && data?.message) error.value = t('messages.closed')
    else error.value = t('messages.sendFailed')
  } finally {
    sending.value = false
  }
}

function focus() {
  textarea.value?.focus()
}

defineExpose({ addFiles, focus })
</script>
