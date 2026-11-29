import { defineStore } from "pinia"
import api from "../api"
import { forgetThisDevice } from "../services/push"
import { signInWithPasskey } from "../services/passkey"

export const useAuthStore = defineStore("auth", {
  state: () => ({
    user: null,
    token: localStorage.getItem("token"),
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
    async loginWithPasskey() {
      await this.startSession(await signInWithPasskey())
    },
    async startSession(data) {
      this.token = data.token
      localStorage.setItem("token", this.token)
      this.user = data.user?.data || data.user
      if (!this.user) await this.fetchUser()
    },
    async logout() {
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
        if (e.response?.status === 401) {
          this.token = null
          this.user = null
          localStorage.removeItem("token")
        }
      }
    },
  },
})
