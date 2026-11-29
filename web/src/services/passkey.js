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

// ログイン。成功したらサーバーの応答（token と user）を返す。ボタンのタップから呼ぶこと。
export async function signInWithPasskey() {
  const { data: start } = await api.post("/auth/passkey/options")
  const cred = await navigator.credentials.get({ publicKey: requestOptions(start.publicKey) })
  const { data } = await api.post("/auth/passkey", { ceremony: start.ceremony, credential: assertionJSON(cred) })
  return data
}

// ログイン中の本人の端末にパスキーを追加する。ボタンのタップから呼ぶこと。
export async function registerPasskey() {
  const { data: start } = await api.post("/passkeys/options")
  const cred = await navigator.credentials.create({ publicKey: creationOptions(start.publicKey) })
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

// 端末に同じアカウントのパスキーが既にある（excludeCredentials に当たった）。
export function alreadyOnDevice(e) {
  return e?.name === "InvalidStateError"
}
