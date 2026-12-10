/**
 * 日付だけの値（請求書の発行日・支払期限など）の扱い。
 */
import { activeDateLocale } from '../i18n'

/**
 * 日付だけの値を出す。
 * API は日付だけの値も "2026-12-24T00:00:00Z"（UTC の 0 時）で返すので、手元の時刻に直すと
 * トロントでは前の日（12/23）に見えていた。日付だけの値は UTC のまま読む。
 * 入金日（paid_at）のような時刻つきの値には使わない（そちらは手元の時刻で出す）。
 */
export function formatCalendarDate(d, options = { year: 'numeric', month: 'short', day: 'numeric' }) {
  if (!d) return '—'
  const date = new Date(d)
  if (Number.isNaN(date.getTime())) return '—'
  return date.toLocaleDateString(activeDateLocale(), { ...options, timeZone: 'UTC' })
}

/**
 * トロントの今日（YYYY-MM-DD。<input type="date"> の値・上限に使う）。
 * サーバーは「トロントの今日まで」を受け付けるので、旅行先の日付で先の日を選ばないように合わせる。
 * 表示用ではなく機械向けの形なので、ロケールは数字の並びが決まっている en-US で部品だけ取り出す。
 */
export function todayInToronto() {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('en-US', { timeZone: 'America/Toronto', year: 'numeric', month: '2-digit', day: '2-digit' })
      .formatToParts(new Date())
      .map((p) => [p.type, p.value]),
  )
  return `${parts.year}-${parts.month}-${parts.day}`
}
