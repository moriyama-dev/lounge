<template>
  <div class="max-w-4xl mx-auto px-4 py-8">
    <h1 class="text-2xl font-bold text-gray-800 mb-6">{{ t("clientDashboard.title") }}</h1>

    <!-- あなたの確認待ち：依頼の納品・タスク・お支払いの手続きを 1 か所にまとめる（顧客が「どこで何をするか」を迷わない・忘れないように） -->
    <div class="rounded-xl p-6 mb-6 border"
      :class="reviewItems.length ? 'bg-yellow-50 border-yellow-200' : 'bg-white border-transparent shadow'">
      <h2 class="text-lg font-semibold" :class="reviewItems.length ? 'text-yellow-800' : 'text-gray-700'">
        {{ t("clientDashboard.pendingYourReview") }}<span v-if="reviewItems.length" class="ml-2 text-sm font-medium">{{ t("clientDashboard.reviewCount", { n: reviewItems.length }) }}</span>
      </h2>
      <p class="text-xs mt-1 mb-3" :class="reviewItems.length ? 'text-yellow-700' : 'text-gray-400'">
        {{ reviewItems.length ? t("clientDashboard.reviewLead") : t("clientDashboard.noPendingReview") }}
      </p>
      <router-link v-for="item in reviewItems" :key="item.key" :to="item.to"
        class="flex justify-between items-center gap-3 bg-white rounded-lg shadow px-4 py-3 mb-2 last:mb-0 hover:shadow-md">
        <div class="min-w-0">
          <span class="inline-block text-xs px-2 py-0.5 rounded-full font-medium mb-1" :class="KIND[item.kind].chip">
            {{ t(KIND[item.kind].label) }}
          </span>
          <div class="font-medium text-gray-800 truncate">{{ item.title }}</div>
          <div v-if="item.sub" class="text-sm text-gray-500" :class="item.wrap ? '' : 'truncate'">{{ item.sub }}</div>
        </div>
        <span class="shrink-0 bg-yellow-500 text-white px-3 py-1.5 rounded-lg text-sm">{{ t(KIND[item.kind].action) }}</span>
      </router-link>
    </div>

    <!-- ご依頼（あなたから頼むこと） -->
    <div class="bg-white rounded-xl shadow p-6 mb-6">
      <div class="flex flex-wrap justify-between items-start gap-3">
        <div>
          <h2 class="text-lg font-semibold text-gray-700">{{ t("clientDashboard.requestsTitle") }}</h2>
          <p class="text-xs text-gray-400 mt-1">{{ t("clientDashboard.requestsLead") }}</p>
        </div>
        <div class="flex gap-2">
          <router-link to="/requests" class="border border-indigo-600 text-indigo-600 px-3 py-1.5 rounded-lg text-sm hover:bg-indigo-50">{{ t("clientDashboard.viewRequests") }}</router-link>
          <router-link to="/requests?new=1" class="bg-indigo-600 text-white px-3 py-1.5 rounded-lg text-sm hover:bg-indigo-700">+ {{ t("clientDashboard.newRequest") }}</router-link>
        </div>
      </div>
      <div v-for="q in queues" :key="q.company_id" class="mt-3 text-sm text-gray-600">
        <span v-if="queues.length > 1" class="font-medium text-gray-700 mr-2">{{ q.company_name }}</span>
        {{ t("clientDashboard.inQueue", { active: q.active, queued: q.counts.queued }) }}
        <span v-if="q.paused_at" class="ml-2 text-xs px-2 py-0.5 rounded-full bg-purple-100 text-purple-800">{{ t("requests.paused") }}</span>
      </div>
    </div>

    <!-- My Projects -->
    <div class="bg-white rounded-xl shadow p-6 mb-6">
      <h2 class="text-lg font-semibold text-gray-700 mb-4">{{ t("clientDashboard.myProjects") }}</h2>
      <div v-if="projects.length === 0" class="text-gray-400 text-sm">{{ t("clientDashboard.noProjects") }}</div>
      <router-link v-for="p in projects" :key="p.id" :to="`/projects/${p.id}`"
        class="flex justify-between items-center py-3 border-b last:border-0 hover:bg-gray-50">
        <div>
          <div class="font-medium text-gray-800">{{ p.title }}</div>
          <div class="text-sm text-gray-500">{{ p.company?.name }}</div>
        </div>
        <span class="text-xs px-2 py-1 rounded-full font-medium shrink-0 whitespace-nowrap ml-2"
          :class="statusClass(p.status)">{{ badgeLabel(p.status) }}</span>
      </router-link>
    </div>

    <!-- タスク（こちらから確認をお願いするもの）の一覧 -->
    <div class="bg-white rounded-xl shadow p-6 mb-6">
      <h2 class="text-lg font-semibold text-gray-700">{{ t("clientDashboard.allTasks") }}</h2>
      <p class="text-xs text-gray-400 mt-1 mb-3">{{ t("clientDashboard.tasksLead") }}</p>
      <div v-if="allTasks.length === 0" class="text-gray-400 text-sm">{{ t("clientDashboard.noTasks") }}</div>
      <router-link v-for="task in allTasks" :key="task.id" :to="`/client/tasks/${task.id}`"
        class="flex justify-between items-center py-3 border-b last:border-0 hover:bg-gray-50">
        <div>
          <div class="font-medium text-gray-800">{{ task.title }}</div>
          <div class="text-sm text-gray-500">{{ task.projectName }}</div>
        </div>
        <span class="text-xs px-2 py-1 rounded-full font-medium shrink-0 whitespace-nowrap ml-2"
          :class="taskStatusClass(task.status)">{{ badgeLabel(task.status) }}</span>
      </router-link>
    </div>

    <!-- Recent Messages -->
    <div class="bg-white rounded-xl shadow p-6">
      <div class="flex items-center justify-between gap-3 mb-4">
        <h2 class="text-lg font-semibold text-gray-700">{{ t("clientDashboard.recentMessages") }}</h2>
        <!-- 気軽に相談できる入口（§31）。メッセージの画面は「なんでも相談」が開いた状態で始まる。 -->
        <router-link to="/messages" class="shrink-0 text-sm bg-indigo-600 text-white rounded-lg px-3 py-1.5 hover:bg-indigo-700">💬 {{ t("clientDashboard.askAnything") }}</router-link>
      </div>
      <div v-if="recentMessages.length === 0" class="text-gray-400 text-sm">{{ t("clientDashboard.noMessages") }}</div>
      <router-link v-for="c in recentMessages" :key="c.key" :to="c.kind === 'dm' ? `/messages?dm=${c.id}` : `/messages?project=${c.id}`"
        class="block py-3 border-b last:border-0 hover:bg-gray-50">
        <div class="flex justify-between gap-3 text-sm">
          <div class="min-w-0 truncate">
            <span :class="c.unread ? 'font-bold' : 'font-medium'">{{ c.kind === 'dm' ? '💬 ' + t("messages.dmTitle") : '# ' + c.title }}</span>
            <span v-if="c.unread" class="ml-2 text-[11px] font-bold text-white bg-red-600 rounded-full px-1.5">{{ c.unread }}</span>
          </div>
          <span class="text-gray-400 shrink-0">{{ formatDate(c.last.created_at) }}</span>
        </div>
        <div class="text-gray-700 text-sm mt-1 truncate">
          {{ c.last.kind === 'moved' ? t("messages.movedShort") : (c.last.mine ? t("messages.you") : c.last.user_name) + ': ' + c.last.excerpt }}
        </div>
      </router-link>
    </div>

    <!-- スマホにアプリとして追加 -->
    <InstallAppCard />
  </div>
</template>

<script setup>
import InstallAppCard from "../components/InstallAppCard.vue"
import { ref, computed, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import api from "../api"
import { activeDateLocale } from "../i18n"

const { t, te } = useI18n()
const projects = ref([])
const pendingTasks = ref([])
const allTasks = ref([])
const recentMessages = ref([])
const queues = ref([])
const toReview = ref([])
const payments = ref([]) // お支払いの手続き待ちのサブスク（口座の確認・支払い方法の登録）

// 確認待ちの種類ごとの見た目と言葉。
const KIND = {
  request: { label: "clientDashboard.kindRequest", chip: "bg-indigo-100 text-indigo-700", action: "clientDashboard.reviewNow" },
  task: { label: "clientDashboard.kindTask", chip: "bg-teal-100 text-teal-700", action: "clientDashboard.reviewNow" },
  bank: { label: "clientDashboard.kindBank", chip: "bg-blue-100 text-blue-800", action: "clientDashboard.openNow" },
  payment: { label: "clientDashboard.kindPayment", chip: "bg-blue-100 text-blue-800", action: "clientDashboard.openNow" },
}

// 確認待ちを 1 つの並びに：依頼の納品（/requests/:id）とタスク（/client/tasks/:id）。新しい順。
// お支払いの手続き（口座の少額入金の確認は忘れやすく、期限もある）は、いつも一番上に置く。
const reviewItems = computed(() => {
  const pay = payments.value.map((s) => ({
    key: `s${s.id}`, kind: s.awaits_bank_verification ? "bank" : "payment", to: "/billing?tab=Subscriptions", title: s.name,
    sub: t(s.awaits_bank_verification ? "clientDashboard.bankSub" : "clientDashboard.paymentSub"), wrap: true,
  }))
  const items = [
    ...toReview.value.map((r) => ({
      key: `r${r.id}`, kind: "request", to: `/requests/${r.id}`, title: r.title,
      sub: r.project?.title || r.company?.name || "", at: r.delivered_at || r.updated_at,
    })),
    ...pendingTasks.value.map((task) => ({
      key: `t${task.id}`, kind: "task", to: `/client/tasks/${task.id}`, title: task.title,
      sub: task.projectName, at: task.updated_at,
    })),
  ]
  return [...pay, ...items.sort((a, b) => new Date(b.at || 0) - new Date(a.at || 0))]
})

// 生ステータス（active / pending_review 等）を badge 辞書で両言語化。未定義は生値。
function badgeLabel(status) {
  const key = `badge.${status}`
  return te(key) ? t(key) : status
}

function statusClass(status) {
  const map = {
    active: 'bg-green-100 text-green-700',
    completed: 'bg-gray-100 text-gray-600',
    paused: 'bg-yellow-100 text-yellow-700',
  }
  return map[status] || 'bg-indigo-100 text-indigo-700'
}

function taskStatusClass(status) {
  const map = {
    pending_review: 'bg-yellow-100 text-yellow-700',
    approved: 'bg-green-100 text-green-700',
    rejected: 'bg-red-100 text-red-700',
    in_progress: 'bg-blue-100 text-blue-700',
    deployed: 'bg-purple-100 text-purple-700',
  }
  return map[status] || 'bg-gray-100 text-gray-600'
}

function formatDate(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString(activeDateLocale())
}

onMounted(async () => {
  api.get("/request-queues/mine").then((res) => { queues.value = res.data?.data || [] }).catch(() => {})
  api.get("/requests", { params: { status: "client_review" } })
    .then((res) => { toReview.value = res.data?.data || [] }).catch(() => {})
  // オンラインの支払いが使えない環境（デモなど）では、進める先が無いので出さない。
  api.get("/billing/subscriptions").then((res) => {
    payments.value = res.data?.meta?.stripe_enabled ? (res.data?.data || []).filter((s) => s.awaits_checkout) : []
  }).catch(() => {})
  try {
    const projRes = await api.get("/projects")
    const projs = projRes.data?.data || projRes.data || []
    projects.value = projs

    for (const p of projs) {
      try {
        const tRes = await api.get(`/projects/${p.id}/tasks`)
        const tasks = tRes.data?.data || tRes.data || []
        tasks.forEach(t => {
          const item = { ...t, projectName: p.title }
          allTasks.value.push(item)
          if (t.status === "pending_review") pendingTasks.value.push(item)
        })
      } catch {}
    }

    // 最近のメッセージ：「なんでも相談」とプロジェクトの、最後のやり取り（読んだことにはしない）。
    const convRes = await api.get("/conversations").catch(() => ({ data: { data: [] } }))
    recentMessages.value = (convRes.data?.data || [])
      .filter(c => c.last)
      .sort((a, b) => new Date(b.last.created_at) - new Date(a.last.created_at))
      .slice(0, 5)
  } catch {}
})
</script>
