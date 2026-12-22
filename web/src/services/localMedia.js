/*
 * ミーティングで使う、手元のマイクとカメラ（§32）。
 *
 * 待合（入る前のプレビュー）と部屋の両方が、同じ 1 つを使い回す。入るときに取り直すと、
 * 許可の確認がもう一度出たり、プレビューで選んだ機器や背景が部屋で元に戻ったりするため。
 *
 * 外へ出すのは「いま相手へ送るトラック」の 2 本だけ（micOut・camOut）。
 * 差し替わるたびに onTracks を呼ぶので、部屋の側はそれを CallSession へ渡すだけでよい。
 *
 *   マイク … 取ったトラック（micRaw）は手元の音量を測るのに使い、送るのはその写し（micOut）。
 *             ミュートは写しの enabled を切るだけ。こうすると「ミュートのまま話している」に気づける
 *             （元のトラックまで切ると、音量が測れなくなる）。
 *   カメラ … 切るときはトラックを止めて機器を放す（カメラのランプが消える）。入れるときに取り直す。
 *             背景のぼかし・画像は VideoEffects が canvas で作るので、そのときは canvas のトラックを送る。
 *
 * 映像も音も、この端末とつながった相手のブラウザにしか出ない（サーバーへは送らない）。
 */
import { VideoEffects, effectsSupported, EFFECT_NONE } from './videoEffects'

const AUDIO_BASE = { echoCancellation: true, noiseSuppression: true, autoGainControl: true }
const VIDEO_BASE = { width: { ideal: 1280 }, height: { ideal: 720 } }

/** getUserMedia の失敗を、画面に出す 4 つの理由にまとめる。 */
function reasonOf(error) {
  const name = error?.name || ''
  if (name === 'NotAllowedError' || name === 'SecurityError') return 'denied'
  if (name === 'NotFoundError' || name === 'OverconstrainedError' || name === 'DevicesNotFoundError') return 'notfound'
  if (name === 'NotReadableError' || name === 'AbortError' || name === 'TrackStartError') return 'busy'
  return 'failed'
}

export class LocalMedia {
  constructor({ onTracks, onState } = {}) {
    this.onTracks = onTracks
    this.onState = onState

    this.micRaw = null
    this.micOut = null
    this.camRaw = null
    this.camOut = null

    this.micOn = false
    this.camOn = false
    this.micError = null
    this.camError = null

    this.micId = null
    this.camId = null

    this.effect = EFFECT_NONE
    this.blurPx = 12
    this.backgroundImage = null
    this.effects = null
    this.effectError = false

    this.busy = false
    this.stopped = false
  }

  get effectsAvailable() {
    return effectsSupported()
  }

  /** 画面に出す状態（リアクティブな写しを作る側が、これを受け取る）。 */
  snapshot() {
    return {
      micOn: this.micOn,
      camOn: this.camOn,
      hasMic: !!this.micRaw,
      hasCam: !!this.camRaw,
      micError: this.micError,
      camError: this.camError,
      micId: this.micRaw?.getSettings?.().deviceId || this.micId,
      camId: this.camRaw?.getSettings?.().deviceId || this.camId,
      effect: this.effect,
      blurPx: this.blurPx,
      effectError: this.effectError,
    }
  }

  emit(tracksChanged = false) {
    if (this.stopped) return
    if (tracksChanged) this.onTracks?.({ audio: this.micOut, video: this.camOut })
    this.onState?.(this.snapshot())
  }

  // ---------------------------------------------------------------- 起動

  /**
   * マイクとカメラを取る。両方ほしいときは 1 回で頼む（許可の確認が 1 回で済む）。
   * 片方が無い・断られたときは、もう片方だけで続ける。
   */
  async init({ mic = true, cam = true, micId = null, camId = null, effect = EFFECT_NONE, blurPx = 12 } = {}) {
    this.micId = micId
    this.camId = camId
    this.blurPx = blurPx

    let stream = null
    if (mic && cam) {
      try {
        stream = await navigator.mediaDevices.getUserMedia({
          audio: this.audioConstraints(),
          video: this.videoConstraints(),
        })
      } catch {
        // どちらが原因か分からないので、下で 1 つずつ取り直す。
        stream = null
      }
    }

    if (stream) {
      this.adoptMic(stream.getAudioTracks()[0] || null)
      this.adoptCam(stream.getVideoTracks()[0] || null)
    } else {
      if (mic) await this.acquireMic()
      if (cam) await this.acquireCam()
    }
    if (this.stopped) { this.release(); return }

    this.micOn = !!this.micRaw && mic
    if (this.micOut) this.micOut.enabled = this.micOn
    this.camOn = !!this.camRaw

    if (effect !== EFFECT_NONE && this.camRaw && this.effectsAvailable) {
      this.effect = effect
      await this.rebuildVideo()
    }

    this.emit(true)
  }

  audioConstraints() {
    return this.micId ? { ...AUDIO_BASE, deviceId: { exact: this.micId } } : { ...AUDIO_BASE }
  }

  videoConstraints() {
    return this.camId ? { ...VIDEO_BASE, deviceId: { exact: this.camId } } : { ...VIDEO_BASE }
  }

  adoptMic(track) {
    this.dropMic()
    if (!track) return
    this.micRaw = track
    this.micOut = track.clone()
    this.micOut.enabled = this.micOn
    this.micError = null
    // 機器を抜かれたとき。黙って無音になるより、ミュートの表示に変える。
    track.addEventListener('ended', () => {
      if (this.micRaw !== track) return
      this.dropMic()
      this.micOn = false
      this.micError = 'notfound'
      this.emit(true)
    })
  }

  adoptCam(track) {
    this.dropCam()
    if (!track) return
    this.camRaw = track
    this.camOut = track
    this.camError = null
    track.addEventListener('ended', () => {
      if (this.camRaw !== track) return
      this.dropCam()
      this.camOn = false
      this.camError = 'notfound'
      this.emit(true)
    })
  }

  dropMic() {
    this.micRaw?.stop()
    this.micOut?.stop()
    this.micRaw = null
    this.micOut = null
  }

  dropCam() {
    if (this.effects) { this.effects.stop(); this.effects = null }
    const raw = this.camRaw
    this.camRaw = null
    this.camOut = null
    raw?.stop()
  }

  async acquireMic() {
    try {
      const stream = await this.getMedia({ audio: this.audioConstraints() }, () => { this.micId = null; return { audio: this.audioConstraints() } })
      this.adoptMic(stream.getAudioTracks()[0] || null)
      return !!this.micRaw
    } catch (e) {
      this.micError = reasonOf(e)
      return false
    }
  }

  async acquireCam() {
    try {
      const stream = await this.getMedia({ video: this.videoConstraints() }, () => { this.camId = null; return { video: this.videoConstraints() } })
      this.adoptCam(stream.getVideoTracks()[0] || null)
      return !!this.camRaw
    } catch (e) {
      this.camError = reasonOf(e)
      return false
    }
  }

  /** 覚えていた機器がもう無いとき（別の端末・抜いた）は、既定の機器で 1 回だけやり直す。 */
  async getMedia(constraints, withoutDevice) {
    try {
      return await navigator.mediaDevices.getUserMedia(constraints)
    } catch (e) {
      if (e?.name !== 'OverconstrainedError' && e?.name !== 'NotFoundError') throw e
      return await navigator.mediaDevices.getUserMedia(withoutDevice())
    }
  }

  // ------------------------------------------------------------ 入／切

  /** ミュートの入切。マイクをまだ取っていなければ、ここで許可を求める。 */
  async setMicOn(on) {
    if (on && !this.micRaw) {
      if (this.busy) return this.micOn
      this.busy = true
      let got = false
      try { got = await this.acquireMic() } finally { this.busy = false }
      if (this.stopped) { this.release(); return false }
      this.micOn = got
      if (this.micOut) this.micOut.enabled = got
      this.emit(true)
      return this.micOn
    }

    this.micOn = !!on && !!this.micRaw
    if (this.micOut) this.micOut.enabled = this.micOn
    this.emit(false)
    return this.micOn
  }

  /** カメラの入切。切るときは機器を放し、入れるときに取り直す。 */
  async setCamOn(on) {
    if (this.busy) return this.camOn
    this.busy = true
    try {
      if (!on) {
        this.dropCam()
        this.camOn = false
      } else if (!this.camRaw) {
        const got = await this.acquireCam()
        if (this.stopped) { this.release(); return false }
        this.camOn = got
        if (got) await this.rebuildVideo()
      }
    } finally {
      this.busy = false
    }
    this.emit(true)
    return this.camOn
  }

  // ---------------------------------------------------------- 機器の切替

  async selectMic(deviceId) {
    if (this.busy) return
    this.busy = true
    const wasOn = this.micOn
    try {
      this.micId = deviceId || null
      // 先に放してから取る。同じ機器を 2 重に開けないブラウザ・機器があるため。
      this.dropMic()
      await this.acquireMic()
      if (this.stopped) { this.release(); return }
      this.micOn = wasOn && !!this.micRaw
      if (this.micOut) this.micOut.enabled = this.micOn
    } finally {
      this.busy = false
    }
    this.emit(true)
  }

  async selectCam(deviceId) {
    if (this.busy) return
    this.busy = true
    try {
      this.camId = deviceId || null
      if (this.camOn || this.camRaw) {
        this.dropCam()
        const got = await this.acquireCam()
        if (this.stopped) { this.release(); return }
        this.camOn = got
        if (got) await this.rebuildVideo()
      }
    } finally {
      this.busy = false
    }
    this.emit(true)
  }

  /** スマホの「カメラの切り替え」（前面 ⇄ 背面）。 */
  async flipCamera() {
    const facing = this.camRaw?.getSettings?.().facingMode === 'environment' ? 'user' : 'environment'
    if (this.busy) return
    this.busy = true
    try {
      this.dropCam()
      try {
        const stream = await navigator.mediaDevices.getUserMedia({ video: { ...VIDEO_BASE, facingMode: { ideal: facing } } })
        this.adoptCam(stream.getVideoTracks()[0] || null)
      } catch (e) {
        this.camError = reasonOf(e)
      }
      if (this.stopped) { this.release(); return }
      this.camOn = !!this.camRaw
      this.camId = this.camRaw?.getSettings?.().deviceId || null
      if (this.camOn) await this.rebuildVideo()
    } finally {
      this.busy = false
    }
    this.emit(true)
  }

  // ------------------------------------------------------------ 背景

  /** 背景（なし・ぼかし・画像）。カメラが切れていても覚えておき、入れたときに効かせる。 */
  async setEffect(effect, { blurPx, backgroundImage } = {}) {
    if (typeof blurPx === 'number') this.blurPx = blurPx
    if (backgroundImage !== undefined) this.backgroundImage = backgroundImage

    const changed = effect !== this.effect
    this.effect = this.effectsAvailable ? effect : EFFECT_NONE
    if (changed) this.effectError = false

    const needsPipeline = this.effect !== EFFECT_NONE
    if (this.camRaw && needsPipeline !== !!this.effects) {
      await this.rebuildVideo()
      this.emit(true)
      return
    }

    this.effects?.setEffect(this.effect, { blurPx: this.blurPx, backgroundImage: this.backgroundImage })
    this.emit(false)
  }

  /** 今のカメラと今の背景の設定から、送る映像（camOut）を作り直す。 */
  async rebuildVideo() {
    if (this.effects) { await this.effects.stop(); this.effects = null }
    if (!this.camRaw) { this.camOut = null; return }

    if (this.effect === EFFECT_NONE) {
      this.camOut = this.camRaw
      return
    }

    const effects = new VideoEffects()
    effects.onError = () => { this.effectError = true; this.emit(false) }
    try {
      const track = await effects.start(this.camRaw)
      effects.setEffect(this.effect, { blurPx: this.blurPx, backgroundImage: this.backgroundImage })
      this.effects = effects
      this.camOut = track
    } catch {
      // この端末では背景を作れない。素のカメラで続ける。
      this.effectError = true
      this.effect = EFFECT_NONE
      this.camOut = this.camRaw
    }
  }

  // ------------------------------------------------------------------ 終了

  release() {
    this.dropMic()
    this.dropCam()
  }

  stop() {
    this.stopped = true
    this.release()
    this.micOn = false
    this.camOn = false
  }
}

/**
 * つながっているマイク・カメラ・スピーカーの一覧。
 * 名前（label）は、マイクかカメラを 1 度でも許可した後でないとブラウザが教えてくれない。
 */
export async function listDevices() {
  const empty = { mics: [], cams: [], speakers: [] }
  if (!navigator.mediaDevices?.enumerateDevices) return empty
  try {
    const all = await navigator.mediaDevices.enumerateDevices()
    const pick = (kind) => all
      .filter((d) => d.kind === kind && d.deviceId)
      .map((d, i) => ({ id: d.deviceId, label: d.label || '', index: i + 1 }))
    return { mics: pick('audioinput'), cams: pick('videoinput'), speakers: pick('audiooutput') }
  } catch {
    return empty
  }
}

/** スピーカーを選べるブラウザか（Chrome・Edge・新しい Firefox。Safari は端末の設定に従う）。 */
export function speakerSelectable() {
  return typeof HTMLMediaElement !== 'undefined' && 'setSinkId' in HTMLMediaElement.prototype
}
