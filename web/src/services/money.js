/**
 * 金額の表示。
 *
 * 通貨は金額といっしょに持つ（請求書・サブスクとも `currency`）。渡されなければ CAD。
 * 一括の請求書は 2026-12-10 から CAD（顧客はカナダの会社だけ）。それより前に円で作った
 * 請求書は `jpy` のまま残っていて、そのまま円で出す。
 */
import { activeDateLocale } from '../i18n'

export const CURRENCY = 'CAD'

// 円は端数なし、ドル（CAD）はセントまで出す。
const FRACTION_DIGITS = { JPY: 0 }

// digits: 小数の桁を指定するとき（料金表は "$149" のように整数で出す）。
export function formatMoney(amount, { currency = CURRENCY, digits: fixedDigits } = {}) {
  const n = Number(amount || 0)
  const code = String(currency || CURRENCY).toUpperCase()
  const digits = fixedDigits ?? FRACTION_DIGITS[code] ?? 2
  try {
    return new Intl.NumberFormat(activeDateLocale(), {
      style: 'currency',
      currency: code,
      // en-CA だと既定で "JP¥" になる。円は "¥" で出す。
      // CAD は symbol 表示: 日本語では "CA$"（USD と区別できる）、en-CA では地元表記の "$"。
      currencyDisplay: code === 'JPY' ? 'narrowSymbol' : 'symbol',
      minimumFractionDigits: digits,
      maximumFractionDigits: digits,
    }).format(n)
  } catch {
    return (code === 'JPY' ? '¥' : code + ' ') + n.toLocaleString()
  }
}

/**
 * 請求書などの合計を、通貨ごとに足して出す（通貨の違う金額は足さない）。
 * 例: "CA$1,234.00"、円の古い請求書が混ざっていれば "CA$1,234.00 + ¥528,000"。空なら 0。
 */
export function formatTotals(list, amountOf = (x) => x.total) {
  const totals = new Map()
  for (const item of list) {
    const code = String(item.currency || CURRENCY).toUpperCase()
    totals.set(code, (totals.get(code) || 0) + Number(amountOf(item) || 0))
  }
  if (totals.size === 0) return formatMoney(0)
  return [...totals].map(([currency, n]) => formatMoney(n, { currency })).join(' + ')
}
