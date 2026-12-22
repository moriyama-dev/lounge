/*
 * 「ミーティングを始める・予約する」の共通の動き（§32）。
 * メッセージの画面のやり取りの見出しのボタンと、右上の「ミーティング」の一覧の両方が使う。
 *
 *   startNow(channel)     … 今すぐ始めて、部屋へ移る。呼ぶ人が多すぎるときは、選ぶ窓を出す。
 *   openSchedule(channel) … 予約の窓を出す。
 *   modal                 … 出している窓（{ channel, mode: 'schedule' | 'pick' }）。MeetingScheduleModal に渡す。
 */
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { startMeeting, meetingPath, tooManyInvitees, meetingErrorMessage } from '../../services/meetings'

export function useMeetingLauncher() {
  const router = useRouter()
  const { t } = useI18n()

  const busy = ref(false)
  const error = ref('')
  const modal = ref(null)

  async function startNow(channel, userIds = null) {
    if (busy.value || !channel) return
    busy.value = true
    error.value = ''
    try {
      const call = await startMeeting(channel, { userIds })
      modal.value = null
      // 自分が始めた人は、待合を通らずに部屋へ（相手を鳴らしている間、待たせない）。
      router.push(meetingPath(call.id, { go: true }))
    } catch (e) {
      if (tooManyInvitees(e) && !userIds) {
        // この置き場所の人数が、1 つのミーティングに入れる人数より多い。誰を呼ぶかを選んでもらう。
        modal.value = { channel, mode: 'pick' }
      } else {
        error.value = meetingErrorMessage(e, t)
      }
    } finally {
      busy.value = false
    }
  }

  function openSchedule(channel) {
    error.value = ''
    modal.value = { channel, mode: 'schedule' }
  }

  function join(call) {
    router.push(meetingPath(call.id))
  }

  return { busy, error, modal, startNow, openSchedule, join }
}
