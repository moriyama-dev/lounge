<template>
  <div class="flex flex-col h-full min-h-0">
    <div class="px-4 h-12 shrink-0 border-b border-white/10 flex items-center justify-between">
      <h2 class="text-sm font-medium text-white font-sans tracking-normal">{{ t('meeting.people.title', { n: inCount }) }}</h2>
      <button type="button" @click="$emit('close')" class="p-1.5 rounded-lg text-white/50 hover:text-white hover:bg-white/10 cursor-pointer"
        :aria-label="t('meeting.close')"><MeetingIcon name="close" :size="17" /></button>
    </div>

    <ul class="flex-1 overflow-y-auto py-2">
      <li v-for="row in rows" :key="row.userId" class="relative px-3">
        <div class="flex items-center gap-2.5 px-1.5 py-2 rounded-lg" :class="row.status === 'in' ? '' : 'opacity-60'">
          <div class="relative w-8 h-8 shrink-0 rounded-full bg-white/10 flex items-center justify-center text-xs font-semibold text-white/80">
            {{ initial(row.name) }}
            <span v-if="row.hand" class="absolute -top-1.5 -right-1.5 text-sm leading-none" :title="t('meeting.handRaised')">✋</span>
          </div>
          <div class="min-w-0 flex-1">
            <div class="text-sm text-white truncate">
              {{ row.name }}<span v-if="row.self" class="text-white/50">{{ t('meeting.people.me') }}</span>
            </div>
            <div class="text-[11px] truncate" :class="row.status === 'in' ? 'text-white/45' : 'text-white/60'">
              <span v-if="row.isHost" class="text-gold">{{ t('meeting.host') }}</span>
              <span v-if="row.isHost && statusText(row)"> · </span>{{ statusText(row) }}
            </div>
          </div>

          <template v-if="row.status === 'in'">
            <span v-if="row.rec" class="text-red-400 text-[10px] font-semibold shrink-0">REC</span>
            <span class="shrink-0" :class="row.mic ? 'text-white/60' : 'text-red-400'" :title="t(row.mic ? 'meeting.people.micOn' : 'meeting.muted')">
              <MeetingIcon :name="row.mic ? 'mic' : 'mic-off'" :size="16" />
            </span>
            <span class="shrink-0" :class="row.cam ? 'text-white/60' : 'text-red-400'" :title="t(row.cam ? 'meeting.people.camOn' : 'meeting.people.camOff')">
              <MeetingIcon :name="row.cam ? 'video' : 'video-off'" :size="16" />
            </span>
          </template>
          <button v-else-if="row.status !== 'removed' && canRing" type="button" :disabled="ringing === row.userId" @click="$emit('ring', row.userId)"
            class="shrink-0 px-2.5 h-7 rounded-full bg-white/10 hover:bg-white/20 text-xs text-white disabled:opacity-50 cursor-pointer">
            {{ t('meeting.people.ring') }}
          </button>

          <!-- ホストだけの操作 -->
          <button v-if="isHost && !row.self && row.status !== 'removed'" type="button" @click.stop="openMenu = openMenu === row.userId ? null : row.userId"
            class="shrink-0 p-1 rounded-md text-white/50 hover:text-white hover:bg-white/10 cursor-pointer"
            :aria-label="t('meeting.people.actionsFor', { name: row.name })" :aria-expanded="openMenu === row.userId">
            <MeetingIcon name="more" :size="18" />
          </button>
        </div>

        <div v-if="openMenu === row.userId" class="mtg-menu right-3 top-11 w-56" @click.stop>
          <template v-if="row.status === 'in'">
            <button v-if="row.mic" type="button" class="mtg-menu-item" @click="host(row, 'mute')">{{ t('meeting.people.mute') }}</button>
            <button v-else type="button" class="mtg-menu-item" @click="host(row, 'ask-unmute')">{{ t('meeting.people.askUnmute') }}</button>
            <button v-if="row.cam" type="button" class="mtg-menu-item" @click="host(row, 'stop-video')">{{ t('meeting.people.stopVideo') }}</button>
            <button v-if="row.hand" type="button" class="mtg-menu-item" @click="host(row, 'lower-hand')">{{ t('meeting.people.lowerHand') }}</button>
            <button v-if="canGrantRecording" type="button" class="mtg-menu-item" @click="host(row, row.canRecord ? 'deny-rec' : 'allow-rec')">
              {{ t(row.canRecord ? 'meeting.people.denyRecord' : 'meeting.people.allowRecord') }}
            </button>
            <div class="my-1 border-t border-white/10"></div>
          </template>
          <button type="button" class="mtg-menu-item text-red-300" @click="remove(row)">{{ t('meeting.people.remove') }}</button>
        </div>
      </li>
    </ul>

    <p v-if="note" class="px-4 pb-2 text-xs text-emerald-300" role="status">{{ note }}</p>

    <div class="p-3 border-t border-white/10 grid gap-2" :class="isHost ? 'grid-cols-2' : 'grid-cols-1'">
      <button type="button" @click.stop="inviteOpen = !inviteOpen" class="mtg-ghost relative justify-center" :aria-expanded="inviteOpen">
        {{ t('meeting.people.invite') }}
      </button>
      <button v-if="isHost" type="button" @click="$emit('mute-all')" class="mtg-ghost justify-center">{{ t('meeting.people.muteAll') }}</button>

      <div v-if="inviteOpen" class="mtg-menu left-3 right-3 bottom-16" @click.stop>
        <button v-if="canRing" type="button" class="mtg-menu-item" :disabled="!waiting.length" @click="ringAll">
          <MeetingIcon name="bell" :size="16" />
          <span>{{ t('meeting.people.ringAll') }}<span class="block text-[11px] text-white/45">{{ waiting.length ? t('meeting.people.ringAllHelp', { n: waiting.length }) : t('meeting.people.ringNobody') }}</span></span>
        </button>
        <button type="button" class="mtg-menu-item" @click="copy">
          <MeetingIcon name="link" :size="16" />
          <span>{{ t('meeting.people.copyLink') }}<span class="block text-[11px] text-white/45">{{ t('meeting.people.copyLinkHelp') }}</span></span>
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
/*
 * 参加者の欄（§32）。
 * rows: [{ userId, name, self, isHost, status: 'in' | 'ringing' | 'away' | 'declined' | 'removed', mic, cam, hand, rec, canRecord }]
 * 呼ばれているのに入っていない人も並べる（呼び出し中・不在・辞退）。ここから呼び直せる。
 */
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import MeetingIcon from './MeetingIcon.vue'

const props = defineProps({
  rows: { type: Array, required: true },
  isHost: { type: Boolean, default: false },
  canRing: { type: Boolean, default: true },
  canGrantRecording: { type: Boolean, default: false },
  ringing: { type: Number, default: null },
  // 直前の操作の結果（「2 人を呼び出しました」など）。
  note: { type: String, default: '' },
})
const emit = defineEmits(['close', 'ring', 'host', 'remove', 'mute-all', 'copy-link'])
const { t } = useI18n()

const openMenu = ref(null)
const inviteOpen = ref(false)

const inCount = computed(() => props.rows.filter((r) => r.status === 'in').length)
const waiting = computed(() => props.rows.filter((r) => !r.self && r.status !== 'in' && r.status !== 'removed'))

function initial(name) {
  return String(name || '?').trim().charAt(0).toUpperCase()
}

function statusText(row) {
  if (row.status === 'in') return ''
  return t('meeting.people.status.' + row.status)
}

function host(row, action) {
  openMenu.value = null
  emit('host', row.userId, action)
}

function remove(row) {
  openMenu.value = null
  emit('remove', row)
}

function ringAll() {
  inviteOpen.value = false
  emit('ring', null)
}

function copy() {
  inviteOpen.value = false
  emit('copy-link')
}

function closeMenus() {
  openMenu.value = null
  inviteOpen.value = false
}

onMounted(() => document.addEventListener('click', closeMenus))
onBeforeUnmount(() => document.removeEventListener('click', closeMenus))
</script>
