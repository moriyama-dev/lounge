/**
 * ベルのお知らせ（Notification）の文面・行き先・日時。
 * お知らせには本文の列が無く、種類（type）と中身（data）から画面の言語で文を作る。
 * ベル（AppNav）とダッシュボードの「最近のアクティビティ」で同じものを使う。
 * 種類を足したら、ここと辞書の notif、api の PushNotifier（CATEGORY_OF・url）・lang/{ja,en}/push.php を合わせる。
 */
import { activeDateLocale } from '../i18n'
import { formatMoney } from './money'

/** お知らせを押したときに開く画面。無ければ null。 */
export function notifPath(n, { isClient = false } = {}) {
  const d = n.data || {}
  if (n.type === 'message_received') {
    // メッセージを開く画面は、顧客も開発者も 1 つ（メニューの「メッセージ」）。
    return '/messages?project=' + d.project_id
  }
  // 「なんでも相談」（顧客 1 人と developer の 1 対 1。§31）
  if (n.type === 'dm_received') return '/messages?dm=' + d.dm_user_id
  if (n.type === 'task_pending_review') {
    return isClient
      ? '/client/tasks/' + d.task_id
      : '/projects/' + d.project_id
  }
  if (n.type === 'task_approved' || n.type === 'task_rejected') {
    return '/projects/' + d.project_id
  }
  if (n.type === 'invoice_sent') {
    // 請求書は「料金」ページ配下の1枚に集約した（開発者・顧客で同じ画面）。
    return '/billing/invoices/' + d.invoice_id
  }
  if (n.type === 'invoice_paid') return '/billing/invoices/' + d.invoice_id + '/receipt'
  if (n.type === 'call_scheduled') {
    // ミーティングの予定は、置いてあるやり取り（メッセージ）を開く。そこに「開く」の付いた目印がある。§32
    return d.dm_user_id ? '/messages?dm=' + d.dm_user_id : '/messages?project=' + d.project_id
  }
  if (n.type.startsWith('subscription_')) {
    return '/billing?tab=Subscriptions'
  }
  if (n.type === 'invitation_accepted' || n.type === 'passkey_link_used' || n.type === 'passkey_added') return '/clients'
  if (n.type === 'own_passkey_added' || n.type === 'own_email_changed' || n.type === 'own_password_changed') return '/settings/passkeys'
  if (n.type === 'email_changed' || n.type === 'login_help') return '/clients'
  // 依頼キュー。PushNotifier::url と揃える。
  if (n.type.startsWith('request_')) return '/requests/' + d.request_id
  if (n.type.startsWith('queue_')) return '/requests?company=' + d.company_id
  if (n.type.startsWith('testimonial_') || n.type === 'referral_received') return '/feedback'
  return null
}

/** お知らせの文。t は vue-i18n の t。 */
export function notifMessage(n, t, { isDeveloper = false } = {}) {
  const d = n.data || {}
  if (n.type === 'message_received') {
    return t('notif.messageReceived', { name: d.sender_name, project: d.project_title, excerpt: d.excerpt })
  }
  if (n.type === 'dm_received') return t('notif.dmReceived', { name: d.sender_name, excerpt: d.excerpt })
  if (n.type === 'task_pending_review') return t('notif.taskPendingReview', { title: d.task_title })
  if (n.type === 'task_approved') return t('notif.taskApproved', { title: d.task_title })
  if (n.type === 'task_rejected') {
    return d.comment
      ? t('notif.taskRejectedComment', { title: d.task_title, comment: d.comment })
      : t('notif.taskRejected', { title: d.task_title })
  }
  if (n.type === 'invoice_sent') return t('notif.invoiceSent', { number: d.invoice_number })
  if (n.type === 'invoice_paid') return t('notif.invoicePaid', { number: d.invoice_number })
  if (n.type === 'invitation_accepted') return t('notif.invitationAccepted', { company: d.company_name, name: d.actor_name })
  if (n.type === 'passkey_link_used') return t('notif.passkeyLinkUsed', { name: d.actor_name })
  if (n.type === 'own_passkey_added') return t('notif.ownPasskeyAdded', { device: d.device })
  if (n.type === 'passkey_added') return t('notif.passkeyAdded', { name: d.actor_name, device: d.device })
  if (n.type === 'own_email_changed') return t('notif.ownEmailChanged', { email: d.email })
  if (n.type === 'email_changed') return t('notif.emailChanged', { name: d.actor_name, old: d.old_email, email: d.email })
  if (n.type === 'login_help') return t('notif.loginHelp', { name: d.company ? `${d.actor_name}・${d.company}` : d.actor_name, email: d.email })
  if (n.type === 'own_password_changed') return t('notif.ownPasswordChanged')
  if (n.type === 'call_scheduled') {
    return t('notif.callScheduled', { host: d.host_name, at: formatDateTime(d.scheduled_at) })
  }
  if (n.type === 'subscription_created') return t('notif.subscriptionCreated', { name: d.subscription_name })
  if (n.type === 'subscription_started') return t('notif.subscriptionStarted', { name: d.subscription_name })
  if (n.type === 'subscription_canceled') return t('notif.subscriptionCanceled', { name: d.subscription_name })
  if (n.type === 'subscription_payment_failed') {
    return t('notif.subscriptionPaymentFailed', {
      name: d.subscription_name,
      amount: formatMoney(d.amount, { currency: d.currency || 'CAD' }),
    })
  }
  if (n.type === 'subscription_amount_changed') {
    const amount = formatMoney(d.amount, { currency: d.currency || 'CAD' })
    return d.effective_at
      ? t('notif.subscriptionAmountChanged', {
        name: d.subscription_name,
        amount,
        date: new Date(d.effective_at).toLocaleDateString(activeDateLocale(), { year: 'numeric', month: 'short', day: 'numeric' }),
      })
      : t('notif.subscriptionAmountChangedNext', { name: d.subscription_name, amount })
  }
  if (n.type === 'subscription_bank_reminder') {
    return t(isDeveloper ? 'notif.subscriptionBankReminderDeveloper' : 'notif.subscriptionBankReminder', { name: d.subscription_name, days: d.days })
  }
  if (n.type === 'subscription_bank_failed') {
    return t(isDeveloper ? 'notif.subscriptionBankFailedDeveloper' : 'notif.subscriptionBankFailed', { name: d.subscription_name })
  }
  const req = { title: d.request_title, company: d.company_name, name: d.actor_name, excerpt: d.excerpt, rating: d.rating }
  if (n.type === 'request_created') return t('notif.requestCreated', req)
  if (n.type === 'request_started') return t('notif.requestStarted', req)
  if (n.type === 'request_delivered') return t('notif.requestDelivered', req)
  if (n.type === 'request_revision') return t('notif.requestRevision', req)
  if (n.type === 'request_approved') return d.rating ? t('notif.requestApprovedRating', req) : t('notif.requestApproved', req)
  if (n.type === 'request_comment') return t('notif.requestComment', req)
  if (n.type === 'request_on_hold') return t('notif.requestOnHold', req)
  if (n.type === 'request_cancelled') return t('notif.requestCancelled', req)
  if (n.type === 'queue_paused') return t('notif.queuePaused', req)
  if (n.type === 'queue_resumed') return t('notif.queueResumed', req)
  if (n.type === 'testimonial_received') return t('notif.testimonialReceived', req)
  if (n.type === 'testimonial_updated') return t('notif.testimonialUpdated', req)
  if (n.type === 'testimonial_deleted') return t('notif.testimonialDeleted', req)
  if (n.type === 'referral_received') return t('notif.referralReceived', { company: d.company_name, name: d.referred_name })
  return d.message || d.body || n.type
}

/** 時刻つきの値（API は UTC の ISO 文字列）を、手元の時刻・画面の言語で出す。 */
export function formatDateTime(iso) {
  if (!iso) return ''
  return new Date(iso).toLocaleString(activeDateLocale())
}
