<template>
  <div class="min-h-screen takumi-gradient" :class="{ 'pb-20': auth.viewingAs }">
    <DemoBanner />
    <!-- 「この顧客として見る」の開始・終了で利用者が替わるので、お知らせなどを持つ部品は作り直す -->
    <AppNav v-if="auth.isAuthenticated && !route.meta.fullscreen" :key="'nav-' + auth.user?.id" />
    <router-view />
    <IncomingCallToast v-if="auth.isAuthenticated" :key="'call-' + auth.user?.id" />
    <ViewAsBar />
    <ViewAsReadOnlyToast />
  </div>
</template>

<script setup>
import { onMounted, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import AppNav from "./components/AppNav.vue"
import DemoBanner from "./components/DemoBanner.vue"
import IncomingCallToast from "./components/IncomingCallToast.vue"
import ViewAsBar from "./components/ViewAsBar.vue"
import ViewAsReadOnlyToast from "./components/ViewAsReadOnlyToast.vue"
import { useAuthStore } from "./stores/auth"
import { sync as syncPush } from "./services/push"

const auth = useAuthStore()
const route = useRoute()
const { locale } = useI18n()

// 通知を許可済みの端末は、ログインのたび・言語を切り替えるたびに持ち主と言語を伝え直す。
// 「この顧客として見る」の最中は送らない（閲覧専用なので断られ、顧客の端末として登録もしない）。
watch(() => [auth.user?.id, locale.value, auth.viewingAs], ([id]) => { if (id && !auth.viewingAs) syncPush() }, { immediate: true })
onMounted(async () => {
  if (auth.token && !auth.user) {
    try { await auth.fetchUser() } catch {}
  }
})
</script>
