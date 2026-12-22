<template>
  <!-- 「プロジェクトへ移しました」の目印 -->
  <div v-if="msg.kind === 'moved'" class="flex items-center gap-2 text-xs text-gray-500 py-1">
    <span>📁</span>
    <span>
      {{ t('messages.movedNote', { name: personName(msg.user, t), project: msg.meta?.project_title || '' }) }}
      <router-link :to="`/messages?project=${msg.meta?.project_id}`" class="text-indigo-600 hover:underline ml-1">{{ t('messages.openMoved') }}</router-link>
    </span>
  </div>

  <!-- ミーティングの目印（§32）。進行中は「参加」、終わった後は記録になる。 -->
  <MeetingCard v-else-if="msg.kind === 'call'" :msg="msg" @refresh="$emit('refresh')" />

  <div v-else :id="`msg-${msg.id}`" class="group" :data-new="isNew ? '1' : null">
    <div class="flex gap-3" :class="isNew ? 'bg-gold/10 -mx-2 px-2 py-1 rounded-lg' : ''">
      <div class="shrink-0 rounded-full flex items-center justify-center font-bold"
        :class="[depth === 0 ? 'w-9 h-9 text-xs' : 'w-7 h-7 text-[10px]', msg.user?.role === 'developer' ? 'bg-ink text-white' : 'bg-indigo-100 text-indigo-700']">
        {{ initials(msg.user?.name) }}
      </div>
      <div class="min-w-0 flex-1">
        <div class="flex items-baseline flex-wrap gap-x-2">
          <span class="font-semibold text-sm text-gray-800">{{ personName(msg.user, t) }}</span>
          <span class="text-xs text-gray-400">{{ formatDate(msg.created_at) }}</span>
          <span v-if="msg.edited_at" class="text-xs text-gray-400">{{ t('messages.edited') }}</span>
          <span v-if="isNew" class="text-[10px] font-semibold text-amber-800 bg-gold/30 rounded px-1.5">{{ t('messages.newBadge') }}</span>
        </div>

        <div v-if="editing" class="mt-1">
          <MessageComposer :initial="msg.body" :send="saveEdit" :allow-files="false" :show-hint="false"
            :submit-label="t('common.save')" cancellable autofocus @cancel="editing = false" />
        </div>
        <template v-else>
          <div v-if="msg.body" class="text-sm text-gray-700 whitespace-pre-wrap break-words mt-0.5">{{ msg.body }}</div>
          <MessageAttachments :items="msg.attachments || []" />
        </template>

        <!-- リアクションと操作 -->
        <div class="flex flex-wrap items-center gap-1.5 mt-1.5">
          <button v-for="r in msg.reactions || []" :key="r.key" type="button" @click="react(r.key)"
            :title="r.names.join(', ')"
            class="h-6 px-2 rounded-full border text-xs flex items-center gap-1 cursor-pointer"
            :class="r.mine ? 'border-indigo-400 bg-indigo-50 text-indigo-800' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'">
            <span>{{ r.emoji }}</span><span>{{ r.count }}</span>
          </button>
          <span class="flex items-center gap-1 transition md:opacity-40 md:group-hover:opacity-100 md:focus-within:opacity-100">
            <button v-for="(emoji, key) in quickReactions" :key="key" type="button" @click="react(key)"
              :title="t(`messages.reactionTitle.${key}`)" :aria-label="t(`messages.reactionTitle.${key}`)"
              class="h-6 w-7 rounded-full text-sm hover:bg-gray-100 cursor-pointer">{{ emoji }}</button>
            <button type="button" @click="startReply" class="h-6 px-2 rounded-full text-xs text-gray-500 hover:bg-gray-100 hover:text-gray-800 cursor-pointer">{{ t('messages.reply') }}</button>
            <button v-if="msg.can_edit && !editing" type="button" @click="editing = true"
              class="h-6 px-2 rounded-full text-xs text-gray-500 hover:bg-gray-100 hover:text-gray-800 cursor-pointer">{{ t('messages.edit') }}</button>
            <template v-if="isDeveloper && depth === 0">
              <button v-if="canRequest" type="button" @click="$emit('to-request', msg)"
                class="h-6 px-2 rounded-full text-xs text-gray-500 hover:bg-gray-100 hover:text-gray-800 cursor-pointer">{{ t('messages.toRequest') }}</button>
              <button v-if="msg.dm_user_id && canMove" type="button" @click="$emit('move', msg)"
                class="h-6 px-2 rounded-full text-xs text-gray-500 hover:bg-gray-100 hover:text-gray-800 cursor-pointer">{{ t('messages.moveToProject') }}</button>
            </template>
          </span>
        </div>
        <p v-if="actionError" class="text-xs text-red-600 mt-1">{{ actionError }}</p>

        <!-- 返信 -->
        <div v-if="msg.replies?.length" class="mt-3 space-y-3 border-l-2 border-gray-100 pl-3">
          <MessageItem v-for="r in msg.replies" :key="r.id" :msg="r" :depth="depth + 1" :me="me"
            :is-developer="isDeveloper" :last-read-id="lastReadId" :limits="limits" :can-request="canRequest" :can-move="canMove"
            @reply="(m) => $emit('reply', m)" @changed="(m) => $emit('changed', m)"
            @to-request="(m) => $emit('to-request', m)" @move="(m) => $emit('move', m)" @refresh="$emit('refresh')" />
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '../../api'
import { personName } from '../../services/people'
import { activeDateLocale } from '../../i18n'
import { DEFAULT_LIMITS } from '../../services/messages'
import MessageComposer from './MessageComposer.vue'
import MessageAttachments from './MessageAttachments.vue'
import MeetingCard from '../meeting/MeetingCard.vue'

defineOptions({ name: 'MessageItem' })

const props = defineProps({
  msg: { type: Object, required: true },
  depth: { type: Number, default: 0 },
  me: { type: Number, default: null },
  isDeveloper: { type: Boolean, default: false },
  lastReadId: { type: Number, default: 0 },
  limits: { type: Object, default: () => DEFAULT_LIMITS },
  // developer の「依頼にする」「プロジェクトへ移す」を出すか（相手の会社・プロジェクトが無ければ出さない）
  canRequest: { type: Boolean, default: false },
  canMove: { type: Boolean, default: false },
})
const emit = defineEmits(['reply', 'changed', 'to-request', 'move', 'refresh'])
const { t } = useI18n()
const editing = ref(false)
const actionError = ref('')

const quickReactions = computed(() => props.limits.reactions || DEFAULT_LIMITS.reactions)
const isNew = computed(() => props.msg.id > props.lastReadId && props.msg.user?.id !== props.me)

function initials(name) {
  if (!name) return '?'
  return name.split(' ').map((w) => w[0]).join('').slice(0, 2).toUpperCase()
}

function formatDate(d) {
  if (!d) return ''
  return new Date(d).toLocaleString(activeDateLocale(), { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function startReply() {
  emit('reply', props.msg)
}

async function react(key) {
  actionError.value = ''
  try {
    const res = await api.post(`/messages/${props.msg.id}/reactions`, { emoji: key })
    emit('changed', res.data.data)
  } catch (e) {
    if (!e?.response?.data?.view_as) actionError.value = t('messages.actionFailed')
  }
}

async function saveEdit({ body }) {
  try {
    const res = await api.patch(`/messages/${props.msg.id}`, { body })
    editing.value = false
    emit('changed', res.data.data)
  } catch (e) {
    if (e?.response?.data?.edit_expired) {
      editing.value = false
      actionError.value = t('messages.editExpired')
      return
    }
    throw e
  }
}
</script>
