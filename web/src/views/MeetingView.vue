<template>
  <div ref="root" class="mtg fixed inset-0 z-[60] flex flex-col bg-[#0c1a2b] text-white" @click="onRootClick">
    <!-- 相手の音。映像の枠とは別に、ここだけで鳴らす。 -->
    <MeetingAudio v-for="a in audioSinks" :key="a.key" :ref="(el) => setAudioRef(a.key, el)" :stream="a.stream"
      :sink-id="prefs.speakerId" @blocked="audioBlocked = true" />

    <!-- 読み込み中 -->
    <div v-if="phase === 'loading'" class="flex-1 flex items-center justify-center text-white/50 text-sm" role="status">
      {{ t('common.loading') }}
    </div>

    <!-- 入れない -->
    <div v-else-if="phase === 'error'" class="flex-1 flex items-center justify-center p-6">
      <div class="max-w-md w-full rounded-2xl bg-[#16283e] border border-white/10 p-7 text-center">
        <h1 class="font-serif text-xl text-white mb-2">{{ fatal.title }}</h1>
        <p class="text-sm text-white/65 whitespace-pre-line leading-relaxed mb-6">{{ fatal.detail }}</p>
        <button type="button" @click="goBack" class="px-6 py-2.5 rounded-full bg-gold text-ink font-semibold cursor-pointer">{{ t('meeting.backToMessages') }}</button>
      </div>
    </div>

    <!-- 待合（入る前のプレビュー） -->
    <MeetingLobby v-else-if="phase === 'lobby'" :title="title" :channel-label="channelLabel" :name="auth.user?.name || ''"
      :media="mediaState" :preview="localPreview" :level="selfLevel" :mirror="prefs.mirror" :others="othersInRoom"
      :scheduled-for="scheduledFor" :joining="joining" :error="joinError" :effects-available="effectsAvailable"
      @join="join" @back="goBack" @toggle-mic="toggleMic" @toggle-cam="toggleCam" @settings="openSettings" />

    <!-- 終わった後 -->
    <div v-else-if="phase === 'ended'" class="flex-1 flex items-center justify-center p-6">
      <div class="max-w-md w-full rounded-2xl bg-[#16283e] border border-white/10 p-7 text-center">
        <h1 class="font-serif text-xl text-white mb-2">{{ t('meeting.ended.' + (endReason || 'ended')) }}</h1>
        <p class="text-sm text-white/60 mb-5">{{ title }}</p>

        <div v-if="recordingFile" class="mb-5 rounded-xl bg-white/5 border border-white/10 px-4 py-3 text-left text-sm">
          <p class="text-white/80">{{ t('meeting.rec.savedAs', { name: recordingFile.fileName }) }}</p>
          <p class="text-xs text-white/45 mt-1">{{ t('meeting.rec.localOnly') }}</p>
          <a :href="recordingFile.url" :download="recordingFile.fileName" class="mt-2 inline-flex items-center gap-1.5 text-gold hover:underline">
            <MeetingIcon name="download" :size="16" />{{ t('meeting.rec.saveAgain') }}
          </a>
        </div>
        <p v-else-if="savingRecording" class="mb-5 text-sm text-white/60" role="status">{{ t('meeting.rec.saving') }}</p>

        <div class="flex flex-col sm:flex-row gap-2.5 justify-center">
          <button type="button" @click="goBack" class="px-6 py-2.5 rounded-full bg-gold text-ink font-semibold cursor-pointer">{{ t('meeting.backToMessages') }}</button>
          <button v-if="endReason === 'left'" type="button" @click="rejoin"
            class="px-6 py-2.5 rounded-full text-white/80 hover:bg-white/10 cursor-pointer">{{ t('meeting.rejoin') }}</button>
        </div>
      </div>
    </div>

    <!-- 部屋 -->
    <template v-else>
      <header class="h-12 shrink-0 flex items-center gap-2 px-2 sm:px-4 bg-black/25 relative">
        <button type="button" @click.stop="toggleMenu('info')" class="p-2 rounded-lg text-white/70 hover:text-white hover:bg-white/10 cursor-pointer"
          :aria-label="t('meeting.info.title')" :aria-expanded="menu === 'info'"><MeetingIcon name="info" :size="19" /></button>
        <div class="min-w-0">
          <div class="text-sm font-medium truncate leading-tight">{{ title }}</div>
          <div class="text-[11px] text-white/50 truncate">{{ channelLabel }}<span v-if="elapsed"> · {{ elapsed }}</span></div>
        </div>

        <div class="ml-auto flex items-center gap-1.5 shrink-0">
          <span v-if="recording" class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-red-600 text-xs font-semibold" role="status">
            <span class="w-2 h-2 rounded-full bg-white animate-pulse"></span>{{ t('meeting.rec.badge') }} {{ recElapsed }}
          </span>
          <span v-else-if="recordingPeer" class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-red-600/90 text-xs font-semibold" role="status"
            :title="t('meeting.rec.byOther', { name: recordingPeer })">
            <span class="w-2 h-2 rounded-full bg-white animate-pulse"></span>{{ t('meeting.rec.badge') }}
          </span>

          <button type="button" @click.stop="toggleMenu('view')" class="hidden sm:flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs text-white/80 hover:bg-white/10 cursor-pointer"
            :aria-expanded="menu === 'view'" data-test="btn-view">
            <MeetingIcon :name="prefs.view === 'gallery' ? 'grid' : 'speaker'" :size="16" />{{ t('meeting.view.label') }}
          </button>
          <button type="button" @click="toggleFullscreen" class="hidden sm:block p-2 rounded-lg text-white/70 hover:text-white hover:bg-white/10 cursor-pointer"
            :title="t(isFullscreen ? 'meeting.view.exitFullscreen' : 'meeting.view.fullscreen')" :aria-label="t(isFullscreen ? 'meeting.view.exitFullscreen' : 'meeting.view.fullscreen')">
            <MeetingIcon :name="isFullscreen ? 'shrink' : 'expand'" :size="18" />
          </button>
        </div>

        <!-- ミーティングの情報 -->
        <div v-if="menu === 'info'" class="mtg-menu left-2 top-12 w-[min(22rem,calc(100vw-1rem))] p-4 space-y-3" @click.stop>
          <div>
            <div class="font-medium text-white">{{ title }}</div>
            <div class="text-xs text-white/50 mt-0.5">{{ channelLabel }}</div>
          </div>
          <dl class="text-xs space-y-1.5">
            <div class="flex gap-3"><dt class="w-16 shrink-0 text-white/45">{{ t('meeting.host') }}</dt><dd class="text-white/85">{{ hostName }}</dd></div>
            <div class="flex gap-3"><dt class="w-16 shrink-0 text-white/45">{{ t('meeting.info.link') }}</dt><dd class="text-white/85 break-all select-text">{{ meetingLink }}</dd></div>
          </dl>
          <button type="button" @click="copyLink(); menu = null" class="mtg-ghost w-full justify-center"><MeetingIcon name="link" :size="16" />{{ t('meeting.people.copyLink') }}</button>
          <p class="text-[11px] text-white/45 leading-relaxed">{{ t('meeting.info.invitedOnly') }}</p>
          <p class="text-[11px] text-white/45 leading-relaxed">{{ t('meeting.info.privacy') }}</p>
          <p v-if="!hasTurn" class="text-[11px] text-white/45 leading-relaxed">{{ t('meeting.info.noTurn') }}</p>
        </div>

        <!-- 表示 -->
        <div v-if="menu === 'view'" class="mtg-menu right-2 top-12 w-56" @click.stop>
          <button type="button" class="mtg-menu-item" @click="setView('speaker')">
            <MeetingIcon :name="prefs.view === 'speaker' ? 'check' : 'speaker'" :size="16" />{{ t('meeting.view.speaker') }}
          </button>
          <button type="button" class="mtg-menu-item" @click="setView('gallery')">
            <MeetingIcon :name="prefs.view === 'gallery' ? 'check' : 'grid'" :size="16" />{{ t('meeting.view.gallery') }}
          </button>
          <div class="my-1 border-t border-white/10"></div>
          <button type="button" class="mtg-menu-item" @click="setPref({ hideSelf: !prefs.hideSelf }); menu = null">
            <MeetingIcon v-if="prefs.hideSelf" name="check" :size="16" /><span v-else class="w-4"></span>{{ t('meeting.view.hideSelf') }}
          </button>
          <button type="button" class="mtg-menu-item" @click="toggleFullscreen(); menu = null">
            <MeetingIcon :name="isFullscreen ? 'shrink' : 'expand'" :size="16" />{{ t(isFullscreen ? 'meeting.view.exitFullscreen' : 'meeting.view.fullscreen') }}
          </button>
        </div>
      </header>

      <!-- 知らせ（消えるまで残すもの） -->
      <div v-if="notice" class="mx-2 sm:mx-3 mt-2 px-4 py-2.5 rounded-lg bg-amber-500/20 border border-amber-500/40 text-amber-100 text-sm flex items-center justify-between gap-3 shrink-0" role="alert">
        <span>{{ notice }}</span>
        <button type="button" @click="notice = ''" class="text-amber-200/70 hover:text-white cursor-pointer" :aria-label="t('meeting.close')"><MeetingIcon name="close" :size="16" /></button>
      </div>
      <button v-if="audioBlocked" type="button" @click="resumeAudio"
        class="mx-2 sm:mx-3 mt-2 px-4 py-2.5 rounded-lg bg-gold text-ink text-sm font-semibold flex items-center justify-center gap-2 shrink-0 cursor-pointer">
        <MeetingIcon name="volume" :size="18" />{{ t('meeting.audioBlocked') }}
      </button>

      <div class="flex-1 flex min-h-0 relative">
        <!-- 映像 -->
        <section class="relative flex-1 min-w-0 flex flex-col p-2 sm:p-3 gap-2 sm:gap-3" :aria-label="t('meeting.stage')">
          <div v-if="sharing" class="shrink-0 flex items-center justify-center gap-3 rounded-lg bg-emerald-700 px-3 py-1.5 text-sm" role="status">
            <MeetingIcon name="share" :size="16" /><span>{{ t('meeting.share.youAreSharing') }}</span>
            <button type="button" @click="toggleScreen" class="px-3 py-1 rounded-md bg-red-600 hover:bg-red-500 text-xs font-semibold cursor-pointer">{{ t('meeting.share.stop') }}</button>
          </div>

          <!-- 共有画面か、話している人を大きく。ほかの人は帯に並べる。 -->
          <div v-if="mode !== 'gallery'" class="flex-1 min-h-0 flex flex-col sm:flex-row gap-2 sm:gap-3">
            <div class="order-2 sm:order-1 flex-1 min-h-0 min-w-0">
              <MeetingTile :tile="mainTile" class="w-full h-full" :pinnable="mode === 'speaker' && tileCount > 2"
                :pinned="pinnedKey === mainTile.key" @pin="togglePin(mainTile.key)" data-test="main-tile" />
            </div>
            <div v-if="stripTiles.length" class="order-1 sm:order-2 shrink-0 flex sm:flex-col gap-2 overflow-auto h-24 sm:h-auto sm:w-48">
              <MeetingTile v-for="tile in stripTiles" :key="tile.key" :tile="tile" compact class="shrink-0 h-full sm:h-auto sm:w-full aspect-video"
                :pinnable="mode === 'speaker'" :pinned="pinnedKey === tile.key" @pin="togglePin(tile.key)" />
            </div>
          </div>

          <!-- 全員を同じ大きさで -->
          <div v-else class="flex-1 min-h-0 grid gap-2 sm:gap-3 w-full mx-auto" :class="gridClass">
            <MeetingTile v-for="tile in visibleTiles" :key="tile.key" :tile="tile" class="w-full h-full" />
          </div>

          <!-- まだ 1 人のとき -->
          <div v-if="!peers.length" class="shrink-0 flex flex-wrap items-center justify-center gap-x-3 gap-y-1.5 text-sm text-white/60" role="status">
            <span>{{ waitingText }}</span>
            <button v-if="canRingAgain" type="button" :disabled="ringingUser !== null" @click="ring(null)" data-test="ring-again"
              class="px-3 py-1 rounded-full bg-white/10 hover:bg-white/20 text-white text-xs disabled:opacity-50 cursor-pointer">
              <MeetingIcon name="bell" :size="13" class="inline -mt-0.5 mr-1" />{{ t('meeting.people.ringAll') }}
            </button>
            <span v-if="peopleNote" class="w-full text-center text-xs text-emerald-300">{{ peopleNote }}</span>
          </div>

          <!-- すぐ消える知らせ -->
          <div class="absolute left-1/2 -translate-x-1/2 bottom-3 z-10 flex flex-col items-center gap-2 pointer-events-none w-[min(30rem,calc(100%-1.5rem))]" aria-live="polite">
            <div v-if="mutedHint" class="mtg-toast pointer-events-auto">
              <MeetingIcon name="mic-off" :size="16" class="text-red-300 shrink-0" /><span>{{ t('meeting.mutedHint') }}</span>
            </div>
            <div v-if="pushToTalk" class="mtg-toast"><MeetingIcon name="mic" :size="16" class="text-emerald-300 shrink-0" /><span>{{ t('meeting.pushToTalk') }}</span></div>
            <div v-for="toast in toasts" :key="toast.id" class="mtg-toast pointer-events-auto">
              <span class="min-w-0 break-words">{{ toast.text }}</span>
              <button v-if="toast.action" type="button" @click="toast.action(); dismissToast(toast.id)" class="shrink-0 text-gold font-semibold cursor-pointer">{{ toast.actionLabel }}</button>
            </div>
          </div>
        </section>

        <!-- 参加者／チャット -->
        <aside v-if="panel" class="absolute inset-0 z-20 sm:static sm:z-auto sm:w-80 shrink-0 bg-[#111f33] sm:border-l border-white/10 flex flex-col min-h-0">
          <MeetingParticipants v-if="panel === 'people'" :rows="rows" :is-host="isHost" :can-ring="true" :can-grant-recording="canRecord"
            :ringing="ringingUser" :note="peopleNote" @close="panel = null" @ring="ring" @host="hostAction" @remove="(row) => (removing = row)"
            @mute-all="muteAll" @copy-link="copyLink" />
          <MeetingChat v-else :messages="messages" :targets="chatTargets" :transfer="transfer" :error="chatError"
            @close="panel = null" @send="sendChat" @file="sendFile" />
        </aside>
      </div>

      <!-- 操作の帯 -->
      <footer class="shrink-0 bg-[#081220] border-t border-white/10 px-1.5 sm:px-4 py-1.5 flex items-center justify-between gap-1 relative" data-toolbar>
        <div class="flex items-center gap-0.5 sm:gap-1">
          <div class="relative flex">
            <button type="button" class="mtg-btn" :class="{ 'mtg-btn-off': !mediaState.micOn }" @click="toggleMic" :aria-pressed="!mediaState.micOn" data-test="btn-mic">
              <MeetingIcon :name="mediaState.micOn ? 'mic' : 'mic-off'" />
              <span class="mtg-btn-label">{{ t(mediaState.micOn ? 'meeting.mute' : 'meeting.unmute') }}</span>
            </button>
            <button type="button" class="mtg-caret" @click.stop="toggleMenu('mic')" :aria-label="t('meeting.settings.audio')" :aria-expanded="menu === 'mic'"><MeetingIcon name="up" :size="12" /></button>
            <div v-if="menu === 'mic'" class="mtg-menu left-0 bottom-full mb-2 w-72 max-h-[70vh] overflow-y-auto" @click.stop>
              <div class="mtg-menu-head">{{ t('meeting.settings.mic') }}</div>
              <button v-for="d in devices.mics" :key="d.id" type="button" class="mtg-menu-item" @click="selectMic(d.id); menu = null">
                <MeetingIcon v-if="mediaState.micId === d.id" name="check" :size="15" /><span v-else class="w-[15px] shrink-0"></span>
                <span class="truncate">{{ d.label || t('meeting.settings.micN', { n: d.index }) }}</span>
              </button>
              <div v-if="!devices.mics.length" class="px-3 py-1.5 text-xs text-white/45">{{ t('meeting.settings.noDevice') }}</div>
              <template v-if="canPickSpeaker && devices.speakers.length">
                <div class="mtg-menu-head">{{ t('meeting.settings.speaker') }}</div>
                <button v-for="d in devices.speakers" :key="d.id" type="button" class="mtg-menu-item" @click="selectSpeaker(d.id); menu = null">
                  <MeetingIcon v-if="(prefs.speakerId || devices.speakers[0].id) === d.id" name="check" :size="15" /><span v-else class="w-[15px] shrink-0"></span>
                  <span class="truncate">{{ d.label || t('meeting.settings.speakerN', { n: d.index }) }}</span>
                </button>
              </template>
              <div class="my-1 border-t border-white/10"></div>
              <button type="button" class="mtg-menu-item" @click="testSpeaker(); menu = null"><MeetingIcon name="volume" :size="15" />{{ t('meeting.settings.testSpeaker') }}</button>
              <button type="button" class="mtg-menu-item" @click="openSettings('audio')"><MeetingIcon name="settings" :size="15" />{{ t('meeting.settings.audioMore') }}</button>
            </div>
          </div>

          <div class="relative flex">
            <button type="button" class="mtg-btn" :class="{ 'mtg-btn-off': !mediaState.camOn }" @click="toggleCam" :aria-pressed="!mediaState.camOn" data-test="btn-cam">
              <MeetingIcon :name="mediaState.camOn ? 'video' : 'video-off'" />
              <span class="mtg-btn-label">{{ t(mediaState.camOn ? 'meeting.stopVideo' : 'meeting.startVideo') }}</span>
            </button>
            <button type="button" class="mtg-caret" @click.stop="toggleMenu('cam')" :aria-label="t('meeting.settings.video')" :aria-expanded="menu === 'cam'"><MeetingIcon name="up" :size="12" /></button>
            <div v-if="menu === 'cam'" class="mtg-menu left-0 bottom-full mb-2 w-72 max-h-[70vh] overflow-y-auto" @click.stop>
              <div class="mtg-menu-head">{{ t('meeting.settings.camera') }}</div>
              <button v-for="d in devices.cams" :key="d.id" type="button" class="mtg-menu-item" @click="selectCam(d.id); menu = null">
                <MeetingIcon v-if="mediaState.camId === d.id" name="check" :size="15" /><span v-else class="w-[15px] shrink-0"></span>
                <span class="truncate">{{ d.label || t('meeting.settings.cameraN', { n: d.index }) }}</span>
              </button>
              <div v-if="!devices.cams.length" class="px-3 py-1.5 text-xs text-white/45">{{ t('meeting.settings.noDevice') }}</div>
              <div class="my-1 border-t border-white/10"></div>
              <button v-if="canFlip" type="button" class="mtg-menu-item" @click="flipCamera(); menu = null"><MeetingIcon name="flip" :size="15" />{{ t('meeting.settings.flip') }}</button>
              <button v-if="effectsAvailable" type="button" class="mtg-menu-item" @click="openSettings('background')"><MeetingIcon name="sparkle" :size="15" />{{ t('meeting.settings.backgroundMore') }}</button>
              <button type="button" class="mtg-menu-item" @click="openSettings('video')"><MeetingIcon name="settings" :size="15" />{{ t('meeting.settings.videoMore') }}</button>
            </div>
          </div>
        </div>

        <div class="flex items-center gap-0.5 sm:gap-1">
          <button type="button" class="mtg-btn" :class="{ 'mtg-btn-active': panel === 'people' }" @click="togglePanel('people')" :aria-pressed="panel === 'people'" data-test="btn-people">
            <span class="relative"><MeetingIcon name="people" /><span class="mtg-count">{{ inRoomCount }}</span></span>
            <span class="mtg-btn-label">{{ t('meeting.people.label') }}</span>
          </button>
          <button type="button" class="mtg-btn" :class="{ 'mtg-btn-active': panel === 'chat' }" @click="togglePanel('chat')" :aria-pressed="panel === 'chat'" data-test="btn-chat">
            <span class="relative"><MeetingIcon name="chat" /><span v-if="unread" class="mtg-badge">{{ unread > 9 ? '9+' : unread }}</span></span>
            <span class="mtg-btn-label">{{ t('meeting.chat.label') }}</span>
          </button>
          <button v-if="canShareScreen" type="button" class="mtg-btn hidden sm:flex" :class="sharing ? 'mtg-btn-off' : 'mtg-btn-share'" @click="toggleScreen" :aria-pressed="sharing" data-test="btn-share">
            <MeetingIcon name="share" />
            <span class="mtg-btn-label">{{ t(sharing ? 'meeting.share.stop' : 'meeting.share.start') }}</span>
          </button>
          <button v-if="canRecord" type="button" class="mtg-btn hidden sm:flex" :class="{ 'mtg-btn-off': recording }" @click="toggleRecording" :aria-pressed="recording" data-test="btn-record">
            <MeetingIcon :name="recording ? 'stop' : 'record'" />
            <span class="mtg-btn-label">{{ t(recording ? 'meeting.rec.stop' : 'meeting.rec.start') }}</span>
          </button>
          <div class="relative hidden sm:flex">
            <button type="button" class="mtg-btn" :class="{ 'mtg-btn-active': menu === 'react' || hand }" @click.stop="toggleMenu('react')" :aria-expanded="menu === 'react'" data-test="btn-react">
              <MeetingIcon name="smile" />
              <span class="mtg-btn-label">{{ t('meeting.react.label') }}</span>
            </button>
            <div v-if="menu === 'react'" class="mtg-menu left-1/2 -translate-x-1/2 bottom-full mb-2 p-2 w-max" @click.stop>
              <div class="flex gap-1">
                <button v-for="emoji in REACTIONS" :key="emoji" type="button" @click="react(emoji)"
                  class="w-10 h-10 rounded-lg text-2xl hover:bg-white/10 cursor-pointer" :aria-label="emoji">{{ emoji }}</button>
              </div>
              <button type="button" @click="toggleHand" class="mt-1.5 w-full h-9 rounded-lg text-sm flex items-center justify-center gap-2 cursor-pointer"
                :class="hand ? 'bg-gold text-ink font-semibold' : 'bg-white/10 hover:bg-white/20 text-white'" data-test="btn-hand">
                ✋ {{ t(hand ? 'meeting.react.lowerHand' : 'meeting.react.raiseHand') }}
              </button>
            </div>
          </div>

          <!-- 幅の狭い画面では、残りを「詳細」にまとめる -->
          <div class="relative sm:hidden">
            <button type="button" class="mtg-btn" :class="{ 'mtg-btn-active': menu === 'more' }" @click.stop="toggleMenu('more')" :aria-expanded="menu === 'more'">
              <MeetingIcon name="more" />
              <span class="mtg-btn-label">{{ t('meeting.more') }}</span>
            </button>
            <div v-if="menu === 'more'" class="mtg-menu right-0 bottom-full mb-2 w-64" @click.stop>
              <div class="flex justify-between px-2 py-1.5">
                <button v-for="emoji in REACTIONS" :key="emoji" type="button" @click="react(emoji)" class="w-9 h-9 rounded-lg text-xl hover:bg-white/10 cursor-pointer" :aria-label="emoji">{{ emoji }}</button>
              </div>
              <button type="button" class="mtg-menu-item" @click="toggleHand">✋ {{ t(hand ? 'meeting.react.lowerHand' : 'meeting.react.raiseHand') }}</button>
              <div class="my-1 border-t border-white/10"></div>
              <button v-if="canShareScreen" type="button" class="mtg-menu-item" @click="menu = null; toggleScreen()"><MeetingIcon name="share" :size="16" />{{ t(sharing ? 'meeting.share.stop' : 'meeting.share.start') }}</button>
              <button v-if="canRecord" type="button" class="mtg-menu-item" @click="toggleRecording"><MeetingIcon :name="recording ? 'stop' : 'record'" :size="16" />{{ t(recording ? 'meeting.rec.stop' : 'meeting.rec.start') }}</button>
              <button v-if="canFlip && mediaState.camOn" type="button" class="mtg-menu-item" @click="flipCamera(); menu = null"><MeetingIcon name="flip" :size="16" />{{ t('meeting.settings.flip') }}</button>
              <button type="button" class="mtg-menu-item" @click="setView(prefs.view === 'gallery' ? 'speaker' : 'gallery')">
                <MeetingIcon :name="prefs.view === 'gallery' ? 'speaker' : 'grid'" :size="16" />{{ t(prefs.view === 'gallery' ? 'meeting.view.speaker' : 'meeting.view.gallery') }}
              </button>
              <button type="button" class="mtg-menu-item" @click="openSettings('audio')"><MeetingIcon name="settings" :size="16" />{{ t('meeting.settings.title') }}</button>
            </div>
          </div>
        </div>

        <div class="relative flex items-center">
          <button type="button" @click.stop="toggleMenu('end')" :aria-expanded="menu === 'end'" data-test="btn-end"
            class="h-10 px-3.5 sm:px-5 shrink-0 whitespace-nowrap rounded-xl bg-red-600 hover:bg-red-500 text-white text-sm font-semibold cursor-pointer transition">
            {{ t(isHost ? 'meeting.end.label' : 'meeting.end.leave') }}
          </button>
          <div v-if="menu === 'end'" class="mtg-menu right-0 bottom-full mb-2 w-64 p-2 space-y-1.5" @click.stop>
            <button v-if="isHost" type="button" @click="leave({ end: true })" data-test="end-all"
              class="w-full h-10 rounded-lg bg-red-600 hover:bg-red-500 text-white text-sm font-semibold cursor-pointer">{{ t('meeting.end.forAll') }}</button>
            <button type="button" @click="leave()" data-test="end-leave"
              class="w-full h-10 rounded-lg bg-white/10 hover:bg-white/20 text-white text-sm cursor-pointer">{{ t('meeting.end.leaveMeeting') }}</button>
            <p v-if="isHost" class="px-1 pt-0.5 text-[11px] text-white/45 leading-relaxed">{{ t('meeting.end.hostHelp') }}</p>
          </div>
        </div>
      </footer>
    </template>

    <MeetingSettings v-if="settingsTab" v-model:tab="settingsTab" :media="mediaState" :devices="devices" :prefs="prefs" :preview="localPreview"
      :level="selfLevel" :speaker-selectable="canPickSpeaker" :effects-available="effectsAvailable"
      @close="settingsTab = null" @select-mic="selectMic" @select-cam="selectCam" @select-speaker="selectSpeaker"
      @test-speaker="testSpeaker" @effect="setEffect" @pref="setPref" />

    <!-- ホストからの「ミュートを解除してください」 -->
    <div v-if="askUnmute" class="fixed inset-0 z-[70] bg-black/60 flex items-center justify-center p-4" role="dialog" aria-modal="true">
      <div class="w-full max-w-sm rounded-2xl bg-[#16283e] border border-white/10 p-6 text-center">
        <p class="text-white mb-5">{{ t('meeting.askUnmute.text') }}</p>
        <div class="flex gap-2 justify-center">
          <button type="button" @click="askUnmute = false" class="px-5 py-2 rounded-full bg-white/10 hover:bg-white/20 text-sm cursor-pointer">{{ t('meeting.askUnmute.stay') }}</button>
          <button type="button" @click="askUnmute = false; media?.setMicOn(true)" class="px-5 py-2 rounded-full bg-gold text-ink text-sm font-semibold cursor-pointer">{{ t('meeting.unmute') }}</button>
        </div>
      </div>
    </div>

    <!-- 参加者を外す前の確認 -->
    <div v-if="removing" class="fixed inset-0 z-[70] bg-black/60 flex items-center justify-center p-4" role="dialog" aria-modal="true" @click.self="removing = null">
      <div class="w-full max-w-sm rounded-2xl bg-[#16283e] border border-white/10 p-6">
        <h2 class="font-serif text-lg text-white mb-2">{{ t('meeting.people.removeTitle', { name: removing.name }) }}</h2>
        <p class="text-sm text-white/65 leading-relaxed mb-5">{{ t('meeting.people.removeLead') }}</p>
        <div class="flex gap-2 justify-end">
          <button type="button" @click="removing = null" class="px-5 py-2 rounded-full bg-white/10 hover:bg-white/20 text-sm cursor-pointer">{{ t('common.cancel') }}</button>
          <button type="button" @click="confirmRemove" class="px-5 py-2 rounded-full bg-red-600 hover:bg-red-500 text-sm font-semibold cursor-pointer">{{ t('meeting.people.remove') }}</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
/*
 * ミーティングの部屋（§32）。メッセージの画面のボタン・着信・予定の「開く」から来る。
 *
 * 流れ: 読み込み → 待合（映りとマイクを確かめる）→ 部屋 → 終わった後。
 * 自分で「今すぐ開始」を押した人は、待合を通らずに部屋へ入る（?go=1）。相手を呼び出している
 * 最中に、呼んだ本人が待合で止まっていると、誰もいない部屋を鳴らし続けることになるため。
 *
 * 置き場所はプロジェクトでも「なんでも相談」でも同じ画面。入れるのは、このミーティングに
 * 呼ばれている人だけ（サーバーが /calls/{call} で確かめる）。
 *
 * 役割の分け方:
 *   services/localMedia.js      … 手元のマイクとカメラ（待合と部屋で使い回す）
 *   services/webrtc.js          … 相手とのつなぎ（名簿・シグナル・チャット・ファイル）
 *   services/audioLevels.js     … 声の大きさ（話している人・ミュートのまま話している）
 *   services/meetingRecorder.js … 録画（この端末の中だけ）
 *   ここ                        … 上の 4 つをつなぎ、画面の状態を持つ
 */
import { ref, shallowRef, reactive, computed, onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter, onBeforeRouteLeave } from 'vue-router'
import { useI18n } from 'vue-i18n'
import api from '../api'
import { useAuthStore } from '../stores/auth'
import { CallSession, REACTIONS } from '../services/webrtc'
import { LocalMedia, listDevices, speakerSelectable } from '../services/localMedia'
import { AudioLevels } from '../services/audioLevels'
import { effectsSupported } from '../services/videoEffects'
import { MeetingRecorder, recordingSupported } from '../services/meetingRecorder'
import { channelPath, formatElapsed, formatMeetingTime, loadMeetingPrefs, saveMeetingPrefs, meetingPath } from '../services/meetings'
import { personName } from '../services/people'
import MeetingIcon from '../components/meeting/MeetingIcon.vue'
import MeetingAudio from '../components/meeting/MeetingAudio.vue'
import MeetingTile from '../components/meeting/MeetingTile.vue'
import MeetingLobby from '../components/meeting/MeetingLobby.vue'
import MeetingParticipants from '../components/meeting/MeetingParticipants.vue'
import MeetingChat from '../components/meeting/MeetingChat.vue'
import MeetingSettings from '../components/meeting/MeetingSettings.vue'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const callId = Number(route.params.callId)

// 声とみなす大きさ（0〜1）。小さな物音で枠が光らないくらいに。
const SPEAK_LEVEL = 0.035
// 相手から届くファイルの上限と同じ（services/webrtc.js）。送る前に断る。
const MAX_FILE_BYTES = 64 * 1024 * 1024

const root = ref(null)
const phase = ref('loading')
const fatal = ref(null)
const call = ref(null)
const endReason = ref('')
const prefs = reactive(loadMeetingPrefs())

const mediaState = reactive({
  micOn: false, camOn: false, hasMic: false, hasCam: false, micError: null, camError: null,
  micId: null, camId: null, effect: 'none', blurPx: 12, effectError: false,
})
const devices = ref({ mics: [], cams: [], speakers: [] })
const localPreview = shallowRef(null)
const peers = shallowRef([])
const roster = shallowRef([])

const selfLevel = ref(0)
const speaking = ref({})
const activeSpeaker = ref(null)
const pinnedKey = ref(null)

const panel = ref(null)
const menu = ref(null)
const settingsTab = ref(null)
const notice = ref('')
const toasts = ref([])
const audioBlocked = ref(false)
const mutedHint = ref(false)
const pushToTalk = ref(false)
const askUnmute = ref(false)
const removing = ref(null)

const messages = ref([])
const unread = ref(0)
const transfer = ref(null)
const chatError = ref('')

const reactions = ref({})
const hand = ref(false)
const sharing = ref(false)

const recording = ref(false)
const recAllowed = ref(false)
const recStartedAt = ref(0)
const recordingFile = ref(null)
const savingRecording = ref(false)
const allowedToRecord = ref(new Set())

const joining = ref(false)
const joinError = ref('')
const hasTurn = ref(true)
const ringingUser = ref(null)
const peopleNote = ref('')
const now = ref(Date.now())
const isFullscreen = ref(false)

let media = null
let session = null
let levels = null
let recorder = null
let clock = null
let lobbyTimer = null
let wakeLock = null
let torn = false
let primed = false
let afterRecording = null
let toastSeq = 0
let reactionSeq = 0
let noteTimer = null
const audioRefs = new Map()
const lastLoud = {}
let mutedTalkTicks = 0
let mutedHintAt = 0

// ------------------------------------------------------------ 表示する値

const effectsAvailable = effectsSupported()
const canPickSpeaker = speakerSelectable()
const canShareScreen = !!navigator.mediaDevices?.getDisplayMedia
const canRecord = recordingSupported()
// 前面と背面を切り替えられるのは、指で触る端末（スマホ・タブレット）だけ。
const canFlip = (() => { try { return window.matchMedia('(pointer: coarse)').matches } catch { return false } })()

const isHost = computed(() => !!call.value?.is_host)
const hostId = computed(() => call.value?.created_by ?? null)
const title = computed(() => call.value?.title || t('meeting.untitled'))
const meetingLink = computed(() => window.location.origin + meetingPath(callId))

const channelLabel = computed(() => {
  const ch = call.value?.channel
  if (!ch) return ''
  if (ch.kind !== 'dm') return ch.title || ''
  // 顧客から見た「なんでも相談」は、相手（Takumi Web Services）との場所。自分の名前は出さない。
  return auth.isDeveloper ? t('meeting.channelDm', { name: ch.title || '' }) : t('messages.dmTitle')
})

const hostName = computed(() => {
  const p = roster.value.find((x) => x.user_id === hostId.value) || call.value?.participants?.find((x) => x.user_id === hostId.value)
  return personName(p?.user || call.value?.creator, t, '')
})

const elapsed = computed(() => {
  const started = call.value?.started_at
  return started ? formatElapsed(now.value - new Date(started).getTime()) : ''
})
const recElapsed = computed(() => formatElapsed(now.value - recStartedAt.value))

const scheduledFor = computed(() => (call.value?.status === 'scheduled' ? formatMeetingTime(call.value.scheduled_at) : ''))
const othersInRoom = computed(() => (call.value?.participants || [])
  .filter((p) => p.is_live && p.user_id !== auth.user?.id)
  .map((p) => personName(p.user, t, t('meeting.guest'))))

const selfTile = computed(() => ({
  key: 'self',
  userId: auth.user?.id,
  self: true,
  name: auth.user?.name || t('meeting.you'),
  label: t('meeting.selfLabel', { name: auth.user?.name || '' }),
  stream: localPreview.value,
  cam: mediaState.camOn && !!localPreview.value,
  mic: mediaState.micOn,
  hand: hand.value,
  speaking: !!speaking.value.self,
  connecting: false,
  // 鏡のように映すのは自分の画面だけ（相手には反転していない映像が届く）。背景つきは canvas の映像なので反転しない。
  mirror: prefs.mirror && mediaState.effect === 'none',
  isHost: isHost.value,
  reaction: reactions.value.self || null,
}))

const peerTiles = computed(() => peers.value.map((p) => {
  const key = 'peer-' + p.userId
  return {
    key,
    userId: p.userId,
    self: false,
    name: personName(p.user, t, t('meeting.guest')),
    stream: p.cameraStream,
    cam: p.cam,
    mic: p.mic,
    hand: p.hand,
    speaking: !!speaking.value[key] && p.mic,
    connecting: p.connectionState !== 'connected',
    isHost: p.userId === hostId.value,
    reaction: reactions.value[key] || null,
  }
}))

const tileCount = computed(() => peerTiles.value.length + 1)
const sharer = computed(() => peers.value.find((p) => p.screenStream) || null)

// 共有画面があるときは、表示の好みに関係なくそれを大きく映す。
const mode = computed(() => {
  if (sharer.value) return 'screen'
  return prefs.view === 'speaker' && peerTiles.value.length ? 'speaker' : 'gallery'
})

const visibleTiles = computed(() => (prefs.hideSelf && peerTiles.value.length
  ? peerTiles.value
  : [selfTile.value, ...peerTiles.value]))

const mainTile = computed(() => {
  if (mode.value === 'screen') {
    const name = personName(sharer.value.user, t, t('meeting.guest'))
    return { key: 'screen', name, label: t('meeting.share.by', { name }), stream: sharer.value.screenStream, cam: true, contain: true }
  }
  const all = [selfTile.value, ...peerTiles.value]
  return all.find((x) => x.key === pinnedKey.value)
    || peerTiles.value.find((x) => x.key === activeSpeaker.value)
    || peerTiles.value[0]
    || selfTile.value
})

const stripTiles = computed(() => (mode.value === 'screen'
  ? visibleTiles.value
  : visibleTiles.value.filter((x) => x.key !== mainTile.value.key)))

const gridClass = computed(() => {
  const n = visibleTiles.value.length
  if (n <= 1) return 'grid-cols-1 max-w-5xl'
  if (n === 2) return 'grid-cols-1 sm:grid-cols-2'
  return 'grid-cols-2 grid-rows-2'
})

const audioSinks = computed(() => {
  const out = []
  for (const p of peers.value) {
    if (p.cameraStream?.getAudioTracks().length) out.push({ key: 'a' + p.userId, stream: p.cameraStream })
    // 共有するタブ・画面の音（共有した人が「音も共有」を選んだとき）。
    if (p.screenStream?.getAudioTracks().length) out.push({ key: 's' + p.userId, stream: p.screenStream })
  }
  return out
})

const rows = computed(() => {
  const byId = new Map(peers.value.map((p) => [p.userId, p]))
  const order = { in: 0, invited: 1, away: 2, declined: 3, removed: 4 }
  return roster.value.map((p) => {
    const self = p.user_id === auth.user?.id
    const peer = byId.get(p.user_id)
    let status = 'away'
    if (p.removed) status = 'removed'
    else if (self || p.is_live) status = 'in'
    else if (p.state === 'declined') status = 'declined'
    else if (p.state === 'invited') status = 'invited'
    return {
      userId: p.user_id,
      name: personName(p.user, t, t('meeting.guest')),
      self,
      isHost: p.user_id === hostId.value,
      status,
      mic: self ? mediaState.micOn : !!peer?.mic,
      cam: self ? mediaState.camOn : !!peer?.cam,
      hand: self ? hand.value : !!peer?.hand,
      rec: self ? recording.value : !!peer?.rec,
      canRecord: allowedToRecord.value.has(p.user_id),
    }
  }).sort((a, b) => (b.self - a.self) || (order[a.status] - order[b.status]) || a.name.localeCompare(b.name))
})

const inRoomCount = computed(() => peers.value.length + 1)
const chatTargets = computed(() => peers.value.filter((p) => p.chatReady)
  .map((p) => ({ userId: p.userId, name: personName(p.user, t, t('meeting.guest')) })))
const recordingPeer = computed(() => {
  const p = peers.value.find((x) => x.rec)
  return p ? personName(p.user, t, t('meeting.guest')) : ''
})

const waitingRows = computed(() => rows.value.filter((r) => !r.self && r.status !== 'in' && r.status !== 'removed'))
const canRingAgain = computed(() => waitingRows.value.length > 0)
const waitingText = computed(() => {
  const names = waitingRows.value.filter((r) => r.status === 'invited').map((r) => r.name)
  return names.length
    ? t('meeting.waitingFor', { names: names.join(t('meeting.nameJoin')) })
    : t('meeting.waiting')
})

// ------------------------------------------------------------------ 起動

onMounted(boot)

async function boot() {
  document.addEventListener('keydown', onKeydown)
  document.addEventListener('keyup', onKeyup)
  window.addEventListener('blur', endPushToTalk)
  window.addEventListener('pagehide', onPageHide)
  document.addEventListener('visibilitychange', onVisibility)
  document.addEventListener('fullscreenchange', onFullscreenChange)

  // カメラとマイクは、安全なコンテキスト（HTTPS か localhost）でしか使えない。
  // 平文 HTTP で開いたときに「カメラが壊れた」と誤解されないよう、先に切り分ける。
  if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
    fatal.value = { title: t('meeting.error.insecureTitle'), detail: t('meeting.error.insecureDetail') }
    phase.value = 'error'
    return
  }

  try {
    const { data } = await api.get(`/calls/${callId}`)
    call.value = data.data
  } catch {
    fatal.value = { title: t('meeting.error.notFoundTitle'), detail: t('meeting.error.notFoundDetail') }
    phase.value = 'error'
    return
  }
  if (torn) return

  if (call.value.status === 'ended' || call.value.status === 'cancelled') {
    endReason.value = call.value.status
    phase.value = 'ended'
    return
  }

  levels = new AudioLevels({ onLevels })
  media = new LocalMedia({ onTracks, onState })

  await media.init({
    mic: true,
    cam: prefs.startCam,
    micId: prefs.micId,
    camId: prefs.camId,
    effect: prefs.effect,
    blurPx: prefs.blurPx,
  })
  if (torn) return
  if (!prefs.startMic) await media.setMicOn(false)

  await refreshDevices()
  navigator.mediaDevices.addEventListener?.('devicechange', refreshDevices)

  if (route.query.go === '1') {
    await join()
  } else {
    phase.value = 'lobby'
    syncAudioGraph()
    startLobbyPolling()
  }
}

async function refreshDevices() {
  devices.value = await listDevices()
}

/** 待合にいる間、誰が入っているか・終わっていないかを見直す。 */
function startLobbyPolling() {
  stopLobbyPolling()
  lobbyTimer = setInterval(async () => {
    if (phase.value !== 'lobby' || joining.value || document.visibilityState !== 'visible') return
    try {
      const { data } = await api.get(`/calls/${callId}`)
      call.value = data.data
      if (data.data.status === 'ended' || data.data.status === 'cancelled') {
        endReason.value = data.data.status
        teardown()
        phase.value = 'ended'
      }
    } catch { /* 次の周期で見直す */ }
  }, 5000)
}

function stopLobbyPolling() {
  clearInterval(lobbyTimer)
  lobbyTimer = null
}

// ------------------------------------------------------- マイクとカメラ

function onTracks({ audio, video }) {
  localPreview.value = video ? new MediaStream([video]) : null
  if (session) {
    if (session.audioTrack !== audio) session.setAudioTrack(audio)
    if (session.videoTrack !== video) session.setVideoTrack(video)
  }
  syncAudioGraph()
}

function onState(snapshot) {
  const micChanged = snapshot.micOn !== mediaState.micOn
  Object.assign(mediaState, snapshot)
  if (micChanged) session?.announceState()
}

async function toggleMic() {
  if (!media) return
  const on = await media.setMicOn(!mediaState.micOn)
  if (!on && mediaState.micError && phase.value === 'room') toast(t('meeting.deviceError.mic.' + mediaState.micError))
  refreshDevices()
}

async function toggleCam() {
  if (!media) return
  const on = await media.setCamOn(!mediaState.camOn)
  if (!on && mediaState.camError && phase.value === 'room') toast(t('meeting.deviceError.cam.' + mediaState.camError))
  refreshDevices()
}

async function selectMic(id) {
  await media?.selectMic(id)
  setPref({ micId: id })
  refreshDevices()
}

async function selectCam(id) {
  await media?.selectCam(id)
  setPref({ camId: id })
  refreshDevices()
}

function selectSpeaker(id) {
  setPref({ speakerId: id })
}

function flipCamera() {
  media?.flipCamera()
}

function testSpeaker() {
  levels?.testTone(prefs.speakerId)
}

async function setEffect(effect, options = {}) {
  await media?.setEffect(effect, options)
  if (media) saveMeetingPrefs({ effect: media.effect, blurPx: media.blurPx })
}

function setPref(patch) {
  Object.assign(prefs, patch)
  saveMeetingPrefs(patch)
}

function openSettings(tab) {
  menu.value = null
  settingsTab.value = tab
  refreshDevices()
}

// ------------------------------------------------------------ 声の大きさ

function syncAudioGraph() {
  if (!levels) return
  const entries = { self: media?.micRaw || null }
  for (const p of peers.value) entries['peer-' + p.userId] = p.cameraStream?.getAudioTracks()[0] || null
  levels.sync(entries)
  recorder?.syncAudio(recordAudioTracks())
}

function onLevels(current) {
  const at = performance.now()
  selfLevel.value = current.self || 0

  let loudest = null
  let loudestLevel = SPEAK_LEVEL
  for (const [key, level] of Object.entries(current)) {
    if (level > SPEAK_LEVEL) lastLoud[key] = at
    if (key !== 'self' && level > loudestLevel) { loudest = key; loudestLevel = level }
  }

  const next = {}
  let changed = false
  for (const key of Object.keys(current)) {
    // 言葉の切れ目で枠がちらつかないよう、0.6 秒は「話している」のままにする。
    const on = at - (lastLoud[key] ?? -1e9) < 600 && (key !== 'self' || mediaState.micOn)
    next[key] = on
    if (on !== !!speaking.value[key]) changed = true
  }
  if (changed || Object.keys(speaking.value).length !== Object.keys(next).length) speaking.value = next

  // 「話している人」を切り替えるのは、今の人が 1.2 秒黙ってから（相づちのたびに入れ替わらないように）。
  if (loudest && loudest !== activeSpeaker.value) {
    const currentQuiet = at - (lastLoud[activeSpeaker.value] ?? -1e9) > 1200
    if (!activeSpeaker.value || currentQuiet) activeSpeaker.value = loudest
  }

  // ミュートのまま話している。0.6 秒ほど続いたら知らせる（20 秒に 1 回まで）。
  if (phase.value === 'room' && !mediaState.micOn && mediaState.hasMic && !pushToTalk.value && (current.self || 0) > 0.06) {
    mutedTalkTicks++
    if (mutedTalkTicks >= 5 && at - mutedHintAt > 20000) {
      mutedHintAt = at
      mutedHint.value = true
      setTimeout(() => { mutedHint.value = false }, 4500)
    }
  } else {
    mutedTalkTicks = 0
  }
}

// ------------------------------------------------------------------ 入室

async function join() {
  if (joining.value || !media) return
  joining.value = true
  joinError.value = ''
  // 音を扱う部品は、利用者の操作（このボタン）の中で起こす。
  levels?.ensureContext()

  const next = new CallSession({
    callId,
    selfId: auth.user.id,
    hostId: hostId.value,
    handlers: {
      onPeers: onPeersChanged,
      onRoster: (list) => { roster.value = list },
      onCall: onCallUpdate,
      onChat: pushMessage,
      onFile: pushMessage,
      onFileProgress: (p) => {
        // size が 0 のまま割ると Infinity% になる。
        const pct = p.size > 0 ? Math.round((p.received / p.size) * 100) : 0
        transfer.value = { name: p.name, pct }
        if (p.size > 0 && p.received >= p.size) setTimeout(() => { transfer.value = null }, 800)
      },
      onReaction: ({ userId, emoji }) => showReaction('peer-' + userId, emoji),
      onHostCommand,
      onPeerEvent,
      onEnded: onRemoteEnd,
      onScreenShareEnded: () => { sharing.value = false; syncAudioGraph() },
      onWarning: (error, kind) => {
        if (kind === 'file-too-large') toast(t('meeting.warnFileRejected'))
        else if (kind === 'poll-failed') notice.value = t('meeting.warnConnectionLost')
        // 種別なしは一時的な通信断。次の周期で回復するので黙っておく。
      },
    },
  })

  try {
    session = next
    await next.start({ audioTrack: media?.micOut || null, videoTrack: media?.camOut || null })
  } catch (e) {
    session = null
    next.close()
    joinError.value = joinFailure(e)
    joining.value = false
    if (!torn) {
      phase.value = 'lobby'
      syncAudioGraph()
      startLobbyPolling()
    }
    return
  }
  if (torn) { next.leave(); return }

  stopLobbyPolling()
  hasTurn.value = !!next.hasTurn
  primed = true
  joining.value = false
  phase.value = 'room'

  // 次に入るときも、同じ状態（マイク・カメラの入切）で始める。機器が無い・断られたときは覚えない。
  const remember = {}
  if (mediaState.hasMic) remember.startMic = mediaState.micOn
  if (!mediaState.camError) remember.startCam = mediaState.camOn
  setPref(remember)

  clock = setInterval(() => { now.value = Date.now() }, 1000)
  requestWakeLock()
  syncAudioGraph()

  // 「今すぐ開始」の目印は、入ったら外す（再読み込みしたときは、待合から入り直す）。
  if (route.query.go) router.replace({ path: route.path, query: {} })
}

function joinFailure(e) {
  if (e?.response?.data?.view_as) return t('meeting.error.viewAs')
  // デモだけ: ほかの訪問者の部屋には入れない（サーバーが目印を付けて断る。§32-9）。
  if (e?.response?.data?.demo_network) return t('meeting.error.demoNetwork')
  const status = e?.response?.status
  if (status === 409) return t('meeting.error.fullOrOver')
  if (status === 403 || status === 404) return t('meeting.error.notAllowed')
  return t('meeting.error.joinFailed')
}

function onCallUpdate(next) {
  const current = call.value
  if (!current) return
  if (current.started_at !== next.started_at || current.status !== next.status || current.title !== next.title) {
    call.value = { ...current, started_at: next.started_at, status: next.status, title: next.title }
  }
}

function onPeersChanged(list) {
  const before = new Map(peers.value.map((p) => [p.userId, p]))
  const after = new Set(list.map((p) => p.userId))

  if (primed) {
    for (const p of list) {
      if (!before.has(p.userId)) toast(t('meeting.joined', { name: personName(p.user, t, t('meeting.guest')) }))
    }
    for (const [id, p] of before) {
      if (!after.has(id)) toast(t('meeting.leftRoom', { name: personName(p.user, t, t('meeting.guest')) }))
    }
  }

  if (pinnedKey.value?.startsWith('peer-') && !after.has(Number(pinnedKey.value.slice(5)))) pinnedKey.value = null
  if (activeSpeaker.value && !after.has(Number(activeSpeaker.value.slice(5)))) activeSpeaker.value = null

  peers.value = list
  syncAudioGraph()
}

function onPeerEvent({ name, type }) {
  const who = name || t('meeting.guest')
  if (type === 'rec-on') toast(t('meeting.rec.startedBy', { name: who }))
  else if (type === 'rec-off') toast(t('meeting.rec.stoppedBy', { name: who }))
  else if (type === 'hand') toast(t('meeting.react.raisedBy', { name: who }))
}

// ---------------------------------------------------------------- 操作

function toggleMenu(name) {
  menu.value = menu.value === name ? null : name
}

function onRootClick(e) {
  menu.value = null
  levels?.ensureContext()
  // マウスで押したボタンに焦点が残ると、スペースキー（押している間だけミュート解除）がそのボタンを押してしまう。
  // キーボードで操作している人の焦点は動かさない（detail が 0）。
  if (e.detail > 0 && e.target.closest?.('[data-toolbar] button')) document.activeElement?.blur?.()
}

function togglePanel(name) {
  panel.value = panel.value === name ? null : name
  peopleNote.value = ''
  if (panel.value === 'chat') unread.value = 0
}

function togglePin(key) {
  pinnedKey.value = pinnedKey.value === key ? null : key
}

function setView(view) {
  menu.value = null
  pinnedKey.value = null
  setPref({ view })
}

function toggleFullscreen() {
  try {
    if (document.fullscreenElement) document.exitFullscreen()
    else root.value?.requestFullscreen?.()
  } catch { /* 全画面にできない端末（iPhone など）は、そのまま */ }
}

function onFullscreenChange() {
  isFullscreen.value = !!document.fullscreenElement
}

async function toggleScreen() {
  if (!session) return
  try {
    if (sharing.value) {
      await session.stopScreenShare()
      sharing.value = false
    } else {
      // 同時に共有できるのは 1 人。相手の共有を、後から押した人が隠してしまわないように。
      if (sharer.value) {
        toast(t('meeting.share.busy', { name: personName(sharer.value.user, t, t('meeting.guest')) }))
        return
      }
      await session.startScreenShare()
      sharing.value = true
    }
  } catch {
    // 共有の確認で取り消しただけ。状態を合わせるだけでよい。
    sharing.value = !!session?.screenStream
  }
  syncAudioGraph()
}

function react(emoji) {
  menu.value = null
  session?.sendReaction(emoji)
  showReaction('self', emoji)
}

function showReaction(key, emoji) {
  const id = ++reactionSeq
  reactions.value = { ...reactions.value, [key]: { emoji, id } }
  setTimeout(() => {
    if (reactions.value[key]?.id !== id) return
    const next = { ...reactions.value }
    delete next[key]
    reactions.value = next
  }, 5000)
}

function toggleHand() {
  menu.value = null
  hand.value = !hand.value
  session?.setHand(hand.value)
}

// ------------------------------------------------------------ 録画

function toggleRecording() {
  menu.value = null
  if (recording.value) { recorder?.stop('user'); return }
  if (!session) return
  if (!isHost.value && !recAllowed.value) { toast(t('meeting.rec.needPermission')); return }

  const context = levels?.ensureContext()
  if (!context) { toast(t('meeting.rec.unsupported')); return }

  try {
    recorder = new MeetingRecorder({ context, getScene: recordScene, onStop: onRecordingStopped })
    recorder.start()
  } catch {
    recorder = null
    toast(t('meeting.rec.unsupported'))
    return
  }
  recorder.syncAudio(recordAudioTracks())
  recStartedAt.value = Date.now()
  recording.value = true
  // 録画していることは、全員の画面に出す。
  session.setRecording(true)
  toast(t('meeting.rec.started'))
}

function recordScene() {
  const tiles = [selfTile.value, ...peerTiles.value]
    .map((x) => ({ key: x.key, stream: x.stream, name: x.name, cam: x.cam, mic: x.mic, speaking: x.speaking }))
  const share = sharer.value?.screenStream || (sharing.value ? session?.screenStream : null)
  return { main: share ? { stream: share, name: '', contain: true } : null, tiles }
}

function recordAudioTracks() {
  const tracks = { self: media?.micOut || null, selfScreen: session?.screenStream?.getAudioTracks()[0] || null }
  for (const p of peers.value) {
    tracks['p' + p.userId] = p.cameraStream?.getAudioTracks()[0] || null
    tracks['s' + p.userId] = p.screenStream?.getAudioTracks()[0] || null
  }
  return tracks
}

function onRecordingStopped(result) {
  recording.value = false
  recorder = null
  savingRecording.value = false
  session?.setRecording(false)

  if (result.url) {
    recordingFile.value = result
    download(result)
    if (phase.value === 'room') {
      toast(t(result.reason === 'limit' ? 'meeting.rec.limitReached' : 'meeting.rec.saved'), {
        action: () => download(result), actionLabel: t('meeting.rec.saveAgain'), ms: 9000,
      })
    }
  } else if (phase.value === 'room') {
    toast(t('meeting.rec.empty'))
  }

  afterRecording?.()
  afterRecording = null
}

function download({ url, fileName }) {
  const a = document.createElement('a')
  a.href = url
  a.download = fileName
  document.body.appendChild(a)
  a.click()
  a.remove()
}

// ------------------------------------------------------ ホストとのやり取り

function onHostCommand(action) {
  if (action === 'mute') {
    if (mediaState.micOn) { media?.setMicOn(false); toast(t('meeting.hostDid.mutedYou')) }
  } else if (action === 'ask-unmute') {
    // 相手の意思に反してマイクを入れることはしない。お願いを出すだけ。
    if (!mediaState.micOn) askUnmute.value = true
  } else if (action === 'stop-video') {
    if (mediaState.camOn) { media?.setCamOn(false); toast(t('meeting.hostDid.stoppedVideo')) }
  } else if (action === 'lower-hand') {
    if (hand.value) { hand.value = false; session?.setHand(false) }
  } else if (action === 'allow-rec') {
    recAllowed.value = true
    toast(t('meeting.rec.allowed'))
  } else if (action === 'deny-rec') {
    recAllowed.value = false
    if (recording.value) recorder?.stop('revoked')
    toast(t('meeting.rec.denied'))
  }
}

function hostAction(userId, action) {
  if (!session?.hostCommand(userId, action)) { note(t('meeting.people.notReachable')); return }
  if (action === 'allow-rec' || action === 'deny-rec') {
    const next = new Set(allowedToRecord.value)
    if (action === 'allow-rec') next.add(userId)
    else next.delete(userId)
    allowedToRecord.value = next
  }
}

function muteAll() {
  session?.hostCommandAll('mute')
  note(t('meeting.people.mutedAll'))
}

async function ring(userId) {
  if (!session || ringingUser.value !== null) return
  ringingUser.value = userId ?? 0
  try {
    const result = await session.ring(userId ? [userId] : null)
    note(result.rung ? t('meeting.people.rang', { n: result.rung }) : t('meeting.people.rangNone'))
  } catch (e) {
    note(e?.response?.status === 429 ? t('meeting.tooFast') : t('meeting.actionFailed'))
  } finally {
    ringingUser.value = null
  }
}

async function confirmRemove() {
  const row = removing.value
  removing.value = null
  if (!row || !session) return
  try {
    await session.removeParticipant(row.userId)
    note(t('meeting.people.removed', { name: row.name }))
  } catch {
    note(t('meeting.actionFailed'))
  }
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(meetingLink.value)
    panel.value === 'people' ? note(t('meeting.people.linkCopied')) : toast(t('meeting.people.linkCopied'))
  } catch {
    // クリップボードを使えないブラウザでは、ⓘ の中のリンクを手で写してもらう。
    toast(t('meeting.people.linkCopyFailed'))
  }
}

function note(text) {
  peopleNote.value = text
  clearTimeout(noteTimer)
  noteTimer = setTimeout(() => { peopleNote.value = '' }, 5000)
}

// ------------------------------------------------------------ チャット

function pushMessage(m) {
  messages.value.push(m)
  if (m.mine || panel.value === 'chat') return
  unread.value++
  const body = m.fileName ? `📎 ${m.fileName}` : m.text
  toast(`${m.name || t('meeting.guest')}: ${body.length > 60 ? body.slice(0, 60) + '…' : body}`, {
    action: () => togglePanel('chat'), actionLabel: t('meeting.chat.open'),
  })
}

function sendChat({ text, to }) {
  chatError.value = ''
  if (!session?.sendChat(text, to)) chatError.value = t('meeting.chat.notDelivered')
}

async function sendFile({ file, to }) {
  chatError.value = ''
  if (file.size > MAX_FILE_BYTES) { chatError.value = t('meeting.chat.fileTooBig'); return }
  try {
    await session?.sendFile(file, to)
  } catch {
    chatError.value = t('meeting.chat.fileFailed')
  }
}

// ---------------------------------------------------------------- 知らせ

function toast(text, { action = null, actionLabel = '', ms = 4500 } = {}) {
  const id = ++toastSeq
  toasts.value = [...toasts.value.slice(-2), { id, text, action, actionLabel }]
  setTimeout(() => dismissToast(id), ms)
}

function dismissToast(id) {
  toasts.value = toasts.value.filter((x) => x.id !== id)
}

function setAudioRef(key, el) {
  if (el) audioRefs.set(key, el)
  else audioRefs.delete(key)
}

function resumeAudio() {
  audioBlocked.value = false
  levels?.ensureContext()
  for (const el of audioRefs.values()) el.play?.()
}

// ------------------------------------------------------------ キーボード

function onKeydown(e) {
  if (phase.value !== 'room') return

  if (e.key === 'Escape') {
    if (menu.value) menu.value = null
    else if (settingsTab.value) settingsTab.value = null
    return
  }

  // Alt＋文字（Mac は Option）。Alt を押すと文字が化ける配列があるので、キーの位置（code）で見る。
  if (e.altKey && !e.ctrlKey && !e.metaKey) {
    const actions = {
      KeyA: toggleMic,
      KeyV: toggleCam,
      KeyS: () => { if (canShareScreen) toggleScreen() },
      KeyU: () => togglePanel('people'),
      KeyH: () => togglePanel('chat'),
      KeyY: toggleHand,
      KeyR: () => { if (canRecord) toggleRecording() },
      KeyF: toggleFullscreen,
    }
    if (actions[e.code]) {
      e.preventDefault()
      actions[e.code]()
    }
    return
  }

  // スペースキーを押している間だけ、ミュートを解除する。文字を打っている最中・ボタンの上では働かせない。
  if (e.code === 'Space' && !e.repeat && !e.ctrlKey && !e.metaKey && !settingsTab.value && !askUnmute.value && !removing.value
    && !e.target.closest?.('input,textarea,select,button,a,[contenteditable],[role="dialog"]')) {
    e.preventDefault()
    if (!mediaState.micOn && mediaState.hasMic) {
      pushToTalk.value = true
      media?.setMicOn(true)
    }
  }
}

function onKeyup(e) {
  if (e.code === 'Space') endPushToTalk()
}

function endPushToTalk() {
  if (!pushToTalk.value) return
  pushToTalk.value = false
  media?.setMicOn(false)
}

// ------------------------------------------------------------ 画面を保つ

async function requestWakeLock() {
  // 話を聞いているだけの間に、画面が消えて接続が切れないように。
  try { wakeLock = await navigator.wakeLock?.request('screen') } catch { wakeLock = null }
}

function onVisibility() {
  if (document.visibilityState === 'visible' && phase.value === 'room' && (!wakeLock || wakeLock.released)) requestWakeLock()
}

function onPageHide() {
  // タブを閉じる・再読み込み。相手の名簿からすぐ消えるように、退出だけ知らせる。
  session?.leaveOnUnload()
}

// ------------------------------------------------------------------ 終了

/** 相手が終わらせた・外された・参加できなくなった。 */
function onRemoteEnd(status) {
  endReason.value = ['kicked', 'gone', 'cancelled'].includes(status) ? status : 'ended'
  teardown({ notify: false })
  phase.value = 'ended'
}

async function leave({ end = false } = {}) {
  menu.value = null
  endReason.value = end ? 'endedByMe' : 'left'
  const hadRecording = recording.value
  await teardown({ notify: true, end })

  // 録画があるときだけ、保存し直せる画面に残る。無ければ、元のやり取りへ戻る。
  if (hadRecording || recordingFile.value) phase.value = 'ended'
  else goBack()
}

async function teardown({ notify = true, end = false } = {}) {
  if (torn) return
  torn = true

  clearInterval(clock)
  stopLobbyPolling()
  clearTimeout(noteTimer)
  navigator.mediaDevices?.removeEventListener?.('devicechange', refreshDevices)
  try { wakeLock?.release?.() } catch { /* もう放してある */ }
  if (document.fullscreenElement) { try { document.exitFullscreen() } catch { /* そのまま */ } }

  // 録画の最後の 1 かたまりを書き終えてから、音の部品を閉じる（先に閉じると、終わりが欠ける）。
  const closeAudio = () => { levels?.stop(); levels = null }
  if (recorder && recording.value) {
    savingRecording.value = true
    afterRecording = closeAudio
    recorder.stop('leave')
    setTimeout(closeAudio, 5000)
  } else {
    closeAudio()
  }

  const current = session
  session = null
  if (current) {
    if (notify) await current.leave({ end })
    else current.close()
  }

  media?.stop()
  media = null
  localPreview.value = null
  peers.value = []
  panel.value = null
  settingsTab.value = null
  askUnmute.value = false
  removing.value = null
}

function goBack() {
  router.replace(channelPath(call.value?.channel))
}

function rejoin() {
  // 作り直すのが一番確実（機器の許可・接続・録画の状態を全部まっさらにして、待合から）。
  window.location.assign(meetingPath(callId))
}

onBeforeRouteLeave(() => { teardown() })

onBeforeUnmount(() => {
  teardown()
  document.removeEventListener('keydown', onKeydown)
  document.removeEventListener('keyup', onKeyup)
  window.removeEventListener('blur', endPushToTalk)
  window.removeEventListener('pagehide', onPageHide)
  document.removeEventListener('visibilitychange', onVisibility)
  document.removeEventListener('fullscreenchange', onFullscreenChange)
})
</script>
