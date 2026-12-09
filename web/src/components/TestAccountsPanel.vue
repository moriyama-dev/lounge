<template>
  <!--
    確認用アカウントでログイン（developer だけ。App\Services\TestLogin）。
    押すと新しいタブが開き、そのタブだけ確認用アカウントとしてログインした状態になる。このタブの developer のログインはそのまま。
    対象はサーバーの .env（TEST_ACCOUNT_EMAILS）に書いたアカウントだけ。1 つも無ければ何も出さない。
  -->
  <section v-if="accounts.length" class="bg-white rounded-xl shadow px-6 py-5 space-y-4">
    <div>
      <h2 class="font-semibold text-gray-700">{{ t("testLogin.title") }}</h2>
      <p class="text-sm text-gray-500 mt-1">{{ t("testLogin.lead") }}</p>
    </div>
    <ul class="space-y-2">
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
    <p class="text-xs text-gray-500">{{ t("testLogin.note") }}</p>
    <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
  </section>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import api from "../api"

const { t } = useI18n()
const accounts = ref([])
const busy = ref(null)
const error = ref("")

onMounted(async () => {
  try {
    const { data } = await api.get("/test-accounts")
    accounts.value = data.data || []
  } catch {
    accounts.value = []
  }
})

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
