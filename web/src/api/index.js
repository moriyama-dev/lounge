import axios from "axios"

const api = axios.create({ baseURL: "/api" })

// 「この顧客として見る」（閲覧専用）の最中は、このタブだけ閲覧用のトークンを使う。
// sessionStorage はタブごとなので、ほかのタブの developer の画面には影響しない。
// developer 本人のトークン（localStorage）はそのまま残り、やめると元に戻る。
const VIEW_AS_KEY = "viewAs"

export function viewAsSession() {
  try { return JSON.parse(sessionStorage.getItem(VIEW_AS_KEY) || "null") } catch { return null }
}

export function saveViewAsSession(session) {
  try {
    if (session) sessionStorage.setItem(VIEW_AS_KEY, JSON.stringify(session))
    else sessionStorage.removeItem(VIEW_AS_KEY)
  } catch {}
}

// 確認用アカウントでのログイン（設定の画面のボタンから開いた新しいタブ）。これもタブごとの sessionStorage に置き、
// 同じブラウザの developer のログイン（localStorage）には触らない。
const TEST_LOGIN_KEY = "testLogin"

export function testLoginSession() {
  try { return JSON.parse(sessionStorage.getItem(TEST_LOGIN_KEY) || "null") } catch { return null }
}

export function saveTestLoginSession(session) {
  try {
    if (session) sessionStorage.setItem(TEST_LOGIN_KEY, JSON.stringify(session))
    else sessionStorage.removeItem(TEST_LOGIN_KEY)
  } catch {}
}

export function activeToken() {
  return viewAsSession()?.token || testLoginSession()?.token || localStorage.getItem("token")
}

api.interceptors.request.use((config) => {
  const token = activeToken()
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})

api.interceptors.response.use(
  (res) => res,
  (err) => {
    // セッション切れの 401 だけを扱う。次の 401 は無視する（再読み込みしない）:
    //  - ログインの試み自体（パスワード違い・パスキーの検証失敗）… 画面に理由を出すため
    //  - 今のトークンではない要求（ログアウト直後に戻ってきた定期取得など）… 再読み込みで
    //    パスキーの認証画面を中断させたり、直後に入り直した新しいトークンを消したりしないため
    const isLoginAttempt = /^\/auth\/(login|passkey)/.test(err.config?.url || "")
    const sent = String(err.config?.headers?.Authorization || "")
    const current = activeToken()
    const staleSession = !current || sent !== `Bearer ${current}`
    if (err.response?.status === 401 && !isLoginAttempt && !staleSession) {
      if (viewAsSession()) {
        // 「この顧客として見る」の期限切れ（2時間）など。developer の画面に戻すだけで、ログアウトはしない。
        saveViewAsSession(null)
        window.location.href = "/clients"
      } else if (testLoginSession()) {
        // 確認用アカウントのログインが切れた（12 時間）。developer のログインは消さずに、終わったことを知らせる。
        saveTestLoginSession(null)
        window.location.href = "/test-login"
      } else {
        localStorage.removeItem("token")
        window.location.href = "/login"
      }
    }
    // 「この顧客として見る」（閲覧専用）の書き込みは API が 403 で断る。画面は本人と同じに見せたまま、知らせるだけ。
    if (err.response?.status === 403 && err.response.data?.view_as) {
      window.dispatchEvent(new CustomEvent("view-as-readonly"))
    }
    return Promise.reject(err)
  }
)

export default api
