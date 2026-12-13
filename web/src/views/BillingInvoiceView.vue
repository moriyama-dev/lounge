<template>
  <!--
    請求書と領収書。
    同じ1件のデータを2つの体裁で出す（/billing/invoices/:id と .../receipt）。
    紙に出すことがあるので、印刷時は画面用の枠と操作を落として本文だけ残す。
    developer には、下書きの「お客さまに送付する」と、送付済みの「入金済みにする」を出す
    （中身を見てから押せるように、操作はこの画面にだけ置く）。
  -->
  <div class="max-w-3xl mx-auto px-4 py-8">
    <div v-if="loading" class="text-sm text-gray-400 py-16 text-center">{{ t('common.loading') }}</div>

    <div v-else-if="error" class="bg-white rounded-2xl shadow p-8 text-center">
      <p class="text-sm text-gray-600 mb-4">{{ error }}</p>
      <router-link to="/billing" class="inline-block px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm">
        {{ t('pricing.backToBilling') }}
      </router-link>
    </div>

    <template v-else>
      <div class="flex items-center justify-between gap-3 mb-4 no-print">
        <router-link to="/billing" class="text-sm text-indigo-600 hover:underline">← {{ t('pricing.backToBilling') }}</router-link>
        <div class="flex items-center gap-2">
          <router-link v-if="isReceipt" :to="`/billing/invoices/${invoice.id}`"
            class="text-sm px-3 py-1.5 rounded-lg border border-mist hover:bg-sand">{{ t('pricing.viewInvoice') }}</router-link>
          <router-link v-else-if="invoice.status === 'paid'" :to="`/billing/invoices/${invoice.id}/receipt`"
            class="text-sm px-3 py-1.5 rounded-lg border border-mist hover:bg-sand">{{ t('pricing.viewReceipt') }}</router-link>
          <button @click="printDoc"
            class="text-sm px-3 py-1.5 rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 cursor-pointer">{{ t('invoice.print') }}</button>
        </div>
      </div>

      <p v-if="notice" class="no-print mb-4 rounded-lg bg-emerald-50 text-emerald-800 text-sm px-4 py-2" role="status">{{ notice }}</p>

      <!-- developer の操作。印刷には出さない。 -->
      <section v-if="auth.isDeveloper && !isReceipt && invoice.status !== 'paid'"
        class="no-print mb-4 rounded-2xl border border-mist bg-white shadow-sm p-5">
        <template v-if="invoice.status === 'draft'">
          <h2 class="font-medium text-ink">{{ t('invoice.draftTitle') }}</h2>
          <p class="text-sm text-gray-500 mt-1">{{ t('invoice.sendHint') }}</p>
          <button @click="send" :disabled="busy"
            class="mt-3 px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">
            {{ t('invoice.send') }}
          </button>
        </template>
        <template v-else>
          <h2 class="font-medium text-ink">{{ t('invoice.awaitingPayment') }}</h2>
          <p class="text-sm text-gray-500 mt-1">{{ t('invoice.markPaidHint') }}</p>
          <form class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="markPaid">
            <label class="text-sm text-gray-700">
              <span class="block mb-1">{{ t('invoice.paidOn') }}</span>
              <input v-model="paidOn" type="date" :max="today" required
                class="border rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            </label>
            <button type="submit" :disabled="busy || !paidOn"
              class="px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm hover:bg-emerald-700 disabled:opacity-50 cursor-pointer">
              {{ t('invoice.markPaid') }}
            </button>
          </form>
        </template>
        <p v-if="actionError" class="text-sm text-red-500 mt-2" role="alert">{{ actionError }}</p>
      </section>

      <article class="bg-white rounded-2xl shadow p-8 print-flat">
        <header class="flex flex-wrap justify-between items-start gap-4 mb-8">
          <div>
            <h1 class="font-serif text-2xl font-semibold text-ink">
              {{ isReceipt ? t('pricing.receiptTitle') : t('pricing.invoiceTitle') }}
            </h1>
            <div class="text-sm text-gray-500 mt-1">
              {{ isReceipt ? t('pricing.receiptNumber', { number: invoice.receipt_number })
                           : t('invoice.number', { number: invoice.invoice_number }) }}
            </div>
            <div class="text-sm text-gray-500">
              <template v-if="isReceipt">{{ t('pricing.paidOn') }}: {{ formatDate(invoice.paid_at) }}</template>
              <template v-else>{{ t('invoice.issued') }}: {{ formatDay(invoice.issued_at) }}</template>
            </div>
            <div v-if="!isReceipt" class="text-sm text-gray-500">{{ t('common.due') }}: {{ formatDay(invoice.due_at) }}</div>
          </div>
          <div class="text-right">
            <div class="flex justify-end mb-2 no-print"><StatusBadge :status="invoice.status" /></div>
            <!-- 発行者欄。名前・連絡先・GST/HST の登録番号はサーバーの .env から（公開リポジトリに書かない）。 -->
            <div class="font-serif text-base font-semibold text-ink">{{ issuer.name || t('pricing.issuer') }}</div>
            <div v-if="issuerContact" class="text-xs text-gray-500">{{ issuerContact }}</div>
            <div v-if="issuer.email" class="text-xs text-gray-500">{{ issuer.email }}</div>
            <div v-if="issuer.tax_number" class="text-xs text-gray-500">{{ t('pricing.taxNumber', { number: issuer.tax_number }) }}</div>
          </div>
        </header>

        <div class="flex flex-wrap gap-x-10 gap-y-2 mb-6 text-sm">
          <div>
            <div class="text-xs text-gray-500">{{ t('pricing.billedTo') }}</div>
            <div class="text-ink font-medium">{{ invoice.project?.company?.name || '—' }}</div>
          </div>
          <div>
            <div class="text-xs text-gray-500">{{ t('pricing.colProject') }}</div>
            <div class="text-ink font-medium">{{ invoice.project?.title || '—' }}</div>
          </div>
        </div>

        <!-- 領収書は「何に対する支払いか」を1行で示す（但し書き）。 -->
        <p v-if="isReceipt" class="mb-6 text-sm text-gray-700 border-y border-mist py-3">
          {{ t('pricing.receiptFor', { project: invoice.project?.title || '—', number: invoice.invoice_number }) }}
        </p>

        <table class="w-full text-sm mb-6">
          <thead>
            <tr class="border-b border-mist text-gray-500 text-xs">
              <th class="text-left py-2">{{ t('invoice.description') }}</th>
              <th class="text-right py-2 w-16">{{ t('invoice.qty') }}</th>
              <th class="text-right py-2 w-28">{{ t('invoice.unitPrice') }}</th>
              <th class="text-right py-2 w-28">{{ t('invoice.amount') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in items" :key="item.id" class="border-b border-mist">
              <td class="py-2 text-gray-700">{{ item.description }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatQty(item.quantity) }}</td>
              <td class="py-2 text-right tabular-nums">{{ money(item.unit_price) }}</td>
              <td class="py-2 text-right tabular-nums">{{ money(item.amount ?? item.quantity * item.unit_price) }}</td>
            </tr>
            <tr v-if="items.length === 0">
              <td colspan="4" class="py-4 text-center text-gray-400 text-xs">{{ t('pricing.noItems') }}</td>
            </tr>
          </tbody>
        </table>

        <div class="flex justify-end">
          <dl class="w-full max-w-xs space-y-1 text-sm">
            <div class="flex justify-between"><dt class="text-gray-500">{{ t('invoice.subtotal') }}</dt><dd class="tabular-nums">{{ money(invoice.subtotal) }}</dd></div>
            <div class="flex justify-between"><dt class="text-gray-500">{{ taxLine }}</dt><dd class="tabular-nums">{{ money(invoice.tax_amount) }}</dd></div>
            <div class="flex justify-between border-t border-mist pt-2 mt-2">
              <dt class="font-serif font-semibold text-ink">{{ isReceipt ? t('pricing.amountReceived') : t('invoice.total') }}</dt>
              <dd class="font-serif text-xl font-semibold text-ink tabular-nums">{{ money(invoice.total) }}</dd>
            </div>
          </dl>
        </div>

        <!-- お支払い方法（2026-12-13）。未払いの請求書にだけ出す。宛先・口座は .env から（config/invoice.php の payment）。
             どちらも無ければ「ご案内します」と、メッセージへの入口を出す（顧客が行き止まりにならないように）。 -->
        <section v-if="!isReceipt && invoice.status !== 'paid'" class="mt-6 border border-mist rounded-xl p-4 text-sm text-gray-700">
          <h2 class="font-serif font-semibold text-ink mb-2">{{ t('pricing.payment.title') }}</h2>
          <dl v-if="payment.etransfer || payment.bank" class="space-y-2">
            <div v-if="payment.etransfer">
              <dt class="text-xs text-gray-500">{{ t('pricing.payment.etransfer') }}</dt>
              <dd class="text-ink break-all">{{ payment.etransfer }}</dd>
            </div>
            <div v-if="payment.bank">
              <dt class="text-xs text-gray-500">{{ t('pricing.payment.bank') }}</dt>
              <dd class="text-ink whitespace-pre-line">{{ payment.bank }}</dd>
            </div>
          </dl>
          <p v-else>{{ t('pricing.payment.notConfigured') }}</p>
          <p class="mt-3">{{ t('pricing.payment.reference', { number: invoice.invoice_number, due: formatDay(invoice.due_at) }) }}</p>
          <p class="mt-1 text-gray-500">{{ t('pricing.payment.after') }}</p>
          <router-link v-if="invoice.project?.id" :to="`/messages?project=${invoice.project.id}`"
            class="no-print inline-block mt-3 text-navy hover:text-gold underline underline-offset-4">
            {{ t('pricing.payment.ask') }}
          </router-link>
        </section>

        <p v-if="invoice.notes" class="mt-6 text-sm text-gray-500 border-t border-mist pt-4 whitespace-pre-line">{{ invoice.notes }}</p>
        <p v-if="isReceipt" class="mt-6 text-xs text-gray-400">{{ t('pricing.receiptFooter') }}</p>
      </article>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import api from '../api'
import { activeDateLocale } from '../i18n'
import { formatMoney } from '../services/money'
import { formatCalendarDate, todayInToronto } from '../services/dates'
import { useAuthStore } from '../stores/auth'
import StatusBadge from '../components/StatusBadge.vue'

const { t, locale } = useI18n()
const route = useRoute()
const auth = useAuthStore()

const invoice = ref(null)
const issuer = ref({})
const payment = ref({})
const loading = ref(true)
const error = ref('')

// developer の操作（送付・入金済み）
const busy = ref(false)
const actionError = ref('')
const notice = ref('')
const today = ref(todayInToronto())
const paidOn = ref(today.value)

const items = computed(() => invoice.value?.items || [])
// 領収書は支払い済みのものだけ。URL を書き換えても未払いなら請求書として出す。
const isReceipt = computed(() => route.path.endsWith('/receipt') && invoice.value?.status === 'paid')
const issuerContact = computed(() =>
  (locale.value === 'ja' && issuer.value.contact_ja) || issuer.value.contact || '')
// 税の行。2026-12-10 からは「HST（13%）」のように税の名前つき。それより前の請求書は名前が無い。
const taxLine = computed(() => {
  const rate = Number(invoice.value?.tax_rate || 0)
  return invoice.value?.tax_label
    ? t('invoice.taxNamed', { label: invoice.value.tax_label, rate })
    : t('invoice.taxWithRate', { rate })
})

function money(amount) {
  return formatMoney(amount, { currency: invoice.value?.currency })
}

// 入金日は時刻つき（トロントの正午で記録）なので手元の時刻で出す。
function formatDate(d) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString(activeDateLocale(), { year: 'numeric', month: 'long', day: 'numeric' })
}

// 発行日・支払期限は日付だけの値。手元の時刻に直すとトロントでは前の日に見える。
function formatDay(d) {
  return formatCalendarDate(d, { year: 'numeric', month: 'long', day: 'numeric' })
}

function formatQty(q) {
  return Number(q || 0).toLocaleString(activeDateLocale(), { maximumFractionDigits: 2 })
}

function printDoc() {
  window.print()
}

// quiet: 操作のあとの読み直し。画面を「読み込み中」に切り替えずに中身だけ差し替える。
async function load({ quiet = false } = {}) {
  if (!quiet) loading.value = true
  error.value = ''
  try {
    const res = await api.get(`/billing/invoices/${route.params.id}`)
    invoice.value = res.data?.data
    issuer.value = res.data?.meta?.issuer || {}
    payment.value = res.data?.meta?.payment || {}
  } catch (e) {
    error.value = e.response?.status === 403 || e.response?.status === 404
      ? t('pricing.invoiceNotFound')
      : t('pricing.loadFailed')
  } finally {
    loading.value = false
  }
}

/** 送付・入金済みの共通部分。成功したら読み直す（顧客の名前・発行者欄も含めて最新にする）。 */
async function act(path, body, doneMessage) {
  busy.value = true
  actionError.value = ''
  notice.value = ''
  try {
    await api.patch(`/projects/${invoice.value.project_id}/invoices/${invoice.value.id}/${path}`, body)
    await load({ quiet: true })
    notice.value = doneMessage
  } catch {
    actionError.value = t('invoice.actionFailed')
  } finally {
    busy.value = false
  }
}

function send() {
  if (!window.confirm(t('invoice.sendConfirm', { number: invoice.value.invoice_number }))) return
  act('send', {}, t('invoice.sent'))
}

function markPaid() {
  const date = formatCalendarDate(paidOn.value, { year: 'numeric', month: 'long', day: 'numeric' })
  if (!window.confirm(t('invoice.markPaidConfirm', { number: invoice.value.invoice_number, date }))) return
  act('paid', { paid_on: paidOn.value }, t('invoice.markedPaid'))
}

watch(() => route.params.id, () => {
  notice.value = ''
  actionError.value = ''
  load()
})
onMounted(load)
</script>

<style>
@media print {
  .no-print { display: none !important; }
  .print-flat { box-shadow: none !important; border: 0 !important; padding: 0 !important; }
}
</style>
