// 「アプリとしてインストール」ボタンの裏側。
//
// Chrome / Edge（Android・PC）は、インストールできる状態になると beforeinstallprompt を1回だけ
// 投げてくる。これはページ表示の直後に飛ぶので、main.js から最初に読み込んで取っておき、
// ボタンが押されたときに prompt() で本物の確認ダイアログを出す。
//
// iPhone / iPad の Safari にはこの仕組みが無い（サイトからインストールを始められない）。
// その場合は「共有 → ホーム画面に追加」の手順を画面で案内する。
import { reactive } from "vue"
import { isIos, isStandalone } from "./push"
import { inAppBrowser } from "./passkey"

// インストール済みの端末では、ブラウザのタブで開いたときもインストールの案内を出さない。
//   1. アプリとして開いたとき・インストールした瞬間に、この端末に目印を残す。
//      Android・パソコンの Chrome / Edge はアプリとブラウザで localStorage を共有するので、ブラウザ側でも分かる。
//      iPhone は Safari とホーム画面アプリで共有しないため、Safari 側では分からない（「今は表示しない」で消してもらう）。
//   2. 目印が無くても、Chrome / Edge は getInstalledRelatedApps() で自分のサイトのアプリが入っているかを教えてくれる
//      （manifest の related_applications と組み。目印を足す前にインストールした端末のため。対応していない環境では何もしない）。
//   3. アンインストールされると Chrome / Edge は beforeinstallprompt を出し直すので、そのとき目印を消す。
const INSTALLED_KEY = "takumi_app_installed"

function rememberInstalled(yes) {
  try {
    if (yes) localStorage.setItem(INSTALLED_KEY, "1")
    else localStorage.removeItem(INSTALLED_KEY)
  } catch {}
}

function wasInstalledHere() {
  try { return localStorage.getItem(INSTALLED_KEY) === "1" } catch { return false }
}

if (isStandalone()) rememberInstalled(true)

export const installState = reactive({
  canPrompt: false,   // ボタン1つでインストールできる（Chrome / Edge）
  installed: isStandalone() || wasInstalledHere(),
})

if (!installState.installed && "getInstalledRelatedApps" in navigator) {
  navigator.getInstalledRelatedApps()
    .then((apps) => {
      if (apps.length > 0) {
        installState.installed = true
        rememberInstalled(true)
      }
    })
    .catch(() => {})
}

let deferred = null

window.addEventListener("beforeinstallprompt", (e) => {
  // ブラウザ既定のミニバーは出さず、こちらのボタンから出す。
  e.preventDefault()
  deferred = e
  installState.canPrompt = true
  // インストールできる＝この端末には入っていない（アンインストールされた）。
  if (!isStandalone()) {
    installState.installed = false
    rememberInstalled(false)
  }
})

window.addEventListener("appinstalled", () => {
  deferred = null
  installState.canPrompt = false
  installState.installed = true
  rememberInstalled(true)
})

/**
 * 開いている端末・ブラウザ。インストールの案内（手順と画像）をこれで切り替える。
 *   'inapp'          LINE・Instagram などのアプリ内ブラウザ（インストールできない。Safari / Chrome で開き直してもらう）
 *   'ios26'          iPhone の Safari、iOS 26 以降（「•••」→ 共有 → ホーム画面に追加 → ウェブアプリとして開く → 追加）
 *   'ios-old'        iPhone の Safari、iOS 18 以前（画面下の共有ボタン → ホーム画面に追加 → 追加）
 *   'ipad'           iPad の Safari（上の共有ボタン → ホーム画面に追加 → 追加）
 *   'ios-other'      iPhone・iPad の Chrome など（Safari で開き直してもらう）
 *   'android'        Android の Chrome（⋮ → ホーム画面に追加 → インストール）
 *   'android-other'  Android の Chrome 以外（Chrome で開き直すのがおすすめ）
 *   'mac-safari'     Mac の Safari（ファイル → Dock に追加）
 *   'desktop-other'  パソコンの Firefox など（Chrome / Edge で開き直してもらう）
 *   'desktop'        パソコンの Chrome / Edge（ふつうはボタン 1 つ。出せないときの手順）
 */
export function platform() {
  const ua = navigator.userAgent || ""
  if (inAppBrowser()) return "inapp"
  if (isIos()) {
    if (/CriOS|FxiOS|EdgiOS|OPiOS|GSA\/|YaBrowser|DuckDuckGo/.test(ua)) return "ios-other"
    if (/iPad/.test(ua) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1)) return "ipad"
    // iOS 26 は UA の OS の数字を 18_6 に固定したので、Safari の版（Version/26）で見分ける。
    const v = Number((ua.match(/Version\/(\d+)/) || [])[1] || 0)
    return v >= 26 ? "ios26" : "ios-old"
  }
  if (/Android/.test(ua)) {
    return /Chrome\//.test(ua) && !/SamsungBrowser|EdgA|OPR|Firefox|YaBrowser|wv\)/.test(ua) ? "android" : "android-other"
  }
  if (/Firefox\//.test(ua)) return "desktop-other"
  if (/Macintosh/.test(ua) && /Version\/[\d.]+ .*Safari\//.test(ua) && !/Chrome|Chromium|Edg\//.test(ua)) return "mac-safari"
  return "desktop"
}

/** LINE で開いたときに外部ブラウザ（Safari / Chrome）で開き直す URL。LINE は ?openExternalBrowser=1 で外へ出す。 */
export function externalBrowserUrl() {
  const u = new URL(location.href)
  u.searchParams.set("openExternalBrowser", "1")
  return u.toString()
}

/** 本物のインストール確認を出す。出せなければ false（手順の案内に切り替える）。 */
export async function promptInstall() {
  if (!deferred) return false
  const e = deferred
  deferred = null
  installState.canPrompt = false
  await e.prompt()
  const { outcome } = await e.userChoice
  if (outcome === "accepted") installState.installed = true
  return true
}
