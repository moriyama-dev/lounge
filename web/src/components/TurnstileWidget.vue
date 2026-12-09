<template>
  <!-- Cloudflare Turnstile（bot 避け）。ふつうは何も表示せずに裏で確認し、
       怪しいときだけチェックボックスの枠が出る（appearance: interaction-only）。 -->
  <div ref="el"></div>
</template>

<script setup>
// 使い方: <TurnstileWidget :site-key="key" @token="t => token = t" ref="ts" />。送信後は ts.reset()。
// 鍵はサーバーの GET /auth/methods の turnstile_site_key（環境ごとに .env で決まる）。
// CSP: script-src と frame-src に https://challenges.cloudflare.com が要る（output/public_htaccess）。
import { ref, onMounted, onBeforeUnmount } from "vue"
import { useI18n } from "vue-i18n"

const props = defineProps({ siteKey: { type: String, required: true } })
const emit = defineEmits(["token"])
const { locale } = useI18n()
const el = ref(null)
let widgetId = null

let loading = null
function loadScript() {
  if (window.turnstile) return Promise.resolve()
  if (loading) return loading
  loading = new Promise((resolve, reject) => {
    const s = document.createElement("script")
    s.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit"
    s.async = true
    s.onload = () => resolve()
    s.onerror = () => { loading = null; reject(new Error("turnstile")) }
    document.head.appendChild(s)
  })
  return loading
}

onMounted(async () => {
  try {
    await loadScript()
  } catch {
    return
  }
  if (!el.value) return
  widgetId = window.turnstile.render(el.value, {
    sitekey: props.siteKey,
    language: locale.value === "ja" ? "ja" : "en",
    // 確認に操作が要るときだけ枠を出す（Yoshi の指示 2026-12-09: Cloudflare の枠は基本的に見せない）。
    appearance: "interaction-only",
    callback: (token) => emit("token", token),
    "expired-callback": () => emit("token", ""),
    "error-callback": () => emit("token", ""),
  })
})

onBeforeUnmount(() => {
  if (widgetId !== null && window.turnstile) window.turnstile.remove(widgetId)
})

// トークンは 1 回しか使えないので、送るたびに作り直す。
function reset() {
  emit("token", "")
  if (widgetId !== null && window.turnstile) window.turnstile.reset(widgetId)
}

defineExpose({ reset })
</script>
