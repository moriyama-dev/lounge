// パスキー（WebAuthn）。サーバーとは JSON（base64url）でやり取りし、ブラウザの API とは
// ArrayBuffer でやり取りするので、その変換だけをここに置く。
// 仕様は /home/yoshi/CLAUDE.md の「ログイン（パスキー＋生体認証）の仕様」。
import api from "../api"

export function passkeySupported() {
  return typeof window !== "undefined"
    && !!window.PublicKeyCredential
    && !!navigator.credentials?.create
    && window.isSecureContext
}

// LINE・WhatsApp・Instagram・Facebook などのアプリ内ブラウザ。パスキーの作成・使用に失敗しやすい。
export function inAppBrowser() {
  const ua = navigator.userAgent || ""
  if (/\bLine\//i.test(ua)) return "LINE"
  if (/WhatsApp/i.test(ua)) return "WhatsApp"
  if (/Instagram/i.test(ua)) return "Instagram"
  if (/FBAN|FBAV|FB_IAB/i.test(ua)) return "Facebook"
  if (/MicroMessenger/i.test(ua)) return "WeChat"
  return null
}

function toBytes(b64url) {
  const b64 = b64url.replace(/-/g, "+").replace(/_/g, "/")
  const bin = atob(b64 + "===".slice((b64.length + 3) % 4))
  return Uint8Array.from(bin, (c) => c.charCodeAt(0))
}

function toB64url(buf) {
  const bytes = new Uint8Array(buf)
  let bin = ""
  for (const b of bytes) bin += String.fromCharCode(b)
  return btoa(bin).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "")
}

function creationOptions(json) {
  return {
    ...json,
    challenge: toBytes(json.challenge),
    user: { ...json.user, id: toBytes(json.user.id) },
    excludeCredentials: (json.excludeCredentials || []).map((c) => ({ ...c, id: toBytes(c.id) })),
  }
}

function requestOptions(json) {
  return {
    ...json,
    challenge: toBytes(json.challenge),
    allowCredentials: (json.allowCredentials || []).map((c) => ({ ...c, id: toBytes(c.id) })),
  }
}

function attestationJSON(cred) {
  const r = cred.response
  return {
    id: cred.id,
    rawId: toB64url(cred.rawId),
    type: cred.type,
    response: {
      clientDataJSON: toB64url(r.clientDataJSON),
      attestationObject: toB64url(r.attestationObject),
      transports: typeof r.getTransports === "function" ? r.getTransports() : [],
    },
  }
}

function assertionJSON(cred) {
  const r = cred.response
  return {
    id: cred.id,
    rawId: toB64url(cred.rawId),
    type: cred.type,
    response: {
      clientDataJSON: toB64url(r.clientDataJSON),
      authenticatorData: toB64url(r.authenticatorData),
      signature: toB64url(r.signature),
      userHandle: r.userHandle ? toB64url(r.userHandle) : null,
    },
  }
}

// 利用者が認証画面を閉じた・時間切れ（NotAllowedError）は「キャンセル」として扱い、エラー表示しない。
export function wasCancelled(e) {
  return e?.name === "NotAllowedError" || e?.name === "AbortError"
}

// ログイン。成功したらサーバーの応答（token と user）に、使った鍵の種類 attachment を足して返す。
// attachment は "platform"（この端末のパスキー）/ "cross-platform"（スマホの QR・セキュリティキー）/ null（ブラウザが教えない）。
// ボタンのタップから呼ぶこと。
export async function signInWithPasskey() {
  const { data: start } = await api.post("/auth/passkey/options")
  const cred = await navigator.credentials.get({ publicKey: requestOptions(start.publicKey) })
  const { data } = await api.post("/auth/passkey", { ceremony: start.ceremony, credential: assertionJSON(cred) })
  return { ...data, attachment: cred.authenticatorAttachment ?? null }
}

// パソコンか（スマホ・タブレットではない）。iPad は Mac と名乗るのでタッチ点の数で見分ける。
export function isComputer() {
  if (navigator.userAgentData?.mobile) return false
  const ua = navigator.userAgent || ""
  if (/Android|iPhone|iPad|iPod|Mobile/i.test(ua)) return false
  if (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1) return false
  return true
}

// この端末にパスキーを作れるか（Windows Hello・Touch ID などが使える状態か）。
async function platformAuthenticatorAvailable() {
  try {
    return await window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()
  } catch {
    return false
  }
}

// 「このパソコンにも登録しますか？」を断ったか。利用者ごと・このブラウザだけに覚える（共用 PC 用）。
const declinedKey = (userId) => `takumi_passkey_pc_declined:${userId}`

export function declinePcOffer(userId) {
  try { localStorage.setItem(declinedKey(userId), "1") } catch {}
}

// スマホの QR などでパソコンにログインした直後に「このパソコンにも登録しますか？」と聞くか。
// 仕様: /home/yoshi/CLAUDE.md「端末別」。断った人・この端末にパスキーを作れないパソコンには聞かない。
export async function shouldOfferThisComputer(attachment, userId) {
  if (attachment !== "cross-platform" || !userId || !isComputer()) return false
  try {
    if (localStorage.getItem(declinedKey(userId))) return false
  } catch {}
  return platformAuthenticatorAvailable()
}

// ログイン中の本人の端末にパスキーを追加する。ボタンのタップから呼ぶこと。
// thisDeviceOnly: この端末（Windows Hello・Touch ID など）にだけ作る。スマホの QR やセキュリティキーを選択肢に出さない。
// その場合の InvalidStateError は「この端末に既にある」という意味になる。サーバーの検証は作られた場所を問わない。
export async function registerPasskey({ thisDeviceOnly = false } = {}) {
  const { data: start } = await api.post("/passkeys/options")
  const publicKey = creationOptions(start.publicKey)
  if (thisDeviceOnly) {
    publicKey.authenticatorSelection = { ...publicKey.authenticatorSelection, authenticatorAttachment: "platform" }
  }
  const cred = await navigator.credentials.create({ publicKey })
  const { data } = await api.post("/passkeys", { ceremony: start.ceremony, credential: attestationJSON(cred) })
  return data.data
}

// 招待リンクから参加する。1往復目で名前とメールを確かめ（誤りは 422 で返る）、
// 端末でパスキーを作り、2往復目でアカウントができる。ボタンのタップから呼ぶこと。
export async function joinWithPasskey(token, name, email) {
  const { data: start } = await api.post(`/invitations/${token}/passkey/options`, { name, email })
  const cred = await navigator.credentials.create({ publicKey: creationOptions(start.publicKey) })
  const { data } = await api.post(`/invitations/${token}/accept`, { ceremony: start.ceremony, credential: attestationJSON(cred) })
  return data
}

// パスキー追加リンク（復旧）から、既存のアカウントにこの端末のパスキーを足す。成功したらログイン済みになる。
export async function addPasskeyWithLink(token) {
  const { data: start } = await api.post(`/passkey-links/${token}/options`)
  const cred = await navigator.credentials.create({ publicKey: creationOptions(start.publicKey) })
  const { data } = await api.post(`/passkey-links/${token}`, { ceremony: start.ceremony, credential: attestationJSON(cred) })
  return data
}

// 本人確認が要るか（ログインから 10 分を過ぎている）。要るなら方法（"passkey" / "login"）を返す。
// サーバーの App\Services\RecentAuth が 403 reauth_required で知らせる。
export function reauthMethod(e) {
  const d = e?.response?.status === 403 ? e.response.data : null
  return d?.reauth_required ? (d.method || "passkey") : null
}

// ログイン中の本人のパスキーで本人確認する。成功すると、このログイン状態で 10 分間は追加・削除ができる。
// ボタンのタップから呼ぶこと（iPhone の Safari は、タップ1回で認証の画面を2回は出せないことがある）。
export async function reauthenticate() {
  const { data: start } = await api.post("/auth/reauth/options")
  const cred = await navigator.credentials.get({ publicKey: requestOptions(start.publicKey) })
  await api.post("/auth/reauth", { ceremony: start.ceremony, credential: assertionJSON(cred) })
}

// 端末に同じアカウントのパスキーが既にある（excludeCredentials に当たった）。
export function alreadyOnDevice(e) {
  return e?.name === "InvalidStateError"
}
