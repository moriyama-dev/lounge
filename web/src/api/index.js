import axios from "axios"

const api = axios.create({ baseURL: "/api" })

api.interceptors.request.use((config) => {
  const token = localStorage.getItem("token")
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
    const current = localStorage.getItem("token")
    const staleSession = !current || sent !== `Bearer ${current}`
    if (err.response?.status === 401 && !isLoginAttempt && !staleSession) {
      localStorage.removeItem("token")
      window.location.href = "/login"
    }
    // Shadow ユーザー（閲覧専用）の書き込みは API が 403 で断る。画面は本人と同じに見せたまま、知らせるだけ。
    if (err.response?.status === 403 && err.response.data?.shadow) {
      window.dispatchEvent(new CustomEvent("shadow-readonly"))
    }
    return Promise.reject(err)
  }
)

export default api
