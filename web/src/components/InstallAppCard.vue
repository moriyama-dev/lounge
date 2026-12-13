<template>
  <section v-if="visible" class="mt-6">
    <!-- 横並びにするかは、画面の幅ではなくカード自身の幅で決める（@container）。ログイン画面の細い列
         （max-w-md）では、画面が広くても縦に積む。以前は sm: で決めていて、説明が 1 行 4 文字ほどに
         潰れ、ボタンがカードからはみ出していた（2026-12-13）。
         下の手順の案内（fixed）を @container の中に入れないこと。中に入れると、画面ではなくカードに貼り付く。 -->
    <div class="@container">
      <div class="takumi-card p-5 flex flex-col @xl:flex-row items-center gap-4 text-center @xl:text-left">
        <img src="/favicon-192.png" alt="" class="w-14 h-14 rounded-2xl shadow shrink-0" />
        <div class="flex-1 min-w-0">
          <div class="font-semibold text-ink">{{ t("install.title") }}</div>
          <p class="text-sm text-gray-500 mt-0.5">{{ t("install.lead") }}</p>
        </div>
        <div class="flex flex-col items-center gap-1 shrink-0">
          <button @click="install" class="btn-takumi px-5 py-2.5 font-medium cursor-pointer whitespace-nowrap">📲 {{ t("install.button") }}</button>
          <button @click="dismiss" class="text-xs text-gray-400 hover:text-gray-600 cursor-pointer">{{ t("install.later") }}</button>
        </div>
      </div>
    </div>

    <!-- 手順の案内（iPhone など、ボタン 1 つではインストールできないとき）。開いている端末・ブラウザで中身を変える。 -->
    <div v-if="showGuide" class="fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center p-3 sm:p-4 text-left" @click.self="showGuide = false">
      <div class="bg-white rounded-2xl shadow-xl w-full max-w-sm p-5 max-h-[92vh] overflow-y-auto">
        <h3 class="font-serif text-lg font-semibold text-ink mb-3">{{ t("install.guideTitle") }}</h3>

        <!-- 画像つきの手順（iPhone・iPad の Safari、Android の Chrome）。1 ステップずつ見せる。 -->
        <template v-if="imageSteps">
          <img :src="imageSrc(step)" :alt="t(`install.${imageSteps.key}_${step}`)" width="600" height="640"
               class="w-full h-auto rounded-xl bg-[#fbf7ef]" />
          <div class="flex items-start gap-3 mt-3 min-h-[4.5rem]">
            <span class="w-7 h-7 rounded-full bg-ink text-white text-sm font-semibold flex items-center justify-center shrink-0">{{ step }}</span>
            <p class="text-[15px] text-gray-800 leading-relaxed pt-0.5">{{ t(`install.${imageSteps.key}_${step}`) }}</p>
          </div>
          <p v-if="os === 'ios26' && step === 1" class="text-xs text-gray-500 mt-2">{{ t("install.ios26Layout") }}</p>
          <p v-if="isIosSafari && step === 2" class="text-xs text-gray-500 mt-2">{{ t("install.missing") }}</p>
          <template v-if="isIosSafari && step === imageSteps.count">
            <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mt-3">{{ t("install.iosLogin") }}</p>
            <p class="text-xs text-gray-400 mt-2">{{ t("install.iosNote") }}</p>
          </template>

          <!-- 点と「戻る・次へ」 -->
          <div class="flex justify-center gap-1.5 mt-4" aria-hidden="true">
            <span v-for="i in imageSteps.count" :key="i" class="w-2 h-2 rounded-full" :class="i === step ? 'bg-ink' : 'bg-gray-300'"></span>
          </div>
          <div class="flex gap-2 mt-4">
            <button v-if="step > 1" @click="step--" class="flex-1 border border-gray-300 text-gray-700 rounded-lg py-2.5 text-sm cursor-pointer">{{ t("install.back") }}</button>
            <button v-if="step < imageSteps.count" @click="step++" class="flex-1 bg-indigo-600 text-white rounded-lg py-2.5 text-sm font-medium cursor-pointer">
              {{ t("install.next") }} <span class="opacity-70 text-xs ml-1">{{ t("install.stepOf", { n: step, total: imageSteps.count }) }}</span>
            </button>
            <button v-else @click="showGuide = false" class="flex-1 bg-indigo-600 text-white rounded-lg py-2.5 text-sm font-medium cursor-pointer">{{ t("install.done") }}</button>
          </div>
        </template>

        <!-- 追加できないブラウザ：Safari / Chrome で開き直してもらう -->
        <template v-else-if="needsOtherBrowser">
          <p class="text-sm text-gray-700 leading-relaxed">{{ otherBrowserText }}</p>
          <a v-if="inApp === 'LINE'" :href="externalUrl" class="mt-4 block text-center w-full bg-indigo-600 text-white rounded-lg py-2.5 text-sm font-medium">{{ t("install.openExternal") }}</a>
          <button @click="copyUrl" class="mt-3 w-full border border-indigo-600 text-indigo-600 rounded-lg py-2.5 text-sm cursor-pointer">
            {{ copied ? t("install.copied") : t("install.copyUrl") }}
          </button>
          <button @click="showGuide = false" class="mt-3 w-full text-gray-500 text-sm py-2 cursor-pointer">{{ t("common.close") }}</button>
        </template>

        <!-- 文字だけの手順（Mac の Safari、パソコンの Chrome / Edge） -->
        <template v-else>
          <ol class="space-y-4">
            <li v-for="(text, i) in textSteps" :key="i" class="flex gap-3 items-start">
              <span class="w-7 h-7 rounded-full bg-ink text-white text-sm font-semibold flex items-center justify-center shrink-0">{{ i + 1 }}</span>
              <div class="text-sm text-gray-700 pt-0.5">{{ text }}</div>
            </li>
          </ol>
          <button @click="showGuide = false" class="mt-5 w-full bg-indigo-600 text-white rounded-lg py-2.5 text-sm cursor-pointer">{{ t("common.close") }}</button>
        </template>
      </div>
    </div>
  </section>
</template>

<script setup>
import { ref, computed } from "vue"
import { useI18n } from "vue-i18n"
import { installState, platform, promptInstall, externalBrowserUrl } from "../services/install"
import { inAppBrowser } from "../services/passkey"
import { isIos } from "../services/push"

const { t, locale } = useI18n()
const os = platform()
const inApp = inAppBrowser()
const externalUrl = externalBrowserUrl()
const showGuide = ref(false)
const copied = ref(false)
const step = ref(1)

// 「今は表示しない」は端末ごとの好み。保存できない環境（プライベートモード等）でも動くように。
const KEY = "takumi_install_dismissed"
const dismissed = ref((() => { try { return localStorage.getItem(KEY) === "1" } catch { return false } })())

const visible = computed(() => !installState.installed && !dismissed.value)

// 画像は public/install-guide/{key}-{ja|en}-{n}.png。作り方は GitHub の moriyama-dev/pwa-install-guide（illustrations/）。
const IMAGE_STEPS = {
  "ios26": { key: "ios26", count: 5 },
  "ios-old": { key: "iosOld", count: 4 },
  "ipad": { key: "ipad", count: 4 },
  "android": { key: "android", count: 4 },
}
const imageSteps = IMAGE_STEPS[os] || null
const isIosSafari = ["ios26", "ios-old", "ipad"].includes(os)

function imageSrc(n) {
  const lang = locale.value === "en" ? "en" : "ja"
  return `/install-guide/${imageSteps.key}-${lang}-${n}.png`
}

const needsOtherBrowser = ["inapp", "ios-other", "android-other", "desktop-other"].includes(os)
const otherBrowserText = computed(() => {
  if (os === "inapp") return t("install.inApp", { app: inApp }) + (locale.value === "en" ? " " : "") + t(isIos() ? "install.inAppIos" : "install.inAppAndroid")
  if (os === "ios-other") return t("install.openInSafari")
  if (os === "android-other") return t("install.androidOther")
  return t("install.desktopOther")
})

const textSteps = computed(() => os === "mac-safari"
  ? [t("install.mac1"), t("install.mac2"), t("install.mac3")]
  : [t("install.desktop1"), t("install.desktop2")])

async function install() {
  // Chrome / Edge はここで本物の確認ダイアログが出る。出せないときだけ手順を案内する。
  if (installState.canPrompt && await promptInstall()) return
  step.value = 1
  showGuide.value = true
}

function dismiss() {
  dismissed.value = true
  try { localStorage.setItem(KEY, "1") } catch {}
}

async function copyUrl() {
  try {
    await navigator.clipboard.writeText(location.origin)
    copied.value = true
  } catch {}
}
</script>
