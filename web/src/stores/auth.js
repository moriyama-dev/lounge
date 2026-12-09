import { defineStore } from "pinia"
import api, { viewAsSession, saveViewAsSession } from "../api"
import { forgetThisDevice } from "../services/push"
import { signInWithPasskey } from "../services/passkey"

export const useAuthStore = defineStore("auth", {
  state: () => ({
    user: null,
    token: localStorage.getItem("token"),
    // 「この顧客として見る」の最中なら { id, name, expires_at }（このタブだけ）。
    viewingAs: publicPart(viewAsSession()),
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
      if (!this.user) await this.fetchUser()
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
    async logout() {
      if (this.viewingAs) await this.stopViewAs()
      // トークンを捨てる前に、この端末の通知の購読を外す（共用端末に前の人の通知が届かないように）。
      await forgetThisDevice()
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
