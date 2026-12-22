/*
 * ミーティング（ビデオ通話）の中身。
 *
 * 構成:
 *   - 映像/音声/画面共有/チャット/ファイルは全てブラウザ間の P2P（WebRTC）。
 *     サーバーは中身を一切見ないし、中継もしない。
 *   - 接続を成立させるための SDP と ICE 候補のやり取り（シグナリング）だけを
 *     Laravel 経由の HTTP ポーリングで行う。WebSocket を使っていないのは、移行先の
 *     Dreamhost 共有ホスティングが常駐プロセスを持てないため。やり取りは接続確立の
 *     数秒間に集中し、その後はほぼ空振りのポーリングになるので実用上これで足りる。
 *   - 4 人までの想定なのでフルメッシュ（各自が相手全員と 1 本ずつ張る）。SFU は要らない。
 *
 * 部屋の場所は /calls/{call}/…（§32）。置き場所がプロジェクトでも「なんでも相談」でも同じ。
 *
 * 手元のマイクとカメラは、この中では持たない（services/localMedia.js が持つ）。
 * ここは「いま送るトラック」を受け取って、相手全員へ流すだけ（setAudioTrack / setVideoTrack）。
 */
import api, { activeToken } from '../api'

// シグナルの送信はまとめる。ICE 候補は接続直前に十数個まとめて出るので、
// 1 件ずつ POST すると無駄なリクエストが並ぶ。
const SIGNAL_FLUSH_MS = 120

// ファイル送信のチャンクサイズ。SCTP の実用上の上限に対して十分小さい値。
const FILE_CHUNK_SIZE = 16 * 1024

// 送信バッファがこれを超えたら、掃けるまで送信を止める（メモリを食い潰さないため）。
const DC_BUFFER_HIGH = 1 * 1024 * 1024
const DC_BUFFER_LOW = 256 * 1024

/*
 * 受信ファイルの上限。
 *
 * 受け取った塊はメモリ上の配列に積んでから Blob にするので、上限が無いと
 * 相手が延々と送りつけるだけでこちら側のタブを落とせる。相手は P2P で
 * 直接つながっている「顧客」だが、通話相手を無条件に信頼する理由は無い。
 */
const MAX_INCOMING_FILE = 64 * 1024 * 1024

// heartbeat がサーバーエラーを返し続けるときに諦める回数。
// 再試行し続けると、原因が「応答が大きすぎる」場合に永久に直らない。
const MAX_CONSECUTIVE_POLL_ERRORS = 3

/*
 * 相手から届く「反応」と「ホストの操作」は、この一覧にあるものだけを受け付ける。
 * データチャネルの中身は相手の言いなりなので、知らない値は画面に出さず、実行もしない。
 */
export const REACTIONS = ['👏', '👍', '❤️', '😂', '😮', '🎉']
export const HOST_ACTIONS = ['mute', 'ask-unmute', 'stop-video', 'lower-hand', 'allow-rec', 'deny-rec']

/**
 * 相手が付けたファイル名を表示・保存に使える形に均す。
 *
 * 名前は完全に相手の言いなりなので、制御文字と Unicode の書字方向反転
 * （U+202A-202E / U+2066-2069）を落とす。これを残すと `見積書<RLO>fdp.exe` が
 * 画面上は `見積書exe.pdf` に見え、実行ファイルを PDF と誤認させられる。
 * パス区切りは <a download> 側が処理するので、ここでは触らない。
 */
function safeFileName(raw) {
  const name = String(raw ?? 'file')
    // eslint-disable-next-line no-control-regex
    .replace(/[\u0000-\u001f\u007f-\u009f\u202a-\u202e\u2066-\u2069]/g, '')
    .trim()

  return (name || 'file').slice(0, 120)
}

/**
 * SDP は、最後の行も改行で終わっていないと Chrome が受け付けない（"Invalid SDP line"）。
 * 途中のどこか（サーバーの入力の整形・中継）で末尾の改行が落ちても、つながるようにここで補う。
 * サーバー側でも落とさないようにしてある（AppServiceProvider::keepSignalsUntouched）。二重の備え。
 */
function withFinalNewline(description) {
  const sdp = description?.sdp
  if (typeof sdp !== 'string' || sdp === '' || sdp.endsWith('\n')) return description
  return { ...description, sdp: `${sdp}\r\n` }
}

export class CallSession {
  constructor({ callId, selfId, hostId = null, handlers = {} }) {
    this.callId = callId
    this.selfId = selfId
    // この通話を作った人。「ホストの操作」を受け付ける相手を決めるのに使う（サーバーが教えた値）。
    this.hostId = hostId
    this.handlers = handlers

    this.peers = new Map()
    this.iceConfig = { iceServers: [], iceTransportPolicy: 'all' }

    /*
     * 自分のカメラとマイクを束ねる「名札」。中身は空のままでよい。
     * 相手は届いた映像がカメラか画面共有かを、この id で見分ける（resolveStreams）。
     * トラックを差し替えても id が変わらないように、最初に 1 つだけ作る。
     */
    this.localStream = new MediaStream()
    this.audioTrack = null
    this.videoTrack = null
    this.screenStream = null

    // 相手全員に知らせる自分の状態（手を挙げている・録画している）。
    this.flags = { hand: false, rec: false }

    this.lastSignalId = 0
    this.pollTimer = null
    this.pollIntervalMs = 1000
    this.flushTimer = null
    this.outbox = []

    this.running = false
    this.polling = false
    this.sendingFile = false
    this.fileQueue = []
  }

  // ---------------------------------------------------------------- 起動

  async start({ audioTrack = null, videoTrack = null } = {}) {
    this.audioTrack = audioTrack
    this.videoTrack = videoTrack

    const { data } = await api.get('/calls/ice')
    this.iceConfig = {
      iceServers: data.ice_servers || [],
      iceTransportPolicy: data.ice_transport_policy || 'all',
    }
    this.hasTurn = !!data.has_turn

    const joined = await api.post(this.url('join'))
    this.running = true
    this.applyRoomState(joined.data)

    this.scheduleTick(0)
  }

  url(suffix = '') {
    const base = `/calls/${this.callId}`
    return suffix ? `${base}/${suffix}` : base
  }

  // ------------------------------------------------------- ポーリング本体

  scheduleTick(delay = this.pollIntervalMs) {
    if (!this.running) return
    clearTimeout(this.pollTimer)
    this.pollTimer = setTimeout(() => this.tick(), delay)
  }

  async tick() {
    if (!this.running || this.polling) return
    this.polling = true

    try {
      const { data } = await api.post(this.url('heartbeat'), { after: this.lastSignalId })
      this.applyRoomState(data)
      this.pollErrors = 0
    } catch (e) {
      // 一時的な通信断でセッションを畳まない。相手側から見ると last_seen_at が
      // 古くなるだけで、復帰すれば名簿に戻る。
      if (e.response?.status === 403 || e.response?.status === 404) {
        const wasRunning = this.running
        this.running = false
        // ホストに外されたときは、サーバーが目印（removed）を付けて断ってくる。
        if (wasRunning) this.handlers.onEnded?.(e.response?.data?.removed ? 'kicked' : 'gone')
        return
      }

      /*
       * サーバーエラーが続くときは諦める。
       *
       * 同じ `after` で投げ直すので、原因が「返そうとしている応答が大きすぎる」
       * 類だと永久に直らないまま毎秒叩き続けることになる。止めて知らせた方が
       * 相手にもサーバーにも優しい。
       */
      this.pollErrors = (this.pollErrors || 0) + 1
      if ((e.response?.status ?? 0) >= 500 && this.pollErrors >= MAX_CONSECUTIVE_POLL_ERRORS) {
        this.running = false
        this.handlers.onWarning?.(e, 'poll-failed')
        return
      }

      this.handlers.onWarning?.(e)
    } finally {
      this.polling = false
      this.scheduleTick()
    }
  }

  applyRoomState(data) {
    if (!this.running) return

    if (typeof data.poll_interval_ms === 'number') {
      this.pollIntervalMs = data.poll_interval_ms
    }
    if (typeof data.last_signal_id === 'number') {
      this.lastSignalId = Math.max(this.lastSignalId, data.last_signal_id)
    }

    if (data.call && data.call.status !== 'live') {
      this.running = false
      this.handlers.onEnded?.(data.call.status)
      return
    }
    // 始まった時刻・件名は、サーバーの今の値を画面へ渡す（予定のミーティングは、入った瞬間に始まる）。
    if (data.call) this.handlers.onCall?.(data.call)

    this.syncRoster(data.participants || [])

    for (const signal of data.signals || []) {
      this.enqueueSignal(signal)
    }
  }

  /**
   * 名簿に合わせて接続を張ったり畳んだりする。
   * 「今つながっているべき相手」の唯一の情報源がこれ。
   */
  syncRoster(participants) {
    const live = new Set()

    for (const p of participants) {
      if (p.user_id === this.selfId || !p.is_live) continue
      live.add(p.user_id)
      this.ensurePeer(p.user_id, p.user)
    }

    for (const userId of [...this.peers.keys()]) {
      if (!live.has(userId)) this.dropPeer(userId)
    }

    // 名簿そのもの（まだ入っていない人・断った人・外された人も含む）は、参加者の欄が使う。
    this.handlers.onRoster?.(participants)
    this.emitPeers()
  }

  // ------------------------------------------------------------ ピア管理

  ensurePeer(userId, user) {
    let peer = this.peers.get(userId)

    if (!peer) {
      peer = {
        userId,
        user,
        pc: null,
        dc: null,
        // Perfect negotiation の役割。id の大小で決めるので双方が必ず逆の値になり、
        // 相談なしで一意に決まる。
        polite: this.selfId > userId,
        makingOffer: false,
        ignoreOffer: false,
        connectionState: 'new',
        // 自分のマイクとカメラを、この相手へ送っている口。差し替えはここへ replaceTrack する。
        senders: { audio: null, video: null },
        cameraStream: null,
        screenStream: null,
        remoteIds: { camera: null, screen: null },
        pendingStreams: new Map(),
        remoteState: { mic: true, cam: true, screen: false, hand: false, rec: false },
        incomingFile: null,
        pendingCandidates: [],
        queue: Promise.resolve(),
      }
      this.peers.set(userId, peer)
    } else if (user && !peer.user) {
      peer.user = user
    }

    // 発信は id の小さい方だけが行う。両方が同時に offer を投げると（glare）
    // 復旧に往復が要り、1 秒ポーリングでは体感できるほど遅くなる。
    // 大きい方は相手の offer が届いた時点で接続を作る。
    if (!peer.pc && !peer.polite) this.createConnection(peer)

    return peer
  }

  createConnection(peer) {
    const pc = new RTCPeerConnection(this.iceConfig)
    peer.pc = pc

    /*
     * マイクとカメラの口を作る。
     *
     * いま送るトラックがあれば addTrack で送る。無ければ（カメラを切って入った・許可しなかった）、
     * 発信側だけが「受けるだけ」の口を作っておく。こうしておくと相手の映像と音は最初から届き、
     * 後でカメラを入れたときは addTrack がこの口を使い回す（setOutgoing）。
     * 受ける側は何も作らない。相手の offer に入っている口が、そのまま自分の口になる。
     */
    for (const kind of ['audio', 'video']) {
      const track = kind === 'audio' ? this.audioTrack : this.videoTrack
      if (track) {
        peer.senders[kind] = pc.addTrack(track, this.localStream)
      } else if (!peer.polite) {
        pc.addTransceiver(kind, { direction: 'recvonly' })
      }
    }

    // 画面共有中に後から入ってきた相手にも、その場で画面を流す。
    if (this.screenStream) {
      for (const track of this.screenStream.getTracks()) {
        pc.addTrack(track, this.screenStream)
      }
    }

    if (!peer.polite) {
      // データチャネルは片側だけが作る。両側で作ると 2 本張られる。
      this.setupDataChannel(peer, pc.createDataChannel('lounge', { ordered: true }))
    }
    pc.ondatachannel = (e) => this.setupDataChannel(peer, e.channel)

    pc.onicecandidate = (e) => {
      if (e.candidate) this.queueSignal(peer.userId, 'candidate', e.candidate.toJSON())
    }

    pc.ontrack = (e) => {
      const stream = e.streams[0]
      if (!stream) return
      peer.pendingStreams.set(stream.id, stream)
      this.resolveStreams(peer)
      this.emitPeers()
    }

    pc.onnegotiationneeded = async () => {
      try {
        peer.makingOffer = true
        await pc.setLocalDescription()
        this.queueSignal(peer.userId, 'offer', pc.localDescription.toJSON())
      } catch (e) {
        this.handlers.onWarning?.(e)
      } finally {
        peer.makingOffer = false
      }
    }

    pc.onconnectionstatechange = () => {
      peer.connectionState = pc.connectionState
      if (pc.connectionState === 'failed') {
        // ICE のやり直し。TURN が無い構成では、経路が変わると復帰できることがある。
        try { pc.restartIce() } catch { /* 未対応ブラウザは次の再入室で拾う */ }
      }
      this.emitPeers()
    }

    return pc
  }

  dropPeer(userId) {
    const peer = this.peers.get(userId)
    if (!peer) return
    try { peer.dc?.close() } catch { /* 既に閉じている */ }
    try { peer.pc?.close() } catch { /* 既に閉じている */ }
    this.peers.delete(userId)
  }

  // ------------------------------------------------------------ シグナル

  queueSignal(toUserId, type, payload) {
    this.outbox.push({ to_user_id: toUserId, type, payload })
    if (this.flushTimer) return
    this.flushTimer = setTimeout(() => this.flushSignals(), SIGNAL_FLUSH_MS)
  }

  async flushSignals() {
    this.flushTimer = null
    if (!this.outbox.length || !this.running) return

    const batch = this.outbox.splice(0, 50)
    try {
      await api.post(this.url('signals'), { signals: batch })
    } catch (e) {
      this.handlers.onWarning?.(e)
    }

    if (this.outbox.length) {
      this.flushTimer = setTimeout(() => this.flushSignals(), SIGNAL_FLUSH_MS)
    }
  }

  /**
   * シグナルは相手ごとに 1 本の列に並べて順番に処理する。
   *
   * 1 秒間隔のポーリングでは offer と ICE 候補が同じ応答にまとめて入ってくる。
   * 並行に処理すると candidate が setRemoteDescription より先に走って
   * 「remote description が無い」で落ちるので、相手ごとに直列化する。
   * 相手が違えば並行のままなので、1 人が詰まっても他の接続は止まらない。
   */
  enqueueSignal(signal) {
    const peer = this.ensurePeer(signal.from_user_id)
    peer.queue = (peer.queue || Promise.resolve())
      .then(() => this.handleSignal(peer, signal))
      .catch((e) => this.handlers.onWarning?.(e))
  }

  /**
   * Perfect negotiation（W3C が示している衝突処理）そのまま。
   * 双方が同時に offer を出しても、polite 側が自分の offer を引っ込めることで
   * 必ず片方向に収束する。画面共有の開始/停止やカメラの入切で再交渉が走るので、
   * 初回だけでなく通話中ずっとこの経路を通る。
   */
  async handleSignal(peer, signal) {
    if (!peer.pc) this.createConnection(peer)
    const pc = peer.pc

    if (signal.type === 'candidate') {
      // remote description が入る前の候補は捨てずに取っておく。捨てると
      // その経路が候補から漏れて、接続に時間がかかったり失敗したりする。
      if (!pc.remoteDescription) {
        peer.pendingCandidates.push(signal.payload)
        return
      }
      await this.addCandidate(peer, signal.payload)
      return
    }

    if (signal.type !== 'offer' && signal.type !== 'answer') return

    const description = withFinalNewline(signal.payload)
    const collision =
      description.type === 'offer' && (peer.makingOffer || pc.signalingState !== 'stable')

    peer.ignoreOffer = !peer.polite && collision
    if (peer.ignoreOffer) return

    await pc.setRemoteDescription(description)

    // 溜めておいた候補をここで流し込む。
    const buffered = peer.pendingCandidates.splice(0)
    for (const candidate of buffered) {
      await this.addCandidate(peer, candidate)
    }

    if (description.type === 'offer') {
      await pc.setLocalDescription()
      this.queueSignal(peer.userId, 'answer', pc.localDescription.toJSON())
    }
  }

  async addCandidate(peer, candidate) {
    try {
      await peer.pc.addIceCandidate(candidate)
    } catch (e) {
      // 無視した offer に対応する候補は当然入らない。それ以外は上に投げる。
      if (!peer.ignoreOffer) throw e
    }
  }

  // -------------------------------------------------- ストリームの振り分け

  /**
   * 届いた映像がカメラなのか画面共有なのかを決める。
   *
   * SDP からは判別できないので、送り手が自分の MediaStream の id をデータチャネルで
   * 知らせ、受け手はそれと ontrack の stream.id を突き合わせる。データチャネルが
   * まだ開いていない場合に備えて、届いた順（最初がカメラ）で暫定的に割り当て、
   * 通知が来たら正しい割り当てに直す。
   */
  resolveStreams(peer) {
    // 生きているトラックが 1 本も無いストリームは残しておいても表示できない。
    for (const [id, stream] of peer.pendingStreams) {
      if (!stream.getTracks().some((t) => t.readyState === 'live')) {
        peer.pendingStreams.delete(id)
      }
    }

    const { camera, screen } = peer.remoteIds

    // 通知が届いていれば、それが唯一の正解。届いた id をそのまま引き当てる。
    // 画面共有をやめた相手は screen が null で送り直してくるので、ここで消える。
    if (camera || screen) {
      peer.cameraStream = camera ? peer.pendingStreams.get(camera) || null : null
      peer.screenStream = screen ? peer.pendingStreams.get(screen) || null : null
      return
    }

    // データチャネルがまだ開いていない場合の暫定表示。届いた順に
    // 1 本目をカメラ、2 本目を画面とみなす。通知が来た時点で上の分岐が上書きする。
    const streams = [...peer.pendingStreams.values()]
    peer.cameraStream = streams[0] || null
    peer.screenStream = streams[1] || null
  }

  // -------------------------------------------------------- データチャネル

  setupDataChannel(peer, channel) {
    peer.dc = channel
    channel.binaryType = 'arraybuffer'
    channel.bufferedAmountLowThreshold = DC_BUFFER_LOW

    channel.onopen = () => {
      this.announceStreams(peer)
      this.emitPeers()
    }
    channel.onclose = () => this.emitPeers()
    channel.onmessage = (e) => this.onDataMessage(peer, e.data)
  }

  announceStreams(peer) {
    this.sendData(peer, {
      kind: 'streams',
      camera: this.localStream.id,
      screen: this.screenStream?.id || null,
      mic: this.micEnabled(),
      cam: this.camEnabled(),
      hand: this.flags.hand,
      rec: this.flags.rec,
    })
  }

  announceAll() {
    for (const peer of this.peers.values()) this.announceStreams(peer)
  }

  sendData(peer, object) {
    if (peer.dc?.readyState !== 'open') return false
    try {
      peer.dc.send(JSON.stringify(object))
      return true
    } catch (e) {
      this.handlers.onWarning?.(e)
      return false
    }
  }

  broadcast(object) {
    for (const peer of this.peers.values()) this.sendData(peer, object)
  }

  onDataMessage(peer, raw) {
    // バイナリはファイルの中身。直前の file-meta が宛先を決めている。
    if (typeof raw !== 'string') {
      const incoming = peer.incomingFile
      if (!incoming) return

      /*
       * 申告サイズと絶対上限を **別々に** 見る。
       * Math.min(申告, 上限) をしきい値にすると、size=1 と偽って本物の転送を
       * 殺せてしまうため。どちらを超えても受信を捨てて打ち切る。
       */
      const next = incoming.received + raw.byteLength
      if (next > incoming.size || next > MAX_INCOMING_FILE) {
        incoming.chunks.length = 0
        peer.incomingFile = null
        this.handlers.onWarning?.(new Error('file-too-large'), 'file-too-large')
        return
      }

      incoming.chunks.push(raw)
      incoming.received += raw.byteLength
      this.handlers.onFileProgress?.({
        userId: peer.userId,
        name: incoming.name,
        received: incoming.received,
        size: incoming.size,
        direction: 'in',
      })
      return
    }

    let message
    try {
      message = JSON.parse(raw)
    } catch {
      return
    }

    switch (message.kind) {
      case 'streams': {
        const before = peer.remoteState
        peer.remoteIds = { camera: message.camera ?? null, screen: message.screen ?? null }
        peer.remoteState = {
          mic: message.mic !== false,
          cam: message.cam !== false,
          screen: !!message.screen,
          hand: message.hand === true,
          rec: message.rec === true,
        }
        this.resolveStreams(peer)
        this.emitPeers()
        // 録画の開始と終了、手を挙げたことは、その場で全員に知らせる（録画は、全員に見えていなければならない）。
        if (before.rec !== peer.remoteState.rec) {
          this.handlers.onPeerEvent?.({ userId: peer.userId, name: peer.user?.name, type: peer.remoteState.rec ? 'rec-on' : 'rec-off' })
        }
        if (!before.hand && peer.remoteState.hand) {
          this.handlers.onPeerEvent?.({ userId: peer.userId, name: peer.user?.name, type: 'hand' })
        }
        break
      }

      case 'chat':
        this.handlers.onChat?.({
          userId: peer.userId,
          name: peer.user?.name,
          text: String(message.text ?? '').slice(0, 4000),
          at: new Date().toISOString(),
          mine: false,
          // 自分だけに宛てたメッセージ（宛先を選んで送ったもの）。
          direct: message.direct === true,
        })
        break

      case 'reaction':
        if (REACTIONS.includes(message.emoji)) {
          this.handlers.onReaction?.({ userId: peer.userId, emoji: message.emoji })
        }
        break

      case 'host':
        // ホストを名乗れるのは、サーバーが「この通話を作った人」と教えた相手だけ。
        if (peer.userId !== this.hostId) break
        if (HOST_ACTIONS.includes(message.action)) {
          this.handlers.onHostCommand?.(message.action, { userId: peer.userId, name: peer.user?.name })
        }
        break

      case 'file-meta': {
        const size = Number(message.size)
        if (!Number.isFinite(size) || size <= 0 || size > MAX_INCOMING_FILE) {
          // 受け取る前に断る。ここで弾けば 1 バイトも積まない。
          peer.incomingFile = null
          this.handlers.onWarning?.(new Error('file-too-large'), 'file-too-large')
          break
        }
        peer.incomingFile = {
          name: safeFileName(message.name),
          size,
          mime: String(message.mime ?? 'application/octet-stream').slice(0, 128),
          direct: message.direct === true,
          chunks: [],
          received: 0,
        }
        break
      }

      case 'file-end': {
        const incoming = peer.incomingFile
        peer.incomingFile = null
        if (!incoming) break
        const blob = new Blob(incoming.chunks, { type: incoming.mime })
        this.handlers.onFile?.({
          userId: peer.userId,
          name: peer.user?.name,
          fileName: incoming.name,
          size: blob.size,
          url: URL.createObjectURL(blob),
          at: new Date().toISOString(),
          mine: false,
          direct: incoming.direct,
        })
        break
      }
    }
  }

  // ------------------------------------------------------ チャット・ファイル

  /**
   * チャットを送る。toUserId を渡すと、その 1 人にだけ送る（ほかの人のブラウザには届かない）。
   * 送れたら true。相手のチャットがまだつながっていなければ false。
   */
  sendChat(text, toUserId = null) {
    const trimmed = String(text ?? '').trim().slice(0, 4000)
    if (!trimmed) return false

    let target = null
    if (toUserId) {
      target = this.peers.get(toUserId)
      if (!target || !this.sendData(target, { kind: 'chat', text: trimmed, direct: true })) return false
    } else {
      this.broadcast({ kind: 'chat', text: trimmed })
    }

    this.handlers.onChat?.({
      userId: this.selfId,
      text: trimmed,
      at: new Date().toISOString(),
      mine: true,
      direct: !!target,
      toName: target?.user?.name,
    })
    return true
  }

  /**
   * ファイルは相手へ直接流す。サーバーには一切残らない。
   * 同時に複数流すとチャネルが混ざるので、1 本ずつ順番に送る。
   */
  async sendFile(file, toUserId = null) {
    this.fileQueue.push({ file, toUserId })
    if (this.sendingFile) return
    this.sendingFile = true

    try {
      while (this.fileQueue.length) {
        const next = this.fileQueue.shift()
        await this.sendFileNow(next.file, next.toUserId)
      }
    } finally {
      this.sendingFile = false
      this.fileQueue.length = 0
    }
  }

  async sendFileNow(file, toUserId = null) {
    const targets = [...this.peers.values()]
      .filter((p) => p.dc?.readyState === 'open' && (!toUserId || p.userId === toUserId))
    if (!targets.length) throw new Error('no-peer')

    const direct = !!toUserId
    for (const peer of targets) {
      this.sendData(peer, { kind: 'file-meta', name: file.name, size: file.size, mime: file.type, direct })
    }

    const buffer = await file.arrayBuffer()
    let sent = 0

    while (sent < buffer.byteLength) {
      const chunk = buffer.slice(sent, sent + FILE_CHUNK_SIZE)

      for (const peer of targets) {
        if (peer.dc?.readyState !== 'open') continue
        await this.waitForDrain(peer)
        peer.dc.send(chunk)
      }

      sent += chunk.byteLength
      this.handlers.onFileProgress?.({
        userId: this.selfId,
        name: file.name,
        received: sent,
        size: buffer.byteLength,
        direction: 'out',
      })
    }

    for (const peer of targets) {
      this.sendData(peer, { kind: 'file-end' })
    }

    this.handlers.onFile?.({
      userId: this.selfId,
      fileName: file.name,
      size: file.size,
      url: URL.createObjectURL(file),
      at: new Date().toISOString(),
      mine: true,
      direct,
      toName: direct ? targets[0]?.user?.name : undefined,
    })
  }

  waitForDrain(peer) {
    if (peer.dc.bufferedAmount < DC_BUFFER_HIGH) return Promise.resolve()
    return new Promise((resolve) => {
      const done = () => {
        peer.dc.removeEventListener('bufferedamountlow', done)
        resolve()
      }
      peer.dc.addEventListener('bufferedamountlow', done)
    })
  }

  // ------------------------------------------------- 反応・手を挙げる・録画

  sendReaction(emoji) {
    if (!REACTIONS.includes(emoji)) return
    this.broadcast({ kind: 'reaction', emoji })
  }

  setHand(on) {
    this.flags.hand = !!on
    this.announceAll()
  }

  /** 録画していることを全員に知らせる（録画そのものは services/meetingRecorder.js）。 */
  setRecording(on) {
    this.flags.rec = !!on
    this.announceAll()
  }

  // ---------------------------------------------------------- ホストの操作

  /**
   * ホストから 1 人へ頼む（ミュート・ミュート解除のお願い・カメラを止める・手を降ろす・録画の許可）。
   * 相手のブラウザが実行する。マイクを相手の意思に反してオンにする操作は無い（お願いを出すだけ）。
   */
  hostCommand(userId, action) {
    const peer = this.peers.get(userId)
    if (!peer || !HOST_ACTIONS.includes(action)) return false
    return this.sendData(peer, { kind: 'host', action })
  }

  hostCommandAll(action) {
    for (const peer of this.peers.values()) this.hostCommand(peer.userId, action)
  }

  /** まだ入っていない人を、もう一度呼び出す。userIds を省くと、呼ばれている全員。 */
  async ring(userIds = null) {
    const { data } = await api.post(this.url('ring'), userIds ? { user_ids: userIds } : {})
    return data
  }

  /** 参加者をミーティングから外す（ホストだけ。サーバーが確かめる）。 */
  async removeParticipant(userId) {
    await api.post(this.url(`participants/${userId}/remove`))
    this.dropPeer(userId)
    this.emitPeers()
  }

  // ---------------------------------------------------------- メディア操作

  micEnabled() {
    return !!this.audioTrack && this.audioTrack.enabled
  }

  camEnabled() {
    return !!this.videoTrack
  }

  /**
   * 送っているマイク／カメラを差し替える（null で「送らない」）。
   *
   * 口がもうあれば replaceTrack。再交渉を伴わないので、相手側に途切れが出ない
   * （ミュート・カメラの切り替え・背景エフェクトの入切・カメラを切る、が全部これ）。
   * 口がまだ無ければ（カメラなしで入って、後から入れた）addTrack。こちらは再交渉が 1 回走る。
   */
  async setOutgoing(kind, track) {
    if (kind === 'audio') this.audioTrack = track
    else this.videoTrack = track

    for (const peer of this.peers.values()) {
      if (!peer.pc || peer.pc.signalingState === 'closed') continue
      try {
        if (peer.senders[kind]) await peer.senders[kind].replaceTrack(track)
        else if (track) peer.senders[kind] = peer.pc.addTrack(track, this.localStream)
      } catch (e) {
        this.handlers.onWarning?.(e)
      }
    }

    this.announceAll()
  }

  setAudioTrack(track) { return this.setOutgoing('audio', track) }
  setVideoTrack(track) { return this.setOutgoing('video', track) }

  /** ミュートの入切は、トラックの enabled を変えた後にこれを呼んで全員へ知らせる。 */
  announceState() { this.announceAll() }

  /**
   * 画面共有。カメラを置き換えるのではなく 2 本目の映像として足すので、
   * 相手は資料と話し手の顔を同時に見られる。
   * ブラウザが対応していれば、共有するタブ・画面の音も一緒に流す（選ぶのは共有する本人）。
   */
  async startScreenShare() {
    let stream
    try {
      stream = await navigator.mediaDevices.getDisplayMedia({ video: { frameRate: 15 }, audio: true })
    } catch (e) {
      // 取り消し・拒否は、そのまま呼び出し元へ。音つきを受け付けないブラウザだけ、音なしでやり直す。
      if (e?.name === 'NotAllowedError' || e?.name === 'AbortError') throw e
      stream = await navigator.mediaDevices.getDisplayMedia({ video: { frameRate: 15 }, audio: false })
    }

    this.screenStream = stream

    // ブラウザ側の「共有を停止」バーで止められたときも状態を合わせる。
    stream.getVideoTracks()[0].addEventListener('ended', () => this.stopScreenShare())

    for (const peer of this.peers.values()) {
      if (!peer.pc) continue
      for (const track of stream.getTracks()) {
        peer.pc.addTrack(track, stream)
      }
    }

    this.announceAll()
    return stream
  }

  async stopScreenShare() {
    const stream = this.screenStream
    if (!stream) return
    this.screenStream = null

    for (const peer of this.peers.values()) {
      if (!peer.pc || peer.pc.signalingState === 'closed') continue
      for (const sender of peer.pc.getSenders()) {
        if (sender.track && stream.getTracks().includes(sender.track)) {
          peer.pc.removeTrack(sender)
        }
      }
    }

    stream.getTracks().forEach((t) => t.stop())
    this.announceAll()
    this.handlers.onScreenShareEnded?.()
  }

  // ------------------------------------------------------------------ 終了

  emitPeers() {
    this.handlers.onPeers?.(
      [...this.peers.values()].map((p) => ({
        userId: p.userId,
        user: p.user,
        connectionState: p.connectionState,
        cameraStream: p.cameraStream,
        screenStream: p.screenStream,
        chatReady: p.dc?.readyState === 'open',
        mic: p.remoteState.mic,
        cam: p.remoteState.cam && !!p.cameraStream,
        screen: !!p.screenStream,
        hand: p.remoteState.hand,
        rec: p.remoteState.rec,
      }))
    )
  }

  /** 手元の接続だけを畳む（サーバーには知らせない）。相手が終わらせた・外されたときに使う。 */
  close() {
    this.running = false
    clearTimeout(this.pollTimer)
    clearTimeout(this.flushTimer)

    for (const userId of [...this.peers.keys()]) this.dropPeer(userId)

    if (this.screenStream) {
      this.screenStream.getTracks().forEach((t) => t.stop())
      this.screenStream = null
    }
  }

  async leave({ end = false } = {}) {
    this.close()

    try {
      await api.post(this.url(end ? 'end' : 'leave'))
    } catch {
      // 退出の通知が届かなくても、相手側は last_seen_at が古くなった時点で気づく。
    }
  }

  /**
   * タブを閉じる・再読み込みのときの退出。
   * ふつうの通信は閉じる途中で捨てられるので、閉じた後も届く keepalive で 1 回だけ送る。
   * 届かなくても、20 秒で名簿から消える（last_seen_at）。
   */
  leaveOnUnload() {
    if (!this.running) return
    this.running = false
    try {
      fetch(`/api${this.url('leave')}`, {
        method: 'POST',
        keepalive: true,
        headers: { Authorization: `Bearer ${activeToken()}`, Accept: 'application/json' },
      })
    } catch { /* 送れなくても名簿は自然に直る */ }
  }
}
