<template>
  <div class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4" @click.self="$emit('close')">
    <form class="bg-white rounded-xl shadow-xl w-full max-w-md max-h-[calc(100dvh-2rem)] overflow-y-auto p-6" role="dialog" aria-modal="true"
      :aria-label="heading" @submit.prevent="submit">
      <h2 class="font-serif text-lg font-semibold text-ink mb-1">{{ heading }}</h2>
      <p class="text-sm text-gray-500 mb-5 truncate">{{ channelLabel }}</p>

      <template v-if="mode === 'schedule'">
        <label class="block mb-4">
          <span class="text-sm text-gray-600">{{ t('meeting.schedule.when') }}</span>
          <input v-model="form.scheduled_at" type="datetime-local" required :min="minValue"
            class="mt-1 w-full border border-mist rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <span class="block text-xs text-gray-400 mt-1">{{ t('meeting.schedule.whenHelp') }}</span>
        </label>
        <label class="block mb-4">
          <span class="text-sm text-gray-600">{{ t('meeting.schedule.subject') }}</span>
          <input v-model="form.title" maxlength="255" :placeholder="t('meeting.schedule.subjectPlaceholder')"
            class="mt-1 w-full border border-mist rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </label>
      </template>
      <p v-else class="text-sm text-gray-600 mb-4 leading-relaxed">{{ t('meeting.schedule.pickLead', { n: maxOthers }) }}</p>

      <fieldset v-if="invitees.length" class="mb-2">
        <legend class="text-sm text-gray-600">{{ t('meeting.schedule.who') }}</legend>
        <div class="mt-1.5 flex flex-wrap gap-2">
          <label v-for="u in invitees" :key="u.id"
            class="flex items-center gap-2 border rounded-lg px-3 py-1.5 text-sm cursor-pointer"
            :class="form.user_ids.includes(u.id) ? 'bg-indigo-50 border-indigo-200' : 'border-mist'">
            <input type="checkbox" :value="u.id" v-model="form.user_ids" :disabled="!form.user_ids.includes(u.id) && form.user_ids.length >= maxOthers" />
            {{ u.name }}
          </label>
        </div>
        <p class="text-xs text-gray-400 mt-1.5">
          {{ mode === 'schedule' ? t('meeting.schedule.whoHelp', { n: maxParticipants }) : t('meeting.schedule.whoHelpPick', { n: maxParticipants }) }}
        </p>
      </fieldset>
      <p v-else-if="loaded" class="text-sm text-gray-500 mb-2">{{ t('meeting.schedule.nobody') }}</p>

      <p v-if="error" class="text-sm text-red-600 mt-3" role="alert">{{ error }}</p>

      <div class="flex justify-end gap-2 mt-6">
        <button type="button" @click="$emit('close')" class="px-4 py-2 border rounded-lg text-sm text-gray-600 cursor-pointer">{{ t('common.cancel') }}</button>
        <button type="submit" :disabled="saving || busy || (mode === 'pick' && !form.user_ids.length)"
          class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm hover:bg-indigo-700 disabled:opacity-40 cursor-pointer">
          {{ mode === 'schedule' ? t('meeting.schedule.submit') : t('meeting.startNow') }}
        </button>
      </div>
    </form>
  </div>
</template>

<script setup>
/*
 * ミーティングの予約（mode: schedule）と、今すぐ始めるときに呼ぶ人を選ぶ窓（mode: pick）。§32
 * pick は、その置き場所の人数が 1 つのミーティングに入れる人数より多いときだけ出る。
 */
import { ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import api from '../../api'
import { fetchInvitees, scheduleMeeting, defaultScheduleValue, meetingErrorMessage } from '../../services/meetings'
import { useAuthStore } from '../../stores/auth'

const props = defineProps({
  channel: { type: Object, required: true },
  channelLabel: { type: String, default: '' },
  mode: { type: String, default: 'schedule' },
  // pick のとき、親が「開始」を実行している最中。
  busy: { type: Boolean, default: false },
  // pick のとき、親の開始が失敗した理由。
  startError: { type: String, default: '' },
})
const emit = defineEmits(['close', 'scheduled', 'start'])
const { t } = useI18n()
const auth = useAuthStore()

const invitees = ref([])
const loaded = ref(false)
const maxParticipants = ref(4)
const saving = ref(false)
const localError = ref('')
const form = ref({ title: '', scheduled_at: defaultScheduleValue(), user_ids: [] })

const heading = computed(() => (props.mode === 'schedule' ? t('meeting.schedule.title') : t('meeting.schedule.pickTitle')))
const error = computed(() => localError.value || props.startError)
// 自分の分を引いた、呼べる人数。
const maxOthers = computed(() => Math.max(1, maxParticipants.value - 1))
const minValue = computed(() => {
  const d = new Date()
  const pad = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
})

async function submit() {
  localError.value = ''
  if (props.mode === 'pick') {
    emit('start', [...form.value.user_ids])
    return
  }

  if (!form.value.scheduled_at || new Date(form.value.scheduled_at) <= new Date()) {
    localError.value = t('meeting.schedule.past')
    return
  }
  saving.value = true
  try {
    const call = await scheduleMeeting(props.channel, {
      title: form.value.title.trim(),
      scheduledAt: form.value.scheduled_at,
      // 全員を選んだままなら、宛先は送らない（サーバーが「その置き場所の全員」として扱う）。
      userIds: form.value.user_ids.length === invitees.value.length ? null : form.value.user_ids,
    })
    emit('scheduled', call)
  } catch (e) {
    localError.value = meetingErrorMessage(e, t)
  } finally {
    saving.value = false
  }
}

onMounted(async () => {
  try {
    const [list, { data: ice }] = await Promise.all([fetchInvitees(props.channel), api.get('/calls/ice')])
    maxParticipants.value = ice.max_participants || 4
    // 自分は必ず入るので、選ぶ一覧からは外す。
    invitees.value = list.filter((u) => u.id !== auth.user?.id)
    // 入れる人数に収まるなら、最初は全員に印を付けておく。
    form.value.user_ids = invitees.value.length <= maxOthers.value ? invitees.value.map((u) => u.id) : []
  } catch {
    // 呼べる人が取れなくても、宛先を付けずに予約すれば全員が呼ばれる。
  } finally {
    loaded.value = true
  }
})
</script>
