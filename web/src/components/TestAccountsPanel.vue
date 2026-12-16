<template>
  <!--
    確認用アカウントでログイン（developer だけ。App\Services\TestLogin）。
    押すと新しいタブが開き、そのタブだけ確認用アカウントとしてログインした状態になる。このタブの developer のログインはそのまま。
    対象はサーバーの .env（TEST_ACCOUNT_EMAILS）に書いたアカウントだけ。

    その下に、本物の顧客を並べる。こちらは「この顧客として見る」（閲覧専用。App\Services\ViewAs）で、
    このタブがその顧客の画面になる。本物の顧客として操作できるログインは作らない
    （記録に「誰がやったか」が残らなくなり、通知や支払いが本人に飛ぶため）。
    どちらも 1 つも無ければ何も出さない。
  -->
  <section v-if="accounts.length || customers.length" class="bg-white rounded-xl shadow px-6 py-5 space-y-4">
    <div>
      <h2 class="font-semibold text-gray-700">{{ t("testLogin.title") }}</h2>
      <p v-if="accounts.length" class="text-sm text-gray-500 mt-1">{{ t("testLogin.lead") }}</p>
    </div>
    <ul v-if="accounts.length" class="space-y-2">
      <li v-for="a in accounts" :key="a.id" class="flex flex-wrap items-center justify-between gap-3 border border-mist rounded-lg px-4 py-3">
        <div class="min-w-0">
          <div class="text-sm font-medium text-gray-800">{{ a.name }}</div>
          <div class="text-xs text-gray-500 truncate">{{ a.email }}</div>
        </div>
        <button type="button" @click="open(a)" :disabled="busy === a.id"
          class="shrink-0 bg-indigo-600 text-white text-sm px-4 py-2 rounded-lg hover:bg-indigo-700 disabled:opacity-50 cursor-pointer">
          🧪 {{ busy === a.id ? t("testLogin.opening") : t("testLogin.open") }}
        </button>
      </li>
    </ul>
    <p v-if="accounts.length" class="text-xs text-gray-500">{{ t("testLogin.note") }}</p>
    <p v-if="error" class="text-sm text-red-600">{{ error }}</p>

    <div v-if="customers.length" class="space-y-3" :class="accounts.length ? 'border-t border-mist pt-4' : ''">
      <div>
        <h3 class="text-sm font-semibold text-gray-700">{{ t("testLogin.customersTitle") }}</h3>
        <p class="text-sm text-gray-500 mt-1">{{ t("testLogin.customersLead") }}</p>
      </div>
      <ul class="space-y-2">
        <li v-for="c in customers" :key="c.id" class="flex flex-wrap items-center justify-between gap-3 border border-mist rounded-lg px-4 py-3">
          <div class="min-w-0">
            <div class="text-sm font-medium text-gray-800">{{ c.name }}</div>
            <div class="text-xs text-gray-500 truncate">{{ c.email }}</div>
          </div>
          <button type="button" @click="view(c)" :disabled="viewing === c.id"
            class="shrink-0 border border-indigo-600 text-indigo-700 text-sm px-4 py-2 rounded-lg hover:bg-indigo-50 disabled:opacity-50 cursor-pointer">
            {{ t("viewAs.button") }}
          </button>
        </li>
      </ul>
      <p v-if="viewError" class="text-sm text-red-600">{{ viewError }}</p>
    </div>
  </section>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import api from "../api"
import { useAuthStore } from "../stores/auth"

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const accounts = ref([])
const customers = ref([])
const viewing = ref(null)
const viewError = ref("")
const busy = ref(null)
const error = ref("")

onMounted(async () => {
  try {
    const { data } = await api.get("/test-accounts")
    accounts.value = data.data || []
    customers.value = data.customers || []
  } catch {
    accounts.value = []
    customers.value = []
  }
})

// 本物の顧客は閲覧専用で見る（/clients の「この顧客として見る」と同じ）。このタブが顧客の画面になる。
async function view(customer) {
  viewError.value = ""
  viewing.value = customer.id
  try {
    await auth.startViewAs(customer)
    router.push("/client/dashboard")
  } catch {
    viewError.value = t("viewAs.failed")
  } finally {
    viewing.value = null
  }
}

async function open(account) {
  error.value = ""
  // ポップアップのブロックを避けるため、タブはクリックの中ですぐ開き、券が届いてから行き先を入れる。
  // 名前を付けて開くので、同じアカウントのボタンをもう一度押すと同じタブを使い直す。
  const tab = window.open("", `lounge-test-${account.id}`)
  if (!tab) {
    error.value = t("testLogin.blocked")
    return
  }
  busy.value = account.id
  try {
    const { data } = await api.post(`/test-accounts/${account.id}/ticket`)
    tab.opener = null
    tab.location.href = `/test-login#${data.ticket}`
  } catch {
    tab.close()
    error.value = t("testLogin.failed")
  } finally {
    busy.value = null
  }
}
</script>
