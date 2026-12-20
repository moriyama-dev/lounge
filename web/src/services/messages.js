/**
 * メッセージ（§31）の共通の処理。
 * 置き場所（channel）は { kind: 'project' | 'dm', id } で表す。API の場所は channelBase で作る。
 */
import api from '../api'

export function channelKey(ch) {
  return ch ? `${ch.kind}:${ch.id}` : ''
}

export function channelBase(ch) {
  return ch.kind === 'dm' ? `/dm/${ch.id}` : `/projects/${ch.id}`
}

// ---- 書きかけの保存（置き場所ごと・人ごと。この端末の localStorage） ----
// ログアウトで消す（共用のパソコンに書きかけを残さない）。「この顧客として見る」の間は使わない。
const DRAFT_PREFIX = 'lounge_draft:'

function draftKey(userId, key) {
  return `${DRAFT_PREFIX}${userId}:${key}`
}

export function loadDraft(userId, key) {
  if (!userId || !key) return ''
  try { return localStorage.getItem(draftKey(userId, key)) || '' } catch { return '' }
}

export function saveDraft(userId, key, text) {
  if (!userId || !key) return
  try {
    if (text && text.trim()) localStorage.setItem(draftKey(userId, key), text)
    else localStorage.removeItem(draftKey(userId, key))
  } catch {}
}

export function clearAllDrafts() {
  try {
    Object.keys(localStorage).filter((k) => k.startsWith(DRAFT_PREFIX)).forEach((k) => localStorage.removeItem(k))
  } catch {}
}

// ---- 添付ファイル ----
// 画像・PDF は Authorization が要るので、<img src> では直接読めない。blob にして、この画面の中だけで見せる。
const blobCache = new Map()

export async function attachmentUrl(id) {
  if (blobCache.has(id)) return blobCache.get(id)
  const p = api.get(`/attachments/${id}`, { responseType: 'blob' }).then((res) => URL.createObjectURL(res.data))
  blobCache.set(id, p)
  try {
    return await p
  } catch (e) {
    blobCache.delete(id)
    throw e
  }
}

export function forgetAttachmentUrls() {
  for (const p of blobCache.values()) p.then((u) => URL.revokeObjectURL(u)).catch(() => {})
  blobCache.clear()
}

/** PDF などを開く。新しいタブを先に開いておく（あとから開くとポップアップとして止められるため）。開けなければ保存する。 */
export async function openAttachment(att) {
  const win = window.open('', '_blank')
  try {
    const url = await attachmentUrl(att.id)
    if (win) {
      win.location.href = url
    } else {
      const a = document.createElement('a')
      a.href = url
      a.download = att.filename
      document.body.appendChild(a)
      a.click()
      a.remove()
    }
  } catch {
    win?.close()
    throw new Error('open failed')
  }
}

export const DEFAULT_LIMITS = {
  max_file_kb: 10240,
  max_files: 5,
  accept: ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'],
  edit_window_hours: 24,
  reactions: { thumbsup: '👍', check: '✅', eyes: '👀' },
}

/** 送る前の確認。だめなら辞書のキーと値を返す（サーバーでも同じことを確かめる）。 */
export function checkFiles(files, limits = DEFAULT_LIMITS) {
  if (files.length > limits.max_files) return { key: 'messages.tooManyFiles', params: { max: limits.max_files } }
  for (const f of files) {
    if (!limits.accept.includes(f.type)) return { key: 'messages.badFileType', params: { name: f.name } }
    if (f.size > limits.max_file_kb * 1024) {
      return { key: 'messages.fileTooBig', params: { name: f.name, max: Math.round(limits.max_file_kb / 1024) } }
    }
  }
  return null
}

export function formatSize(bytes) {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

/** Enter で送るか。指で打つ端末（スマホ・タブレット）では Enter は改行にする。 */
export function enterSends() {
  try { return !window.matchMedia('(pointer: coarse)').matches } catch { return true }
}
