<template>
  <div class="max-w-3xl mx-auto px-4 py-8">
    <h1 class="text-2xl font-bold text-gray-800 mb-6">{{ t("invoice.newInvoice") }}</h1>
    <div class="bg-white rounded-xl shadow p-6">
      <form @submit.prevent="submit" class="space-y-4">
        <div class="grid grid-cols-2 gap-4">
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("invoice.issuedDate") }}</label>
            <input v-model="form.issued_at" type="date" required class="w-full border rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("invoice.dueDate") }}</label>
            <input v-model="form.due_at" type="date" required class="w-full border rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>
        <!-- 税は会社の州で決まる（サーバーが計算する）。ここでは何が付くかを見せるだけ。 -->
        <div class="rounded-lg bg-sand/60 px-4 py-3">
          <div class="text-sm font-medium text-gray-700">
            {{ tax ? t("invoice.taxFromCompany", { label: tax.label, rate: tax.rate, region: t("taxRegions." + tax.region) }) : t("common.loading") }}
          </div>
          <p class="text-xs text-gray-500 mt-0.5">{{ t("invoice.taxFromCompanyHint") }}</p>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("invoice.notes") }}</label>
          <textarea v-model="form.notes" rows="2" maxlength="5000" class="w-full border rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
        </div>

        <div>
          <div class="flex justify-between items-center mb-2">
            <h3 class="font-medium text-gray-700">{{ t("invoice.lineItems") }}</h3>
            <button type="button" @click="addItem" class="text-sm text-indigo-600 hover:underline">{{ t("invoice.addRow") }}</button>
          </div>
          <div class="space-y-2">
            <div v-for="(item, i) in form.items" :key="i" class="grid grid-cols-12 gap-2 items-center">
              <input v-model="item.description" :placeholder="t('invoice.description')" maxlength="500" class="col-span-5 border rounded-lg px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <input v-model.number="item.quantity" type="number" min="0" step="0.01" :placeholder="t('invoice.qty')" class="col-span-2 border rounded-lg px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <input v-model.number="item.unit_price" type="number" min="0" step="0.01" :placeholder="t('invoice.price')" class="col-span-2 border rounded-lg px-2 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <div class="col-span-2 text-sm text-right text-gray-600 tabular-nums">{{ money(lineCents(item)) }}</div>
              <button type="button" @click="removeItem(i)" class="col-span-1 text-red-400 hover:text-red-600 text-sm">x</button>
            </div>
          </div>
        </div>

        <!-- 前金・残金の分割（着手時に半額、完成時に残り半額） -->
        <div class="border border-mist rounded-lg px-4 py-3 space-y-2">
          <label class="flex items-center gap-2 text-sm text-gray-700">
            <input v-model="split" type="checkbox" class="accent-indigo-600" /> {{ t("invoice.split") }}
          </label>
          <p class="text-xs text-gray-400">{{ t("invoice.splitHint") }}</p>
          <div v-if="split">
            <label class="block text-sm font-medium text-gray-700 mb-1">{{ t("invoice.balanceDue") }}</label>
            <input v-model="balanceDueAt" type="date" required class="w-full border rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </div>
        </div>

        <div class="border-t pt-4 text-right space-y-1 tabular-nums">
          <div class="text-sm text-gray-600">{{ t("invoice.subtotal") }}: {{ money(subtotalCents) }}</div>
          <div class="text-sm text-gray-600">{{ tax ? t("invoice.taxNamed", { label: tax.label, rate: tax.rate }) : t("invoice.tax") }}: {{ money(taxCents) }}</div>
          <div class="font-bold text-lg">{{ t("invoice.total") }}: {{ money(subtotalCents + taxCents) }}</div>
          <p class="text-xs text-gray-400">{{ t("invoice.createHint") }}</p>
        </div>

        <p v-if="error" class="text-sm text-red-500 text-right">{{ error }}</p>
        <div class="flex gap-3 justify-end">
          <button type="button" @click="$router.back()" class="px-4 py-2 border rounded-lg">{{ t("common.cancel") }}</button>
          <button type="submit" :disabled="saving" class="px-4 py-2 bg-indigo-600 text-white rounded-lg hover:bg-indigo-700 disabled:opacity-50">{{ t("invoice.createInvoice") }}</button>
        </div>
      </form>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import api from "../api"
import { formatMoney } from "../services/money"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const id = route.params.id

const form = ref({
  issued_at: "",
  due_at: "",
  notes: "",
  items: [{ description: "", quantity: 1, unit_price: 0 }],
})

const split = ref(false)
const balanceDueAt = ref("")
const error = ref("")
const saving = ref(false)
// 案件の会社の GST/HST（{ region, label, rate }）。金額の見込みを出すためだけに使う。
const tax = ref(null)

/*
 * 金額はセント単位の整数で計算する（CAD。サーバーと同じ計算）。
 * 保存される金額はサーバーが明細と会社の州から計算し直すので、ここは見込みの表示だけ。
 */
const lineCents = (i) => Math.round((Number(i.quantity) || 0) * (Number(i.unit_price) || 0) * 100)
const subtotalCents = computed(() => form.value.items.reduce((s, i) => s + lineCents(i), 0))
const taxCents = computed(() => (tax.value ? Math.round(subtotalCents.value * tax.value.rate / 100) : 0))

function money(cents) {
  return formatMoney(cents / 100)
}

function addItem() { form.value.items.push({ description: "", quantity: 1, unit_price: 0 }) }
function removeItem(i) { form.value.items.splice(i, 1) }

onMounted(async () => {
  try {
    const res = await api.get(`/projects/${id}`)
    tax.value = (res.data?.data || res.data)?.company?.tax || null
  } catch {
    tax.value = null
  }
})

/*
 * API は日付・備考・明細（description / quantity / unit_price）だけを受け取る。
 * 分割するときは同じ明細を半額ずつにした2通を作る。セントの端数は前金側に寄せる。
 */
function invoicePayload(items, extra = {}) {
  const { issued_at, due_at, notes } = form.value
  return { issued_at, due_at, notes, ...extra, items }
}

function halve(items, suffix, roundUp) {
  return items.map((i) => {
    const cents = lineCents(i)
    const half = roundUp ? Math.ceil(cents / 2) : Math.floor(cents / 2)
    return { description: (i.description || "") + suffix, quantity: 1, unit_price: half / 100 }
  })
}

async function submit() {
  error.value = ""
  const items = form.value.items.filter((i) => i.description)
  if (items.length === 0) {
    error.value = t("invoice.needItems")
    return
  }
  saving.value = true
  try {
    if (split.value) {
      const notes = (n) => [t(n), form.value.notes].filter(Boolean).join("\n")
      await api.post(`/projects/${id}/invoices`, invoicePayload(halve(items, t("invoice.depositSuffix"), true), { notes: notes("invoice.depositNote") }))
      await api.post(`/projects/${id}/invoices`, invoicePayload(halve(items, t("invoice.balanceSuffix"), false), { notes: notes("invoice.balanceNote"), due_at: balanceDueAt.value }))
      router.push(`/projects/${id}?tab=Invoices`)
    } else {
      const res = await api.post(`/projects/${id}/invoices`, invoicePayload(items.map((i) => ({
        description: i.description,
        quantity: Number(i.quantity) || 0,
        unit_price: Number(i.unit_price) || 0,
      }))))
      // 作った下書きをそのまま開く（中身を確かめて「お客さまに送付する」を押せるように）。
      router.push(`/billing/invoices/${res.data?.data?.id}`)
    }
  } catch (e) {
    error.value = e.response?.data?.message || t("invoice.createFailed")
  } finally {
    saving.value = false
  }
}
</script>
