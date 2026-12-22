/*
 * ミーティングの録画（§32）。この端末の中だけで作り、この端末にだけ保存する。
 *
 * サーバーへは 1 バイトも送らない（Dreamhost の共有ホスティングに動画を置く場所も、
 * 置く理由も無い）。出来上がるのは、録画した本人のブラウザの「ダウンロード」の 1 ファイル。
 *
 * しくみ:
 *   映像 … 見えない canvas（1280×720）に、参加者の映像と共有画面を自分で並べて描き、
 *           それを captureStream で動画にする。ブラウザに「画面を録画する」許可を
 *           求めずに済み、ほかのタブや通知が写り込まない。
 *   音   … 自分のマイク（ミュート中は無音）と相手全員の音を、WebAudio で 1 本に混ぜる。
 *   形式 … MP4（H.264＋AAC）を作れるブラウザは MP4。作れなければ WebM。
 *
 * 録画していることは、始めた瞬間に全員の画面に出す（CallSession.setRecording）。
 * 黙って録ることはできない作りにしてある。
 */

const WIDTH = 1280
const HEIGHT = 720
const FPS = 12

// 最長 90 分。動画は終わるまでブラウザが抱えるので、際限なく録らせない。
export const MAX_RECORDING_MS = 90 * 60 * 1000

const INK = '#0c1a2b'
const TILE = '#16283e'
const GOLD = '#c8a46b'

const MIME_CANDIDATES = [
  'video/mp4;codecs="avc1.42E01F,mp4a.40.2"',
  'video/webm;codecs=vp9,opus',
  'video/webm;codecs=vp8,opus',
  'video/webm',
  'video/mp4',
]

export function recordingSupported() {
  return typeof MediaRecorder !== 'undefined'
    && typeof HTMLCanvasElement !== 'undefined'
    && 'captureStream' in HTMLCanvasElement.prototype
    && !!pickMime()
}

function pickMime() {
  if (typeof MediaRecorder === 'undefined') return ''
  return MIME_CANDIDATES.find((m) => {
    try { return MediaRecorder.isTypeSupported(m) } catch { return false }
  }) || ''
}

/**
 * 描く間隔を刻む時計。タブが裏に回ると、ページ側のタイマーは 1 秒に 1 回まで
 * 間引かれて録画が紙芝居になる。Worker のタイマーは間引かれないので、そちらで刻む。
 */
function createTicker(intervalMs, onTick) {
  try {
    const source = `let t=null;onmessage=(e)=>{clearInterval(t);if(e.data>0)t=setInterval(()=>postMessage(0),e.data)}`
    const url = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }))
    const worker = new Worker(url)
    worker.onmessage = onTick
    worker.postMessage(intervalMs)
    return () => { worker.terminate(); URL.revokeObjectURL(url) }
  } catch {
    const timer = setInterval(onTick, intervalMs)
    return () => clearInterval(timer)
  }
}

export class MeetingRecorder {
  /**
   * getScene() は、描く 1 コマの中身を返す:
   *   { main: { stream, name, contain } | null,
   *     tiles: [{ key, stream, name, cam, mic, speaking }] }
   * main があれば大きく映し（共有画面・話している人）、tiles は右に縦に並べる。無ければ tiles を格子に並べる。
   */
  constructor({ context, getScene, onStop }) {
    this.context = context
    this.getScene = getScene
    this.onStop = onStop

    this.canvas = document.createElement('canvas')
    this.canvas.width = WIDTH
    this.canvas.height = HEIGHT
    this.ctx = this.canvas.getContext('2d', { alpha: false })

    this.videos = new Map()
    this.audioSources = new Map()
    this.chunks = []
    this.recorder = null
    this.stopTicker = null
    this.startedAt = 0
    this.limitTimer = null
  }

  get elapsedMs() {
    return this.startedAt ? Date.now() - this.startedAt : 0
  }

  start() {
    const mimeType = pickMime()
    if (!mimeType) throw new Error('unsupported')
    this.mimeType = mimeType

    this.mix = this.context.createMediaStreamDestination()
    this.draw()

    const video = this.canvas.captureStream(FPS)
    this.outputStream = new MediaStream([...video.getVideoTracks(), ...this.mix.stream.getAudioTracks()])

    this.recorder = new MediaRecorder(this.outputStream, {
      mimeType,
      videoBitsPerSecond: 1_500_000,
      audioBitsPerSecond: 96_000,
    })
    this.recorder.ondataavailable = (e) => { if (e.data?.size) this.chunks.push(e.data) }
    this.recorder.onstop = () => this.finish()
    this.recorder.onerror = () => this.stop()
    this.recorder.start(1000)

    this.startedAt = Date.now()
    this.stopTicker = createTicker(Math.round(1000 / FPS), () => this.draw())
    this.limitTimer = setTimeout(() => this.stop('limit'), MAX_RECORDING_MS)
  }

  /** 録る音をそろえる。tracks は { key: MediaStreamTrack }（自分のマイクと、相手全員の音）。 */
  syncAudio(tracks) {
    if (!this.mix) return

    for (const [key, entry] of this.audioSources) {
      const track = tracks[key]
      if (!track || track.id !== entry.trackId || track.readyState !== 'live') {
        try { entry.source.disconnect() } catch { /* もう切れている */ }
        this.audioSources.delete(key)
      }
    }

    for (const [key, track] of Object.entries(tracks)) {
      if (!track || track.readyState !== 'live' || this.audioSources.has(key)) continue
      try {
        const source = this.context.createMediaStreamSource(new MediaStream([track]))
        source.connect(this.mix)
        this.audioSources.set(key, { trackId: track.id, source })
      } catch { /* この 1 本が混ざらなくても、録画は続ける */ }
    }
  }

  // ---------------------------------------------------------------- 描画

  videoFor(key, stream) {
    let entry = this.videos.get(key)
    if (entry && entry.stream !== stream) {
      entry.el.srcObject = null
      this.videos.delete(key)
      entry = null
    }
    if (!entry && stream) {
      const el = document.createElement('video')
      el.muted = true
      el.playsInline = true
      el.srcObject = stream
      el.play().catch(() => {})
      entry = { el, stream }
      this.videos.set(key, entry)
    }
    return entry?.el || null
  }

  draw() {
    const ctx = this.ctx
    let scene
    try { scene = this.getScene() } catch { return }
    const tiles = scene?.tiles || []
    const main = scene?.main || null

    const used = new Set()
    ctx.fillStyle = INK
    ctx.fillRect(0, 0, WIDTH, HEIGHT)

    if (main) {
      const strip = tiles.length ? 232 : 0
      const area = { x: 12, y: 12, w: WIDTH - 24 - strip, h: HEIGHT - 24 }
      used.add('main')
      this.drawTile(ctx, area, { ...main, key: 'main', cam: true }, this.videoFor('main', main.stream))

      const gap = 10
      const h = Math.min(124, (HEIGHT - 24 - gap * (tiles.length - 1)) / Math.max(1, tiles.length))
      tiles.forEach((tile, i) => {
        used.add(tile.key)
        this.drawTile(ctx, { x: WIDTH - strip, y: 12 + i * (h + gap), w: strip - 12, h }, tile, this.videoFor(tile.key, tile.cam ? tile.stream : null))
      })
    } else {
      const n = tiles.length
      const cols = n <= 1 ? 1 : n <= 4 ? 2 : 3
      const rows = Math.ceil(n / cols) || 1
      const gap = 12
      const w = (WIDTH - gap * (cols + 1)) / cols
      const h = (HEIGHT - gap * (rows + 1)) / rows
      tiles.forEach((tile, i) => {
        used.add(tile.key)
        const col = i % cols
        const row = Math.floor(i / cols)
        // 最後の段が埋まらないときは、中央に寄せる。
        const inRow = row === rows - 1 ? n - cols * (rows - 1) : cols
        const offset = ((cols - inRow) * (w + gap)) / 2
        this.drawTile(ctx, { x: gap + offset + col * (w + gap), y: gap + row * (h + gap), w, h }, tile, this.videoFor(tile.key, tile.cam ? tile.stream : null))
      })
    }

    // もういない人の <video> を放す。
    for (const [key, entry] of this.videos) {
      if (!used.has(key)) { entry.el.srcObject = null; this.videos.delete(key) }
    }
  }

  drawTile(ctx, rect, tile, video) {
    const { x, y, w, h } = rect
    ctx.save()
    this.roundRect(ctx, x, y, w, h, 14)
    ctx.clip()
    ctx.fillStyle = tile.contain ? '#000000' : TILE
    ctx.fillRect(x, y, w, h)

    const ready = video && video.readyState >= 2 && video.videoWidth > 0
    if (ready) {
      const vw = video.videoWidth
      const vh = video.videoHeight
      // 人は枠いっぱいに（端を切る）、共有画面は全体が入るように（端を切らない）。
      const scale = tile.contain ? Math.min(w / vw, h / vh) : Math.max(w / vw, h / vh)
      const dw = vw * scale
      const dh = vh * scale
      try { ctx.drawImage(video, x + (w - dw) / 2, y + (h - dh) / 2, dw, dh) } catch { /* 1 コマ落ちても次で描ける */ }
    } else {
      const r = Math.min(w, h) * 0.2
      ctx.fillStyle = 'rgba(255,255,255,0.1)'
      ctx.beginPath()
      ctx.arc(x + w / 2, y + h / 2, r, 0, Math.PI * 2)
      ctx.fill()
      ctx.fillStyle = 'rgba(255,255,255,0.75)'
      ctx.font = `600 ${Math.round(r)}px "Noto Sans JP", sans-serif`
      ctx.textAlign = 'center'
      ctx.textBaseline = 'middle'
      ctx.fillText(String(tile.name || '?').trim().charAt(0).toUpperCase(), x + w / 2, y + h / 2 + 2)
    }
    ctx.restore()

    if (tile.speaking) {
      ctx.save()
      ctx.strokeStyle = GOLD
      ctx.lineWidth = 4
      this.roundRect(ctx, x + 2, y + 2, w - 4, h - 4, 12)
      ctx.stroke()
      ctx.restore()
    }

    const label = (tile.mic === false ? '🔇 ' : '') + String(tile.name || '')
    if (label.trim()) {
      ctx.save()
      const size = h < 160 ? 13 : 16
      ctx.font = `500 ${size}px "Noto Sans JP", sans-serif`
      ctx.textAlign = 'left'
      ctx.textBaseline = 'middle'
      const text = this.fit(ctx, label, w - 36)
      const tw = ctx.measureText(text).width
      ctx.fillStyle = 'rgba(0,0,0,0.6)'
      this.roundRect(ctx, x + 8, y + h - size - 20, tw + 16, size + 12, 6)
      ctx.fill()
      ctx.fillStyle = '#ffffff'
      ctx.fillText(text, x + 16, y + h - size / 2 - 13)
      ctx.restore()
    }
  }

  fit(ctx, text, max) {
    if (ctx.measureText(text).width <= max) return text
    let out = text
    while (out.length > 1 && ctx.measureText(out + '…').width > max) out = out.slice(0, -1)
    return out + '…'
  }

  roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath()
    ctx.moveTo(x + r, y)
    ctx.arcTo(x + w, y, x + w, y + h, r)
    ctx.arcTo(x + w, y + h, x, y + h, r)
    ctx.arcTo(x, y + h, x, y, r)
    ctx.arcTo(x, y, x + w, y, r)
    ctx.closePath()
  }

  // ------------------------------------------------------------------ 終了

  /** 止める。動画は onStop に渡る（{ url, fileName, size, durationMs, reason }）。 */
  stop(reason = 'user') {
    if (!this.recorder || this.recorder.state === 'inactive') return
    this.stopReason = reason
    this.durationMs = this.elapsedMs
    clearTimeout(this.limitTimer)
    try { this.recorder.stop() } catch { this.finish() }
  }

  finish() {
    if (this.finished) return
    this.finished = true

    this.stopTicker?.()
    clearTimeout(this.limitTimer)
    for (const { source } of this.audioSources.values()) {
      try { source.disconnect() } catch { /* もう切れている */ }
    }
    this.audioSources.clear()
    for (const entry of this.videos.values()) entry.el.srcObject = null
    this.videos.clear()
    this.outputStream?.getTracks().forEach((t) => t.stop())

    const type = this.mimeType.split(';')[0]
    const blob = new Blob(this.chunks, { type })
    this.chunks = []

    const d = new Date(this.startedAt || Date.now())
    const pad = (n) => String(n).padStart(2, '0')
    const stamp = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}-${pad(d.getHours())}${pad(d.getMinutes())}`

    this.onStop?.({
      url: blob.size ? URL.createObjectURL(blob) : null,
      fileName: `lounge-meeting-${stamp}.${type === 'video/mp4' ? 'mp4' : 'webm'}`,
      size: blob.size,
      durationMs: this.durationMs ?? this.elapsedMs,
      reason: this.stopReason || 'user',
    })
  }
}
