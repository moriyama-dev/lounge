<template>
  <!-- ログイン用メールアドレスの変更の確認。新しいアドレスに届いたリンクを開き、変更を頼んだ画面に出ている 6 桁のコードを入れる。 -->
  <div class="min-h-screen flex items-center justify-center takumi-gradient px-4 py-10 relative">
    <div class="absolute top-5 right-5">
      <LangSwitch />
    </div>
    <div class="w-full max-w-md">
      <div class="flex flex-col items-center mb-6">
        <img src="/logo.png" alt="Takumi" class="h-14 w-14 object-contain mb-3" />
        <h1 class="font-serif text-2xl font-semibold text-ink text-center leading-tight">Takumi Web Services</h1>
        <div class="takumi-gold-rule mt-3"></div>
      </div>

      <div class="takumi-card p-7">
        <div v-if="loading" class="text-center text-gray-400 py-8">{{ t("common.loading") }}</div>

        <div v-else-if="done" class="text-center py-2">
          <div class="text-4xl mb-3">✅</div>
          <h2 class="text-lg font-bold text-gray-800 mb-2">{{ t("emailChange.doneTitle") }}</h2>
          <p class="text-gray-500 text-sm leading-relaxed">{{ t("emailChange.doneBody", { email: newEmail }) }}</p>
          <router-link to="/login" class="inline-block mt-5 text-sm text-gold font-semibold hover:text-navy">{{ t("invite.goToLogin") }}</router-link>
        </div>

        <div v-else-if="problem" class="text-center py-2">
          <div class="text-4xl mb-3">⚠️</div>
          <h2 class="text-lg font-bold text-gray-800 mb-2">{{ t(`emailChange.${problem}Title`) }}</h2>
          <p class="text-gray-500 text-sm leading-relaxed">{{ t(`emailChange.${problem}Body`) }}</p>
        </div>

        <form v-else @submit.prevent="submit" class="space-y-5">
          <div class="text-center">
            <p class="text-gray-700 text-sm">{{ t("emailChange.lead") }}</p>
            <p class="font-semibold text-ink mt-1 break-all">{{ newEmail }}</p>
          </div>
          <p class="text-xs text-gray-500 leading-relaxed">{{ t("emailChange.sub") }}</p>
          <div>
            <label for="code" class="block text-sm font-medium text-gray-700 mb-1.5">{{ t("emailChange.codeLabel") }}</label>
            <input id="code" v-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123 456"
              @input="formatCode"
              class="w-full bg-sand border border-mist rounded-xl px-4 py-3 text-center text-2xl tracking-[0.3em] font-mono text-ink focus:outline-none focus:ring-2 focus:ring-gold/60 focus:border-gold transition" />
          </div>
          <p v-if="error" class="text-red-500 text-sm">{{ error }}</p>
          <button type="submit" :disabled="submitting || digits.length !== 6"
            class="btn-takumi w-full py-3 font-medium disabled:opacity-50 cursor-pointer">
            {{ submitting ? t("emailChange.confirming") : t("emailChange.confirm") }}
          </button>
          <p class="text-xs text-gray-400 leading-relaxed">{{ t("emailChange.notYou") }}</p>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import api from "../api"
import LangSwitch from "../components/LangSwitch.vue"

const { t } = useI18n()
const route = useRoute()

const loading = ref(true)
const problem = ref("") // "invalid" | "used" | "expired" | "locked" | "taken"
const newEmail = ref("")
const code = ref("")
const error = ref("")
const submitting = ref(false)
const done = ref(false)
const digits = computed(() => code.value.replace(/\D/g, ""))

function problemFor(res) {
  if (res?.status === 409) return res.data?.email_taken ? "taken" : "used"
  if (res?.status === 410) return res.data?.locked ? "locked" : "expired"
  return "invalid"
}

// 「123456」も「123 456」も受け付け、3 桁 + 3 桁に整える。
function formatCode() {
  const d = digits.value.slice(0, 6)
  code.value = d.length > 3 ? `${d.slice(0, 3)} ${d.slice(3)}` : d
}

onMounted(async () => {
  try {
    const { data } = await api.get(`/email-changes/${route.params.token}`)
    newEmail.value = data.new_email
  } catch (e) {
    problem.value = problemFor(e.response)
  } finally {
    loading.value = false
  }
})

async function submit() {
  error.value = ""
  submitting.value = true
  try {
    await api.post(`/email-changes/${route.params.token}`, { code: digits.value })
    done.value = true
  } catch (e) {
    const res = e.response
    if (res?.status === 422 && res.data?.attempts_left !== undefined) {
      error.value = t("emailChange.wrongCode", { left: res.data.attempts_left })
      code.value = ""
    } else if ([404, 409, 410].includes(res?.status)) {
      problem.value = problemFor(res)
    } else if (res?.status === 429) {
      error.value = t("emailChange.tooFast")
    } else {
      error.value = t("emailChange.failed")
    }
  } finally {
    submitting.value = false
  }
}
</script>
