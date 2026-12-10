/**
 * 「料金」ページに並べるサービスと金額。
 *
 * 文言は i18n の辞書（`pricing.plans.*` / `pricing.addons.*`）から引き、ここには
 * 金額と構成だけを置く。日本語と英語で値段が食い違う事故を防ぐため、数値は
 * 言語ごとに複製しない。
 *
 * 契約データ（誰がどのプランか）はまだ持っていない。ここは「何にいくらかかるか」
 * を確認する場所で、実際に請求した金額は請求書の一覧が正になる。
 */

/**
 * 料金表の金額の通貨（すべて税別）。請求書・サブスクと同じ CAD。
 *
 * 金額は 2026-12-10 に決めたもの（Yoshi から「最適なものを決めて」と任された）。
 * 目安にしたトロントの相場: フリーランスの時給 $60〜120、保守プラン $75〜300+/月、
 * 小規模サイトの制作 $3,000〜10,000。デモのサブスク（Hosting & maintenance）も $149/月。
 */
export const PRICING_CURRENCY = 'CAD'

/** 月額のホスティング・保守プラン。`key` が辞書のキー。 */
export const HOSTING_PLANS = [
  { key: 'lite', monthly: 79, featured: false, features: ['hosting', 'ssl', 'backup', 'uptime'] },
  { key: 'standard', monthly: 149, featured: true, features: ['hosting', 'ssl', 'backup', 'uptime', 'updates', 'edits'] },
  { key: 'business', monthly: 349, featured: false, features: ['hosting', 'ssl', 'backup', 'uptime', 'updates', 'editsPlus', 'report', 'priority'] },
]

/** 制作の目安（初期費用）。 */
export const BUILD_PLANS = [
  { key: 'lp', from: 1800 },
  { key: 'corporate', from: 5500 },
  { key: 'ec', from: 9500 },
]

/** 単発・オプション。`unit` が辞書の単位キー。 */
export const ADDONS = [
  { key: 'page', price: 350, unit: 'perPage' },
  { key: 'content', price: 95, unit: 'perHour' },
  { key: 'seo', price: 750, unit: 'perOnce' },
  { key: 'photo', price: 850, unit: 'perDay' },
]

/** 請求のサイクルなど、金額以外の約束事。 */
export const TERMS = ['billingCycle', 'paymentMethod', 'invoiceTerms', 'taxNote', 'cancelNote']
