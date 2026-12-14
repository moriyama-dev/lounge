<template>
  <!-- SNS Service（別のアプリ）の入口。https://sns-service… の「Lounge でログイン」から来る。
       ログイン済みならすぐ入場券を作って移動し、まだならログイン画面を経てここに戻る（router/index.js）。 -->
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4">
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-7">
        <img src="/logo.png" alt="Takumi" class="h-16 w-16 object-contain mb-4" />
        <h1 class="font-serif text-3xl font-semibold text-ink text-center leading-tight">{{ t("nav.snsService") }}</h1>
        <div class="takumi-gold-rule mt-3"></div>
      </div>
      <div class="takumi-card p-8 space-y-4 text-center">
        <p v-if="state === 'opening'" class="text-sm text-gray-600" role="status">{{ t("snsLaunch.opening") }}</p>
        <template v-else>
          <p class="text-sm text-gray-700 leading-relaxed" role="alert">{{ t("snsLaunch." + state) }}</p>
          <button v-if="state === 'failed'" type="button" @click="open"
            class="btn-takumi w-full py-3 font-medium cursor-pointer">{{ t("snsLaunch.retry") }}</button>
          <router-link :to="home"
            class="block text-sm text-navy hover:text-gold underline underline-offset-4">{{ t("snsLaunch.back") }}</router-link>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import { useAuthStore } from "../stores/auth"
import api from "../api"

const { t, locale } = useI18n()
const auth = useAuthStore()

// opening（移動中）/ failed（作れなかった）/ unavailable（この環境では使えない）/ viewOnly（「この顧客として見る」の間）
const state = ref("opening")
const home = computed(() => (auth.isDeveloper ? "/dashboard" : "/client/dashboard"))

async function open() {
  state.value = "opening"
  // ログインの応答には「本人にだけ返す項目」（sns_service）が入らないことがあるので、無ければ取り直す。
  if (auth.user?.sns_service === undefined) await auth.fetchUser()
  if (!auth.user?.sns_service) {
    state.value = "unavailable"
    return
  }
  // 閲覧専用の間は入場券を作れない（API が 403 で断る）。押す前に知らせる。
  if (auth.viewingAs) {
    state.value = "viewOnly"
    return
  }
  try {
    const { data } = await api.post("/sns-service/launch", { locale: locale.value })
    // 入場券は一度きりなので、戻るボタンでこの画面に戻って作り直さないよう、履歴を置き換える。
    window.location.replace(data.url)
  } catch (e) {
    state.value = e.response?.data?.view_as ? "viewOnly" : "failed"
  }
}

onMounted(open)
</script>
