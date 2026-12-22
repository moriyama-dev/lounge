/*
 * 声の大きさを測る（§32）。
 *
 * 使い道は 3 つ: 話している人の枠を光らせる・「スピーカー」表示で話している人を大きく映す・
 * 自分がミュートのまま話しているときに気づかせる。
 *
 * 測るだけで、どこへも送らず、録音もしない。音を鳴らすのは <audio>（MeetingAudio.vue）の役目で、
 * ここの測定器はスピーカーにはつながない。
 *
 * AudioContext は、利用者の操作（「参加する」を押す）の中で作ること。
 * 操作の外で作ると、ブラウザの自動再生の制限で止まったままになる。
 */

const INTERVAL_MS = 120

export class AudioLevels {
  constructor({ onLevels } = {}) {
    this.onLevels = onLevels
    this.context = null
    this.sources = new Map()
    this.timer = null
    this.buffer = null
  }

  ensureContext() {
    if (!this.context) {
      const Ctor = window.AudioContext || window.webkitAudioContext
      if (!Ctor) return null
      try { this.context = new Ctor() } catch { return null }
    }
    if (this.context.state === 'suspended') this.context.resume().catch(() => {})
    return this.context
  }

  /**
   * 測る相手をそろえる。entries は { key: MediaStreamTrack | null }。
   * 同じキーでもトラックが替わっていれば（マイクの切り替え・相手の入り直し）、つなぎ直す。
   */
  sync(entries) {
    const context = this.ensureContext()
    if (!context) return

    for (const [key, entry] of this.sources) {
      const track = entries[key]
      if (!track || track.id !== entry.trackId || track.readyState !== 'live') {
        try { entry.source.disconnect() } catch { /* もう切れている */ }
        this.sources.delete(key)
      }
    }

    for (const [key, track] of Object.entries(entries)) {
      if (!track || track.readyState !== 'live' || this.sources.has(key)) continue
      try {
        const source = context.createMediaStreamSource(new MediaStream([track]))
        const analyser = context.createAnalyser()
        analyser.fftSize = 512
        analyser.smoothingTimeConstant = 0.3
        source.connect(analyser)
        this.sources.set(key, { trackId: track.id, source, analyser })
      } catch {
        // この相手だけ測れなくても、ミーティングは続けられる。
      }
    }

    if (this.sources.size && !this.timer) this.timer = setInterval(() => this.measure(), INTERVAL_MS)
    if (!this.sources.size && this.timer) { clearInterval(this.timer); this.timer = null }
  }

  measure() {
    const levels = {}
    for (const [key, { analyser }] of this.sources) {
      if (!this.buffer || this.buffer.length !== analyser.fftSize) this.buffer = new Uint8Array(analyser.fftSize)
      analyser.getByteTimeDomainData(this.buffer)
      let sum = 0
      for (let i = 0; i < this.buffer.length; i++) {
        const v = (this.buffer[i] - 128) / 128
        sum += v * v
      }
      // 0〜1。話し声はおおよそ 0.02〜0.3 に収まる。
      levels[key] = Math.sqrt(sum / this.buffer.length)
    }
    this.onLevels?.(levels)
  }

  /** スピーカーの確認音（設定の「スピーカーをテスト」）。音声ファイルを同梱しないので、その場で作る。 */
  async testTone(sinkId = null) {
    const context = this.ensureContext()
    if (!context) return
    const destination = context.createMediaStreamDestination()
    const now = context.currentTime
    for (const [index, frequency] of [523.25, 659.25, 783.99].entries()) {
      const osc = context.createOscillator()
      const gain = context.createGain()
      osc.type = 'sine'
      osc.frequency.value = frequency
      gain.gain.setValueAtTime(0.0001, now + index * 0.22)
      gain.gain.exponentialRampToValueAtTime(0.2, now + index * 0.22 + 0.03)
      gain.gain.exponentialRampToValueAtTime(0.0001, now + index * 0.22 + 0.2)
      osc.connect(gain).connect(destination)
      osc.start(now + index * 0.22)
      osc.stop(now + index * 0.22 + 0.22)
    }
    // 選んだスピーカーから鳴らすために、<audio> を通す（AudioContext は出力先を選べないブラウザがある）。
    const audio = new Audio()
    audio.srcObject = destination.stream
    try {
      if (sinkId && audio.setSinkId) await audio.setSinkId(sinkId)
      await audio.play()
    } catch { /* 鳴らせない環境は、何もしない */ }
    setTimeout(() => { audio.pause(); audio.srcObject = null }, 1200)
  }

  stop() {
    clearInterval(this.timer)
    this.timer = null
    for (const { source } of this.sources.values()) {
      try { source.disconnect() } catch { /* もう切れている */ }
    }
    this.sources.clear()
    try { this.context?.close() } catch { /* もう閉じている */ }
    this.context = null
  }
}
