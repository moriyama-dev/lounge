<template>
  <!-- 招待リンク・パスキー追加リンクを発行した直後の表示。トークンは DB にハッシュでしか残らないので、リンクを出せるのはこの時だけ。 -->
  <div class="space-y-3">
    <p class="text-sm text-gray-600">{{ t(recovery ? "inviteLink.recoveryLead" : "inviteLink.lead") }}</p>
    <div class="bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 break-all text-xs font-mono text-gray-800">{{ url }}</div>

    <div class="grid grid-cols-2 gap-2">
      <button type="button" @click="copy('link', url)" :class="btn">
        {{ copied === "link" ? t("inviteLink.copied") : t("inviteLink.copyLink") }}
      </button>
      <button type="button" @click="copy('line', lineUrl)" :class="btn" :title="t('inviteLink.lineHelp')">
        {{ copied === "line" ? t("inviteLink.copied") : t("inviteLink.copyLine") }}
      </button>
      <button type="button" @click="copy('ja', message('ja'))" :class="btn">
        {{ copied === "ja" ? t("inviteLink.copied") : t("inviteLink.copyMessageJa") }}
      </button>
      <button type="button" @click="copy('en', message('en'))" :class="btn">
        {{ copied === "en" ? t("inviteLink.copied") : t("inviteLink.copyMessageEn") }}
      </button>
    </div>

    <ul class="text-xs text-gray-500 space-y-1 list-disc pl-4">
      <li>{{ t(recovery ? "inviteLink.recoveryOnlyNow" : "inviteLink.onlyNow") }}</li>
      <li>{{ t("inviteLink.lineHelp") }}</li>
      <li>{{ t(recovery ? "inviteLink.recoveryNotify" : "inviteLink.notify") }}</li>
    </ul>
  </div>
</template>

<script setup>
import { ref, computed } from "vue"
import { useI18n } from "vue-i18n"

// kind: "invite"（新しく招待）/ "recovery"（パスキー追加リンク。既存のアカウントにパスキーを足す）
const props = defineProps({
  url: { type: String, required: true },
  kind: { type: String, default: "invite" },
})
const { t } = useI18n()
const copied = ref("")
const recovery = computed(() => props.kind === "recovery")
const btn = "text-xs border border-indigo-300 text-indigo-700 px-2 py-2 rounded-lg hover:bg-indigo-50 cursor-pointer"

// LINE で開いたときに、アプリ内ブラウザではなく外部ブラウザ（Safari / Chrome）で開かせる。
const lineUrl = computed(() => props.url + (props.url.includes("?") ? "&" : "?") + "openExternalBrowser=1")

// 案内文は画面の言語ではなく、相手に送る言語で作る。
function message(locale) {
  return t(recovery.value ? "inviteLink.recoveryMessage" : "inviteLink.message", { url: props.url }, { locale })
}

async function copy(kind, text) {
  try {
    await navigator.clipboard.writeText(text)
  } catch {
    // http の開発環境など clipboard API が無いとき
    const ta = document.createElement("textarea")
    ta.value = text
    ta.style.position = "fixed"
    ta.style.opacity = "0"
    document.body.appendChild(ta)
    ta.select()
    document.execCommand("copy")
    document.body.removeChild(ta)
  }
  copied.value = kind
  setTimeout(() => { if (copied.value === kind) copied.value = "" }, 2000)
}
</script>
