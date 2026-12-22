/**
 * ミーティング（§32）の共通の処理。部屋の外（メッセージの画面・プロジェクトの「通話」タブ・着信）が使う。
 * 置き場所（channel）は、メッセージと同じ { kind: 'project' | 'dm', id }。
 */
import api from '../api'
import { channelBase } from './messages'
import { activeDateLocale } from '../i18n'

export function meetingPath(callId, { go = false } = {}) {
  return go ? `/meetings/${callId}?go=1` : `/meetings/${callId}`
}

/** ミーティングが置かれているやり取り（メッセージの画面）への道。 */
export function channelPath(channel) {
  if (!channel?.id) return '/messages'
  return channel.kind === 'dm' ? `/messages?dm=${channel.id}` : `/messages?project=${channel.id}`
}

/**
 * 今すぐ始める。同じ置き場所で進行中のミーティングに自分が呼ばれていれば、サーバーはそれを返す
 * （部屋が 2 つできない）。userIds を省くと、その置き場所の全員を呼ぶ。
 */
export async function startMeeting(channel, { userIds = null, title = null } = {}) {
  const body = {}
  if (userIds?.length) body.user_ids = userIds
  if (title) body.title = title
  const { data } = await api.post(`${channelBase(channel)}/calls`, body)
  return data.data
}

export async function scheduleMeeting(channel, { title = null, scheduledAt, userIds = null }) {
  const { data } = await api.post(`${channelBase(channel)}/calls`, {
    title: title || null,
    // datetime-local はその端末の時刻の文字列なので、ISO（UTC）に直してから送る。
    scheduled_at: new Date(scheduledAt).toISOString(),
    user_ids: userIds?.length ? userIds : undefined,
  })
  return data.data
}

export async function fetchInvitees(channel) {
  const { data } = await api.get(`${channelBase(channel)}/calls/invitees`)
  return data.data || data
}

/** 自分が呼ばれているミーティング（進行中・予定・直近 2 週間に終わったもの）。 */
export async function fetchMyMeetings() {
  const { data } = await api.get('/meetings')
  return data.data || []
}

/** 予定を取り消す・進行中を全員に対して終える（どちらもホストだけ。サーバーが確かめる）。 */
export function endMeeting(callId) {
  return api.post(`/calls/${callId}/end`)
}

/** サーバーが「人数が多すぎる」と断ったか（呼ぶ人を選んでもらう合図）。 */
export function tooManyInvitees(error) {
  return error?.response?.status === 422 && !!error.response.data?.errors?.user_ids
}

export function meetingErrorMessage(error, t) {
  const data = error?.response?.data
  if (data?.view_as) return ''
  if (error?.response?.status === 429) return t('meeting.tooFast')
  return data?.errors ? Object.values(data.errors)[0]?.[0] : (data?.message || t('meeting.startFailed'))
}

// ---- 表示 ----

export function formatMeetingTime(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString(activeDateLocale(), {
    month: 'short', day: 'numeric', weekday: 'short', hour: '2-digit', minute: '2-digit',
  })
}

/** 何分かかったか（始まりと終わりの両方があるときだけ）。1 分に満たなければ 1。 */
export function meetingMinutes(call) {
  if (!call?.started_at || !call?.ended_at) return null
  const ms = new Date(call.ended_at) - new Date(call.started_at)
  return ms > 0 ? Math.max(1, Math.round(ms / 60000)) : null
}

export function formatElapsed(ms) {
  const secs = Math.max(0, Math.floor(ms / 1000))
  const h = Math.floor(secs / 3600)
  const m = String(Math.floor((secs % 3600) / 60)).padStart(2, '0')
  const s = String(secs % 60).padStart(2, '0')
  return h ? `${h}:${m}:${s}` : `${m}:${s}`
}

/** datetime-local の初期値。今から 1 時間後の、きりのよい時刻（その端末の時刻）。 */
export function defaultScheduleValue() {
  const d = new Date(Date.now() + 60 * 60 * 1000)
  d.setMinutes(d.getMinutes() < 30 ? 30 : 60, 0, 0)
  const pad = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

// ---- この端末の設定（マイク・カメラ・表示の好み） ----
// 入っているのは機器の番号と入切だけ。名前や会話の中身は入れない。

const PREFS_KEY = 'lounge_meeting_prefs'

const DEFAULT_PREFS = {
  micId: null,
  camId: null,
  speakerId: null,
  // 入るときに、マイクを入れておくか・カメラを入れておくか。
  startMic: true,
  startCam: true,
  view: 'speaker',
  hideSelf: false,
  mirror: true,
  effect: 'none',
  blurPx: 12,
}

export function loadMeetingPrefs() {
  try {
    const saved = JSON.parse(localStorage.getItem(PREFS_KEY) || '{}')
    return { ...DEFAULT_PREFS, ...(saved && typeof saved === 'object' ? saved : {}) }
  } catch {
    return { ...DEFAULT_PREFS }
  }
}

export function saveMeetingPrefs(patch) {
  try {
    const next = { ...loadMeetingPrefs(), ...patch }
    // 画像の背景は端末のファイルなので覚えない。次に入るときは「なし」か「ぼかし」に戻す。
    if (next.effect === 'image') next.effect = 'none'
    localStorage.setItem(PREFS_KEY, JSON.stringify(next))
  } catch {}
}
