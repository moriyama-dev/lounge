import { defineStore } from "pinia"
import api, { viewAsSession, saveViewAsSession, testLoginSession, saveTestLoginSession } from "../api"
import { clearAllDrafts, forgetAttachmentUrls } from "../services/messages"
import { forgetThisDevice } from "../services/push"
import { signInWithPasskey } from "../services/passkey"

export const useAuthStore = defineStore("auth", {
  state: () => ({
    user: null,
    // 確認用アカウントのタブは、developer がこのブラウザでログインしていなくても使えるように、そのタブのトークンも見る。
    token: localStorage.getItem("token") || testLoginSession()?.token || null,
    // 「この顧客として見る」の最中なら { id, name, expires_at }（このタブだけ）。
    viewingAs: publicPart(viewAsSession()),
    // 確認用アカウントでログインしたタブなら { id, name, expires_at }（このタブだけ）。
    testingAs: publicPart(testLoginSession()),
  }),
  getters: {
    isAuthenticated: (state) => !!state.token && !!state.user,
    isDeveloper: (state) => state.user?.role === "developer",
    isClient: (state) => state.user?.role === "client",
  },
  actions: {
    async login(email, password) {
      const res = await api.post("/auth/login", { email, password })
      await this.startSession(res.data)
    },
    // パスキー（顔・指紋など）でログイン。ボタンのタップから呼ぶこと。
    // 使った鍵の種類（"platform" / "cross-platform" / null）を返す。
    async loginWithPasskey() {
      const data = await signInWithPasskey()
      await this.startSession(data)
      return data.attachment
    },
    async startSession(data) {
      this.token = data.token
      localStorage.setItem("token", this.token)
      this.user = data.user?.data || data.user
      // ログインの応答には「本人にだけ返す項目」（sns_service など）が入らない。
      // 取り直さないと、再読み込みするまでメニューに「SNS Service」が出ない。
      if (!this.user || this.user.sns_service === undefined) await this.fetchUser()
    },
    // この顧客として見る（閲覧専用）。developer のログインはそのまま残る。
    async startViewAs(client) {
      const { data } = await api.post(`/clients/${client.id}/view-as`)
      const user = data.user?.data || data.user
      const session = { token: data.token, id: user.id, name: user.name, expires_at: data.expires_at }
      saveViewAsSession(session)
      this.viewingAs = publicPart(session)
      this.user = user
    },
    // 見るのをやめて developer の画面に戻る。閲覧用のトークンはサーバーでも消す。
    async stopViewAs() {
      if (viewAsSession()) {
        try { await api.post("/auth/logout") } catch {}
      }
      saveViewAsSession(null)
      this.viewingAs = null
      this.user = null
      await this.fetchUser()
    },
    // 確認用アカウントとしてログインする（新しいタブの /test-login から）。developer のログインには触らない。
    startTestLogin(data) {
      const user = data.user?.data || data.user
      saveViewAsSession(null)
      this.viewingAs = null
      const session = { token: data.token, id: user.id, name: user.name, expires_at: data.expires_at }
      saveTestLoginSession(session)
      this.testingAs = publicPart(session)
      this.token = data.token
      this.user = user
    },
    // 確認用アカウントのログインを終える。トークンはサーバーでも消す。通知の購読と developer のログインはそのまま。
    async endTestLogin() {
      if (testLoginSession()) {
        try { await api.post("/auth/logout") } catch {}
      }
      saveTestLoginSession(null)
      this.testingAs = null
      this.user = null
      this.token = localStorage.getItem("token")
    },
    async logout() {
      if (this.testingAs) return this.endTestLogin()
      if (this.viewingAs) await this.stopViewAs()
      // トークンを捨てる前に、この端末の通知の購読を外す（共用端末に前の人の通知が届かないように）。
      await forgetThisDevice()
      // メッセージの書きかけと、読み込んだ添付を消す（共用のパソコンに残さない）。
      clearAllDrafts()
      forgetAttachmentUrls()
      try { await api.post("/auth/logout") } catch {}
      this.token = null
      this.user = null
      localStorage.removeItem("token")
    },
    async fetchUser() {
      if (!this.token) return
      try {
        const res = await api.get("/auth/me")
        this.user = res.data?.data || res.data
      } catch (e) {
        if (e.response?.status === 401 && viewAsSession()) {
          // 閲覧用のトークンだけが切れた。developer として取り直す。
          saveViewAsSession(null)
          this.viewingAs = null
          return this.fetchUser()
        }
        if (e.response?.status === 401 && testLoginSession()) {
          // 確認用アカウントのログインだけが切れた。developer のログインは消さない。
          saveTestLoginSession(null)
          this.testingAs = null
          this.user = null
          this.token = localStorage.getItem("token")
          return
        }
        if (e.response?.status === 401) {
          this.token = null
          this.user = null
          localStorage.removeItem("token")
        }
      }
    },
  },
})

function publicPart(session) {
  return session ? { id: session.id, name: session.name, expires_at: session.expires_at } : null
}
