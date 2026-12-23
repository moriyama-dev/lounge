import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '../stores/auth'

const routes = [
  { path: '/', redirect: '/dashboard' },
  { path: '/login', component: () => import('../views/LoginView.vue'), meta: { guest: true } },
  // SNS Service（別のアプリ）の入口。ログイン済みならすぐ移動し、まだならログインを経てここに戻る。
  { path: '/sns-service', component: () => import('../views/SnsServiceLaunchView.vue'), meta: { auth: true, fullscreen: true } },
  { path: '/invite/:token', component: () => import('../views/InviteView.vue') },
  { path: '/passkey-link/:token', component: () => import('../views/PasskeyLinkView.vue') },
  // ログイン用メールアドレスの変更の確認（新しいアドレスに届いたリンク）と、パスワードの再設定（developer）。§21
  { path: '/email-change/:token', component: () => import('../views/EmailChangeView.vue') },
  { path: '/forgot-password', component: () => import('../views/ForgotPasswordView.vue'), meta: { guest: true } },
  { path: '/reset-password/:token', component: () => import('../views/ResetPasswordView.vue') },
  { path: '/dashboard', component: () => import('../views/DashboardView.vue'), meta: { auth: true, role: 'developer' } },
  { path: '/companies', component: () => import('../views/CompaniesView.vue'), meta: { auth: true, role: 'developer' } },
  { path: '/clients', component: () => import('../views/ClientsView.vue'), meta: { auth: true, role: 'developer' } },
  // 案件（部屋）は顧客も開ける。作れる会社の照合はサーバー側（ProjectController::store）。
  { path: '/projects', component: () => import('../views/ProjectsView.vue'), meta: { auth: true } },
  { path: '/messages', component: () => import('../views/MessagesView.vue'), meta: { auth: true } },
  // 「イメージ」= ホワイトボード。一覧（Miro のダッシュボード相当）と編集画面（ボード相当）。
  // どちらも開発者・顧客で共通（見える範囲は API 側の Board::visibleTo が決める）。
  { path: '/boards', component: () => import('../views/BoardsView.vue'), meta: { auth: true } },
  { path: '/boards/:id', component: () => import('../views/BoardView.vue'), meta: { auth: true, fullscreen: true } },
  // 料金：サービス内容と、案件をまたいだ請求書・領収書
  { path: '/billing', component: () => import('../views/BillingView.vue'), meta: { auth: true } },
  { path: '/billing/invoices/:id', component: () => import('../views/BillingInvoiceView.vue'), meta: { auth: true } },
  { path: '/billing/invoices/:id/receipt', component: () => import('../views/BillingInvoiceView.vue'), meta: { auth: true } },
  { path: '/projects/:id', component: () => import('../views/ProjectDetailView.vue'), meta: { auth: true } },
  { path: '/projects/:id/tasks/create', component: () => import('../views/TaskCreateView.vue'), meta: { auth: true, role: 'developer' } },
  { path: '/projects/:id/invoices/create', component: () => import('../views/InvoiceCreateView.vue'), meta: { auth: true, role: 'developer' } },
  // 上のメニューの「ミーティング」（一覧・始める・予約する）。部屋はすぐ下の /meetings/:callId。
  { path: '/meetings', component: () => import('../views/MeetingsView.vue'), meta: { auth: true } },
  // ミーティングの部屋（§32）。開発者と顧客で共通。置き場所がプロジェクトでも「なんでも相談」でも同じ画面で、
  // 入れるのは呼ばれている人だけ（API 側の /calls/{call} が確かめる）。メニューは出さず、画面いっぱいに使う。
  { path: '/meetings/:callId(\\d+)', component: () => import('../views/MeetingView.vue'), meta: { auth: true, fullscreen: true } },
  // 前の通話画面の場所。届いている古い通知と、端末に残っている古い画面のリンクが切れないように送る。
  { path: '/projects/:id/calls/:callId(\\d+)', redirect: (to) => `/meetings/${to.params.callId}` },
  // 依頼キュー（Conte Studios の VIP 方式）。開発者・顧客で共通（見える範囲は API 側）。
  { path: '/requests', component: () => import('../views/RequestsView.vue'), meta: { auth: true } },
  { path: '/requests/:id', component: () => import('../views/RequestDetailView.vue'), meta: { auth: true } },
  // 推薦文と紹介。顧客は書く、開発者は読む。
  { path: '/feedback', component: () => import('../views/FeedbackView.vue'), meta: { auth: true } },
  // 端末への通知（Web Push）の設定。開発者・顧客で共通。
  { path: '/settings/notifications', component: () => import('../views/NotificationSettingsView.vue'), meta: { auth: true } },
  // 確認用アカウントでのログイン（設定の画面のボタンが開く新しいタブ。# のあとに 1 分・1 回きりの券）。
  { path: '/test-login', component: () => import('../views/TestLoginView.vue'), meta: { fullscreen: true } },
  { path: '/settings/passkeys', component: () => import('../views/PasskeySettingsView.vue'), meta: { auth: true } },
  { path: '/client/dashboard', component: () => import('../views/ClientDashboardView.vue'), meta: { auth: true, role: 'client' } },
  { path: '/client/tasks/:id', component: () => import('../views/ClientTaskView.vue'), meta: { auth: true, role: 'client' } },
  // 前は顧客専用のメッセージ画面だった。届いている古い通知のリンクが切れないように、メニューの「メッセージ」へ送る。
  { path: '/client/projects/:id/messages', redirect: (to) => ({ path: '/messages', query: { ...to.query, project: to.params.id } }) },
  // 旧リンク（通知やブックマーク）は新しい請求書ページへ送る。
  { path: '/client/invoices/:id', redirect: (to) => `/billing/invoices/${to.params.id}` },
]

const router = createRouter({
  history: createWebHistory(),
  routes,
})

router.beforeEach(async (to) => {
  const auth = useAuthStore()
  // リロード直後など、トークンはあるがユーザー未取得のときは取得完了を待つ
  if (auth.token && !auth.user) {
    await auth.fetchUser()
  }
  // SNS Service の入口から来た人だけ、ログインのあとの行き先を覚えておく。
  // 覚えるのは決まった 1 つ（next=sns-service）だけで、好きな URL には飛ばさない。
  if (to.meta.auth && !auth.isAuthenticated) {
    return to.path === '/sns-service' ? { path: '/login', query: { next: 'sns-service' } } : '/login'
  }
  if (to.meta.guest && auth.isAuthenticated) {
    if (to.path === '/login' && to.query.next === 'sns-service') return '/sns-service'
    return auth.isDeveloper ? '/dashboard' : '/client/dashboard'
  }
  if (to.meta.role === 'developer' && auth.isAuthenticated && !auth.isDeveloper) return '/client/dashboard'
  if (to.meta.role === 'client' && auth.isAuthenticated && !auth.isClient) return '/dashboard'
})

export default router
