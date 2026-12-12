/**
 * assets/js/ymdep-live.js — YEI Live Classroom WebRTC & Presence Client
 * =====================================================================
 * Connects all authorized participants inside ONE active session room over
 * WebRTC P2P mesh with PHP/MySQL polling signalling, independent screen-share
 * track delivery, ICE buffering, late-joiner negotiation, and live roster/chat.
 */
(function () {
  'use strict';

  var BOOT = window.YMDEP_BOOT || {};
  var MATERIALS = window.YMDEP_MATERIALS || [];
  if (!BOOT.sessionId) return;

  var el = {
    root:         document.getElementById('classroomRoot'),
    self:         document.getElementById('selfVideo'),
    selfPip:      document.getElementById('selfPipBox'),
    screen:       document.getElementById('screenVideo'),
    screenIdle:   document.getElementById('screenIdle'),
    screenBanner: document.getElementById('screenBanner'),
    screenBannerTx: document.getElementById('screenBannerText'),
    peerStrip:    document.getElementById('peerStrip'),
    camNote:      document.getElementById('camNote'),
    fsWarn:       document.getElementById('fsExitWarn'),
    btnFsReturn:  document.getElementById('btnFsReturn'),
    btnMute:      document.getElementById('btnMute'),
    btnCam:       document.getElementById('btnCamToggle'),
    btnCamBack:   document.getElementById('btnCamBack'),
    btnShare:     document.getElementById('btnShare'),
    btnFs:        document.getElementById('btnFullscreen'),
    btnLeave:     document.getElementById('btnLeave'),
    btnEnd:       document.getElementById('btnEnd'),
    btnOpenMat:   document.getElementById('btnOpenMat'),
    btnCloseMat:  document.getElementById('btnCloseMat'),
    matBox:       document.getElementById('materialBox'),
    matFrame:     document.getElementById('materialFrame'),
    roster:       document.getElementById('rosterBox'),
    rosterCnt:    document.getElementById('rosterCount'),
    mobileRoster: document.getElementById('mobileRosterBadge'),
    msgBox:       document.getElementById('msgBox'),
    msgIdle:      document.getElementById('msgIdle'),
    msgForm:      document.getElementById('msgForm'),
    msgBody:      document.getElementById('msgBody'),
    msgKind:      document.getElementById('msgKind'),
    msgErr:       document.getElementById('msgErr'),
    statusBadge:  document.getElementById('liveStatusBadge'),
    connBadge:    document.getElementById('connStatusBadge'),
    panelRoster:  document.getElementById('panelRoster'),
    panelChat:    document.getElementById('panelChat')
  };

  var ICE = {
    iceServers: [
      { urls: 'stun:stun.l.google.com:19302' },
      { urls: 'stun:stun1.l.google.com:19302' }
    ]
  };

  var peers = {};             // uid -> { pc, makingOffer, ignoreOffer, iceQueue[], screenSender, camStream, screenStream }
  var localStream = null;
  var screenStream = null;
  var camOn = true;
  var micOn = false;
  var lastSignalId = 0;
  var lastMessageId = 0;
  var isPresenter = !!BOOT.isPresenter;
  var canEnd = !!BOOT.canEnd;
  var myId = Number(BOOT.userId);
  var remoteScreenMeta = null; // { presenterId, streamId, trackId }
  var isLeaving = false;

  function post(action, data) {
    var body = new URLSearchParams();
    body.set('action', action);
    body.set('session_id', String(BOOT.sessionId));
    body.set('csrf_token', BOOT.csrf);
    Object.keys(data || {}).forEach(function (k) { body.set(k, String(data[k])); });

    return fetch(BOOT.api, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest'
      },
      credentials: 'same-origin',
      body: body.toString()
    }).then(function (r) { return r.json(); });
  }

  function get(action, params) {
    var qs = new URLSearchParams();
    qs.set('action', action);
    Object.keys(params || {}).forEach(function (k) { qs.set(k, String(params[k])); });
    return fetch(BOOT.api + '?' + qs.toString(), {
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin'
    }).then(function (r) { return r.json(); });
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function setConnBadge(state, label) {
    if (!el.connBadge) return;
    el.connBadge.classList.remove('is-connected', 'is-reconnecting');
    if (state === 'connected') el.connBadge.classList.add('is-connected');
    else if (state === 'reconnecting') el.connBadge.classList.add('is-reconnecting');
    var span = el.connBadge.querySelector('span');
    if (span) span.textContent = label;
  }

  function refreshConnectionSummary() {
    var uids = Object.keys(peers);
    if (!uids.length) {
      setConnBadge('connected', 'Room Ready');
      return;
    }
    var connected = 0;
    var failed = 0;
    uids.forEach(function (uid) {
      var st = peers[uid].pc.connectionState;
      if (st === 'connected') connected++;
      else if (st === 'failed' || st === 'disconnected') failed++;
    });
    if (connected > 0) setConnBadge('connected', 'Connected (' + connected + ')');
    else if (failed > 0) setConnBadge('reconnecting', 'Reconnecting...');
    else setConnBadge('connecting', 'Connecting...');
  }

  // ── Mobile Panel Tabs ───────────────────────────────────────────────────
  document.querySelectorAll('[data-mobile-panel]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = btn.getAttribute('data-mobile-panel');
      document.querySelectorAll('[data-mobile-panel]').forEach(function (b) {
        var active = b.getAttribute('data-mobile-panel') === target;
        b.classList.toggle('btn-primary', active);
        b.classList.toggle('btn-outline-light', !active);
      });
      if (el.panelRoster) el.panelRoster.classList.toggle('is-mobile-hidden', target !== 'roster');
      if (el.panelChat)   el.panelChat.classList.toggle('is-mobile-hidden', target !== 'chat');
    });
  });

  // ── Fullscreen Controls & Exit Warning ──────────────────────────────────
  function requestClassroomFullscreen() {
    var target = el.root || document.documentElement;
    if (document.fullscreenElement) {
      if (document.exitFullscreen) document.exitFullscreen().catch(function () {});
      return;
    }
    if (target.requestFullscreen) {
      target.requestFullscreen().catch(function () {});
    }
  }
  if (el.btnFs) el.btnFs.addEventListener('click', requestClassroomFullscreen);
  if (el.btnFsReturn) el.btnFsReturn.addEventListener('click', requestClassroomFullscreen);

  var enteredFsOnce = false;
  document.addEventListener('fullscreenchange', function () {
    var inFs = !!document.fullscreenElement;
    if (inFs) {
      enteredFsOnce = true;
      if (el.fsWarn) { el.fsWarn.classList.add('d-none'); el.fsWarn.classList.remove('d-flex'); }
      if (el.btnFs) el.btnFs.innerHTML = '<i class="fa fa-compress me-1"></i><span>Exit Fullscreen</span>';
    } else {
      if (enteredFsOnce && el.fsWarn) {
        el.fsWarn.classList.remove('d-none');
        el.fsWarn.classList.add('d-flex');
      }
      if (el.btnFs) el.btnFs.innerHTML = '<i class="fa fa-expand me-1"></i><span>Fullscreen</span>';
    }
  });

  // ── Local Media (camera required when permitted, mic starts muted) ──────
  function updateMicUi() {
    if (!el.btnMute) return;
    el.btnMute.innerHTML = micOn
      ? '<i class="fa fa-microphone me-1"></i><span>Mic On</span>'
      : '<i class="fa fa-microphone-slash me-1"></i><span>Unmute Mic</span>';
    el.btnMute.classList.toggle('btn-success', micOn);
    el.btnMute.classList.toggle('btn-outline-light', !micOn);
  }

  function updateCamUi() {
    if (!el.btnCam) return;
    el.btnCam.innerHTML = camOn
      ? '<i class="fa fa-video me-1"></i><span>Camera On</span>'
      : '<i class="fa fa-video-slash me-1"></i><span>Camera Off</span>';
    el.btnCam.classList.toggle('btn-success', camOn);
    el.btnCam.classList.toggle('btn-outline-warning', !camOn);
    if (el.camNote) {
      el.camNote.classList.toggle('d-none', camOn);
      el.camNote.classList.toggle('d-flex', !camOn);
    }
  }

  function startLocalMedia() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      camOn = false;
      updateCamUi();
      return Promise.resolve(null);
    }
    return navigator.mediaDevices.getUserMedia({ video: true, audio: true })
      .then(function (stream) {
        localStream = stream;
        stream.getAudioTracks().forEach(function (t) { t.enabled = false; });
        micOn = false;
        camOn = stream.getVideoTracks().some(function (t) { return t.enabled; });
        if (el.self) el.self.srcObject = stream;
        updateMicUi();
        updateCamUi();
        return stream;
      })
      .catch(function () {
        camOn = false;
        micOn = false;
        if (el.selfPip) el.selfPip.style.display = 'none';
        updateMicUi();
        updateCamUi();
        return null;
      });
  }

  if (el.btnMute) {
    el.btnMute.addEventListener('click', function () {
      if (!localStream) return;
      var tracks = localStream.getAudioTracks();
      if (!tracks.length) return;
      micOn = !micOn;
      tracks.forEach(function (t) { t.enabled = micOn; });
      updateMicUi();
      announce();
    });
  }

  function setCamera(on) {
    if (!localStream) return;
    camOn = !!on;
    localStream.getVideoTracks().forEach(function (t) { t.enabled = camOn; });
    updateCamUi();
    announce();
  }

  if (el.btnCam) {
    el.btnCam.addEventListener('click', function () { setCamera(!camOn); });
  }
  if (el.btnCamBack) {
    el.btnCamBack.addEventListener('click', function () { setCamera(true); });
  }

  // ── WebRTC P2P Signalling & Real Screen-Share Distribution ──────────────
  function sendSignal(toUser, kind, payload) {
    return post('signal', {
      to_user: toUser,
      kind: kind,
      payload: JSON.stringify(payload || {})
    }).catch(function () {});
  }

  function ensurePeerTile(userId, displayName) {
    if (!el.peerStrip) return null;
    el.peerStrip.classList.remove('d-none');
    var host = document.getElementById('peerTile-' + userId);
    if (host) {
      if (displayName) {
        var lbl = host.querySelector('.yei-cr-peer-name');
        if (lbl) lbl.textContent = displayName;
      }
      return host;
    }
    host = document.createElement('div');
    host.id = 'peerTile-' + userId;
    host.className = 'yei-cr-peer-tile';

    var v = document.createElement('video');
    v.autoplay = true;
    v.playsInline = true;
    v.muted = false;
    v.setAttribute('data-peer-cam', String(userId));

    var cap = document.createElement('div');
    cap.className = 'yei-cr-peer-name';
    cap.textContent = displayName || ('Participant #' + userId);

    host.appendChild(v);
    host.appendChild(cap);
    el.peerStrip.appendChild(host);
    return host;
  }

  function removePeer(userId) {
    var entry = peers[userId];
    if (entry) {
      try { entry.pc.close(); } catch (e) {}
      delete peers[userId];
    }
    var tile = document.getElementById('peerTile-' + userId);
    if (tile) tile.remove();
    if (el.peerStrip && !el.peerStrip.children.length) {
      el.peerStrip.classList.add('d-none');
    }
    if (remoteScreenMeta && Number(remoteScreenMeta.presenterId) === Number(userId)) {
      clearRemoteScreenStage();
    }
    refreshConnectionSummary();
  }

  function showRemoteScreenStream(stream, presenterName) {
    if (!stream || !el.screen) return;
    el.screen.srcObject = stream;
    el.screen.style.display = 'block';
    if (el.screenIdle) el.screenIdle.style.display = 'none';
    if (el.screenBanner) {
      el.screenBanner.classList.remove('d-none');
      if (el.screenBannerTx) {
        el.screenBannerTx.textContent = (presenterName ? presenterName + ' is sharing screen' : 'Screen Sharing Active');
      }
    }
  }

  function clearRemoteScreenStage() {
    if (screenStream) return; // local presenter still sharing
    remoteScreenMeta = null;
    if (el.screen) {
      el.screen.srcObject = null;
      el.screen.style.display = 'none';
    }
    if (el.screenIdle) el.screenIdle.style.display = '';
    if (el.screenBanner) el.screenBanner.classList.add('d-none');
  }

  function matchesRemoteScreen(uid, track, stream) {
    if (!remoteScreenMeta) return false;
    if (Number(remoteScreenMeta.presenterId) !== Number(uid)) return false;
    if (remoteScreenMeta.trackId && track && track.id === remoteScreenMeta.trackId) return true;
    if (remoteScreenMeta.streamId && stream && stream.id === remoteScreenMeta.streamId) return true;
    return false;
  }

  function flushIceQueue(uid, entry) {
    if (!entry.pc.remoteDescription || !entry.iceQueue.length) return;
    var queued = entry.iceQueue.splice(0, entry.iceQueue.length);
    queued.forEach(function (cand) {
      entry.pc.addIceCandidate(new RTCIceCandidate(cand)).catch(function () {});
    });
  }

  function attachScreenTrackToPeer(uid, entry) {
    if (!screenStream) return;
    var screenTrack = screenStream.getVideoTracks()[0];
    if (!screenTrack) return;
    try {
      if (entry.screenSender) {
        entry.screenSender.replaceTrack(screenTrack).catch(function () {});
      } else {
        entry.screenSender = entry.pc.addTrack(screenTrack, screenStream);
      }
      sendSignal(uid, 'screen', {
        presenterId: myId,
        streamId: screenStream.id,
        trackId: screenTrack.id
      });
    } catch (e) {}
  }

  function makeOffer(userId, entry) {
    if (!entry || entry.makingOffer) return Promise.resolve();
    entry.makingOffer = true;
    return entry.pc.createOffer()
      .then(function (offer) {
        if (entry.pc.signalingState !== 'stable') return null;
        return entry.pc.setLocalDescription(offer).then(function () { return offer; });
      })
      .then(function (offer) {
        if (!offer) return;
        return sendSignal(userId, 'offer', { sdp: offer.sdp, type: offer.type });
      })
      .catch(function () {})
      .finally(function () { entry.makingOffer = false; });
  }

  function ensurePeer(userId, initiator) {
    userId = Number(userId);
    if (peers[userId]) return peers[userId];

    var pc = new RTCPeerConnection(ICE);
    var entry = {
      pc: pc,
      makingOffer: false,
      ignoreOffer: false,
      polite: myId < userId,
      iceQueue: [],
      screenSender: null,
      tracksByStream: {}
    };
    peers[userId] = entry;

    if (localStream) {
      localStream.getTracks().forEach(function (t) { pc.addTrack(t, localStream); });
    }
    if (screenStream) {
      var st = screenStream.getVideoTracks()[0];
      if (st) {
        entry.screenSender = pc.addTrack(st, screenStream);
        sendSignal(userId, 'screen', {
          presenterId: myId,
          streamId: screenStream.id,
          trackId: st.id
        });
      }
    }

    pc.onnegotiationneeded = function () {
      // Trigger offer cleanly when local tracks are added/removed dynamically (e.g. Share Screen)
      makeOffer(userId, entry);
    };

    pc.ontrack = function (ev) {
      var stream = (ev.streams && ev.streams[0]) ? ev.streams[0] : new MediaStream([ev.track]);
      entry.tracksByStream[stream.id] = stream;

      if (matchesRemoteScreen(userId, ev.track, stream)) {
        showRemoteScreenStream(stream, BOOT.leader);
        ev.track.addEventListener('ended', function () {
          if (remoteScreenMeta && Number(remoteScreenMeta.presenterId) === userId) {
            clearRemoteScreenStage();
          }
        });
        return;
      }

      // Regular camera / audio stream
      var tile = ensurePeerTile(userId);
      if (tile) {
        var v = tile.querySelector('video');
        if (v) v.srcObject = stream;
      }
    };

    pc.onicecandidate = function (ev) {
      if (!ev.candidate) return;
      var c = ev.candidate;
      sendSignal(userId, 'ice', {
        candidate: c.candidate,
        sdpMid: c.sdpMid,
        sdpMLineIndex: c.sdpMLineIndex
      });
    };

    pc.onconnectionstatechange = function () {
      refreshConnectionSummary();
      if (pc.connectionState === 'failed' || pc.connectionState === 'closed') {
        removePeer(userId);
      }
    };

    if (initiator) {
      makeOffer(userId, entry);
    }
    refreshConnectionSummary();
    return entry;
  }

  function handleSignal(msg) {
    var from = Number(msg.from || 0);
    if (!from || from === myId) return;

    if (msg.kind === 'bye') {
      removePeer(from);
      return;
    }

    var entry = ensurePeer(from, false);
    var pc = entry.pc;
    var payload = msg.payload || {};

    if (msg.kind === 'offer') {
      var offerCollision = (entry.makingOffer || pc.signalingState !== 'stable');
      entry.ignoreOffer = (!entry.polite && offerCollision);
      if (entry.ignoreOffer) return;

      var ready = Promise.resolve();
      if (offerCollision && entry.polite) {
        ready = pc.setLocalDescription({ type: 'rollback' }).catch(function () {});
      }
      ready
        .then(function () {
          return pc.setRemoteDescription({ type: 'offer', sdp: payload.sdp });
        })
        .then(function () {
          flushIceQueue(from, entry);
          return pc.createAnswer();
        })
        .then(function (answer) {
          return pc.setLocalDescription(answer).then(function () { return answer; });
        })
        .then(function (answer) {
          return sendSignal(from, 'answer', { sdp: answer.sdp, type: answer.type });
        })
        .catch(function () {});

    } else if (msg.kind === 'answer') {
      if (pc.signalingState === 'have-local-offer') {
        pc.setRemoteDescription({ type: 'answer', sdp: payload.sdp })
          .then(function () { flushIceQueue(from, entry); })
          .catch(function () {});
      }

    } else if (msg.kind === 'ice') {
      if (!payload || !payload.candidate) return;
      if (pc.remoteDescription) {
        pc.addIceCandidate(new RTCIceCandidate(payload)).catch(function () {});
      } else {
        entry.iceQueue.push(payload);
      }

    } else if (msg.kind === 'screen') {
      remoteScreenMeta = {
        presenterId: Number(payload.presenterId || from),
        streamId: payload.streamId || '',
        trackId: payload.trackId || ''
      };
      // Check if track already arrived slightly ahead of signal
      var matched = null;
      if (remoteScreenMeta.streamId && entry.tracksByStream[remoteScreenMeta.streamId]) {
        matched = entry.tracksByStream[remoteScreenMeta.streamId];
      } else {
        pc.getReceivers().forEach(function (rec) {
          if (rec.track && remoteScreenMeta.trackId && rec.track.id === remoteScreenMeta.trackId) {
            matched = new MediaStream([rec.track]);
          }
        });
      }
      if (matched) {
        showRemoteScreenStream(matched, BOOT.leader);
        // Ensure presenter peerTile keeps their camera stream rather than staying stuck on screen stream
        var tile = document.getElementById('peerTile-' + from);
        if (tile) {
          var v = tile.querySelector('video');
          if (v && v.srcObject === matched) {
            var alt = null;
            Object.keys(entry.tracksByStream).forEach(function (sid) {
              if (sid !== remoteScreenMeta.streamId) alt = entry.tracksByStream[sid];
            });
            v.srcObject = alt;
          }
        }
      }

    } else if (msg.kind === 'screen-stop') {
      if (!remoteScreenMeta || Number(remoteScreenMeta.presenterId) === from) {
        clearRemoteScreenStage();
      }
    }
  }

  // ── Presenter Screen Sharing ────────────────────────────────────────────
  if (el.btnShare) {
    el.btnShare.addEventListener('click', function () {
      if (screenStream) { stopShare(); return; }
      if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
        window.alert('This browser does not support screen sharing. Please use a modern desktop Chrome, Edge, or Firefox browser.');
        return;
      }
      navigator.mediaDevices.getDisplayMedia({ video: true, audio: false })
        .then(function (stream) {
          screenStream = stream;
          var screenTrack = stream.getVideoTracks()[0];
          if (!screenTrack) return;

          showRemoteScreenStream(stream, 'You');

          Object.keys(peers).forEach(function (uid) {
            var entry = peers[uid];
            attachScreenTrackToPeer(Number(uid), entry);
            makeOffer(Number(uid), entry);
          });

          el.btnShare.innerHTML = '<i class="fa fa-stop me-1"></i><span>Stop Sharing</span>';
          el.btnShare.classList.remove('btn-primary');
          el.btnShare.classList.add('btn-danger');
          announce();

          screenTrack.addEventListener('ended', stopShare);
        })
        .catch(function () {
          // User cancelled permission dialog — leave existing state intact
        });
    });
  }

  function stopShare() {
    if (!screenStream) return;
    Object.keys(peers).forEach(function (uid) {
      var entry = peers[uid];
      if (entry && entry.screenSender) {
        try { entry.pc.removeTrack(entry.screenSender); } catch (e) {}
        entry.screenSender = null;
        makeOffer(Number(uid), entry);
      }
      sendSignal(Number(uid), 'screen-stop', {});
    });

    screenStream.getTracks().forEach(function (t) { t.stop(); });
    screenStream = null;
    if (el.btnShare) {
      el.btnShare.innerHTML = '<i class="fa fa-desktop me-1"></i><span>Share Screen</span>';
      el.btnShare.classList.add('btn-primary');
      el.btnShare.classList.remove('btn-danger');
    }
    clearRemoteScreenStage();
    announce();
  }

  // ── Roster + Moderation ─────────────────────────────────────────────────
  function avatarUrl(person) {
    if (person && person.avatar) {
      return BOOT.base + '/uploads/avatars/' + encodeURIComponent(person.avatar);
    }
    var initials = ((person && person.first_name ? person.first_name[0] : '') +
                    (person && person.last_name  ? person.last_name[0]  : '')).toUpperCase() || 'YE';
    return 'data:image/svg+xml;base64,' + btoa(
      '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 96 96">' +
      '<rect width="96" height="96" fill="#2E75B6"/>' +
      '<circle cx="48" cy="36" r="16" fill="#fff" fill-opacity=".9"/>' +
      '<path d="M16 96c0-17.7 14.3-32 32-32s32 14.3 32 32z" fill="#fff" fill-opacity=".9"/>' +
      '<text x="48" y="58" text-anchor="middle" font-size="22" font-weight="700" ' +
      'font-family="Arial" fill="#1F3864">' + initials.replace(/[^A-Z0-9]/g, '') + '</text></svg>');
  }

  function renderRoster(roster, onlineCount) {
    if (!roster || !roster.length) {
      el.roster.innerHTML = '<p class="text-muted small text-center py-3 mb-0">No attendees in the room yet.</p>';
      el.rosterCnt.textContent = '0';
      if (el.mobileRoster) el.mobileRoster.textContent = '0';
      return;
    }
    var countText = (typeof onlineCount === 'number' && onlineCount > 0) ? String(onlineCount) : String(roster.length);
    el.rosterCnt.textContent = countText;
    if (el.mobileRoster) el.mobileRoster.textContent = countText;

    var html = '';
    roster.forEach(function (p) {
      var name = (p.first_name + ' ' + p.last_name).trim();
      var roleLabel = String(p.role_slug || 'member').replace(/_/g, ' ');
      var tile = document.getElementById('peerTile-' + p.user_id);
      if (tile) {
        var lbl = tile.querySelector('.yei-cr-peer-name');
        if (lbl) lbl.textContent = name;
      }
      var statusDot = p.is_online
        ? '<i class="fa fa-circle text-success me-1" style="font-size:.55rem;" title="Online"></i>'
        : '<i class="fa fa-circle text-secondary opacity-50 me-1" style="font-size:.55rem;" title="Offline"></i>';
      var micIcon = p.mic_on
        ? '<i class="fa fa-microphone text-success" title="Mic unmuted"></i>'
        : '<i class="fa fa-microphone-slash text-muted" title="Mic muted"></i>';
      var camIcon = p.cam_on
        ? '<i class="fa fa-video text-primary" title="Camera on"></i>'
        : '<i class="fa fa-video-slash text-warning" title="Camera off"></i>';

      html += '<div class="d-flex align-items-center gap-2 py-2 border-bottom">'
            +   '<img src="' + esc(avatarUrl(p)) + '" class="rounded-circle flex-shrink-0" width="30" height="30" alt="">'
            +   '<div class="flex-grow-1 min-w-0">'
            +     '<div class="fw-semibold small text-truncate">' + statusDot + esc(name) + '</div>'
            +     '<div class="text-muted text-capitalize" style="font-size:.72rem;">' + esc(roleLabel) + '</div>'
            +   '</div>'
            +   '<div class="d-flex align-items-center gap-2 small flex-shrink-0">'
            +     (p.is_sharing ? '<span class="badge bg-info text-dark" style="font-size:.65rem;">Sharing</span>' : '')
            +     (p.is_host ? '<span class="badge bg-warning text-dark" style="font-size:.65rem;">Host</span>' : '')
            +     micIcon + camIcon
            +     (isPresenter && p.user_id !== myId && !p.is_host
                    ? '<button type="button" class="btn btn-sm btn-link text-danger p-0 ms-1" data-remove-user="' + p.user_id + '" title="Remove attendee"><i class="fa fa-user-xmark"></i></button>'
                    : '')
            +   '</div>'
            + '</div>';
    });
    el.roster.innerHTML = html;

    if (isPresenter) {
      el.roster.querySelectorAll('[data-remove-user]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var targetId = Number(btn.getAttribute('data-remove-user'));
          if (!targetId) return;
          if (!window.confirm('Remove this attendee from the live classroom?')) return;
          post('moderate', { mod_action: 'remove', target_user_id: targetId }).then(function (r) {
            if (r && r.ok) {
              removePeer(targetId);
              announce();
            } else {
              window.alert((r && r.error) ? r.error : 'Moderation action failed.');
            }
          });
        });
      });
    }
  }

  // ── Discussion Panel ────────────────────────────────────────────────────
  function renderMessages(list) {
    if (!list || !list.length) return;
    if (el.msgIdle) el.msgIdle.remove();

    list.forEach(function (m) {
      if (document.getElementById('msg-' + m.id)) return;
      lastMessageId = Math.max(lastMessageId, m.id);

      var name = ((m.first_name || '') + ' ' + (m.last_name || '')).trim();
      var wrap = document.createElement('div');
      wrap.id = 'msg-' + m.id;
      wrap.className = 'd-flex gap-2 mb-2' + (m.parent_id ? ' ps-3' : '');

      var bubble = document.createElement('div');
      bubble.style.cssText = 'flex:1;min-width:0;border:1px solid #e2e8f0;border-radius:10px;padding:7px 9px;background:'
                           + (m.is_presenter ? '#FFFBEB' : '#F8FAFC') + ';';

      var head = document.createElement('div');
      head.className = 'd-flex align-items-center gap-1 mb-1 flex-wrap';
      head.innerHTML =
        '<img src="' + esc(avatarUrl(m)) + '" class="rounded-circle" width="20" height="20" alt="">'
        + '<span class="small fw-semibold">' + esc(name) + '</span>'
        + (m.is_presenter ? ' <span class="badge bg-warning text-dark" style="font-size:.65rem;">Presenter</span>' : '')
        + (m.kind === 'question' ? ' <span class="badge bg-info text-dark" style="font-size:.65rem;">Question</span>' : '')
        + '<span class="text-muted ms-auto" style="font-size:.68rem;">' + esc(String(m.created_at || '').slice(11, 16)) + '</span>';

      var body = document.createElement('div');
      body.className = 'small';
      body.style.overflowWrap = 'anywhere';
      body.textContent = m.is_deleted ? '(message removed)' : String(m.body || '');
      if (m.is_deleted) body.style.fontStyle = 'italic';

      bubble.appendChild(head);
      bubble.appendChild(body);

      if (!m.is_deleted) {
        var actions = document.createElement('div');
        actions.className = 'd-flex gap-2 mt-1';
        var reply = document.createElement('button');
        reply.type = 'button';
        reply.className = 'btn btn-link btn-sm p-0 text-decoration-none';
        reply.style.fontSize = '.75rem';
        reply.textContent = 'Reply';
        reply.addEventListener('click', function () {
          el.msgBody.setAttribute('data-reply-to', String(m.id));
          el.msgBody.setAttribute('placeholder', 'Replying to ' + name + '…');
          el.msgBody.focus();
        });
        actions.appendChild(reply);

        if (isPresenter || Number(m.user_id) === myId) {
          var delBtn = document.createElement('button');
          delBtn.type = 'button';
          delBtn.className = 'btn btn-link btn-sm text-danger p-0 text-decoration-none';
          delBtn.style.fontSize = '.75rem';
          delBtn.textContent = 'Delete';
          delBtn.addEventListener('click', function () {
            post('delete', { message_id: m.id }).then(function (r) {
              if (r && r.ok) {
                body.textContent = '(message removed)';
                body.style.fontStyle = 'italic';
                actions.remove();
              }
            });
          });
          actions.appendChild(delBtn);
        }
        bubble.appendChild(actions);
      }

      wrap.appendChild(bubble);
      el.msgBox.appendChild(wrap);
    });

    el.msgBox.scrollTop = el.msgBox.scrollHeight;
  }

  if (el.msgForm) {
    el.msgForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      el.msgErr.textContent = '';
      var body = el.msgBody.value.trim();
      if (!body) return;

      var payload = {
        body: body,
        kind: el.msgKind.value,
        parent_id: el.msgBody.getAttribute('data-reply-to') || 0
      };
      el.msgBody.value = '';
      el.msgBody.removeAttribute('data-reply-to');
      el.msgBody.setAttribute('placeholder', 'Ask a question or comment…');

      post('post', payload).then(function (r) {
        if (!r || !r.ok) {
          el.msgErr.textContent = (r && r.error) ? r.error : 'Your message could not be sent.';
          return;
        }
        loadMessages();
      }).catch(function () {
        el.msgErr.textContent = 'Network error while sending message.';
      });
    });
  }

  // ── Session Ended / Removal Guards ──────────────────────────────────────
  function handleServerBlock(r) {
    if (!r) return false;
    if (r.removed) {
      isLeaving = true;
      window.alert(r.error || 'You were removed from this session.');
      window.location.href = BOOT.leaveUrl || (BOOT.base + '/dashboard/');
      return true;
    }
    if (r.status === 'ended' || r.code === 'ended') {
      isLeaving = true;
      window.alert('This live session has ended.');
      window.location.href = BOOT.leaveUrl || (BOOT.base + '/dashboard/');
      return true;
    }
    return false;
  }

  // ── Polling Loops ───────────────────────────────────────────────────────
  function loadMessages() {
    return get('messages', { session_id: BOOT.sessionId, since: lastMessageId })
      .then(function (r) {
        if (handleServerBlock(r)) return;
        if (r && r.ok) renderMessages(r.messages);
      })
      .catch(function () {});
  }

  function pollSignals() {
    if (isLeaving) return;
    return post('poll', { since: lastSignalId })
      .then(function (r) {
        if (handleServerBlock(r)) return;
        if (!r || !r.ok) return;
        lastSignalId = r.last_id || lastSignalId;
        (r.signals || []).forEach(handleSignal);
        if (r.status && el.statusBadge) {
          el.statusBadge.textContent = r.status.charAt(0).toUpperCase() + r.status.slice(1);
        }
      })
      .catch(function () {});
  }

  function announce() {
    if (isLeaving) return;
    return post('presence', {
      cam_on: camOn ? '1' : '0',
      mic_on: micOn ? '1' : '0',
      is_sharing: screenStream ? '1' : '0'
    })
      .then(function (r) {
        if (handleServerBlock(r)) return;
        if (!r || !r.ok) return;
        renderRoster(r.roster, r.online_count);
        if (r.me) {
          isPresenter = !!r.me.is_presenter;
          canEnd = !!r.me.can_end;
          if (el.btnShare) el.btnShare.classList.toggle('d-none', !isPresenter);
          if (el.btnEnd)   el.btnEnd.classList.toggle('d-none', !canEnd);
        }

        // Prune dead peers no longer in roster
        var activeIds = {};
        (r.roster || []).forEach(function (p) { activeIds[p.user_id] = true; });
        Object.keys(peers).forEach(function (uid) {
          if (!activeIds[Number(uid)]) removePeer(Number(uid));
        });

        // Connect cleanly to online participants (or all active roster)
        (r.roster || []).forEach(function (p) {
          if (p.user_id === myId || !p.is_online) return;
          if (!peers[p.user_id] && myId < p.user_id) {
            ensurePeer(p.user_id, true);
          } else if (peers[p.user_id] && screenStream && !peers[p.user_id].screenSender) {
            attachScreenTrackToPeer(p.user_id, peers[p.user_id]);
            makeOffer(p.user_id, peers[p.user_id]);
          }
        });
      })
      .catch(function () {});
  }

  // ── Teaching Material Modal/Drawer ──────────────────────────────────────
  if (el.btnOpenMat && el.matBox && el.matFrame) {
    var pdf = MATERIALS.filter(function (m) { return m.ext === 'pdf'; })[0] || MATERIALS[0];
    if (pdf) {
      el.btnOpenMat.addEventListener('click', function () {
        el.matFrame.src = BOOT.materialApi + '?id=' + encodeURIComponent(pdf.id);
        el.matBox.classList.remove('d-none');
      });
    }
  }
  if (el.btnCloseMat && el.matBox) {
    el.btnCloseMat.addEventListener('click', function () {
      el.matBox.classList.add('d-none');
    });
  }

  // ── Leave vs End Meeting Controls ───────────────────────────────────────
  function cleanupTracksAndNotifyLeave() {
    isLeaving = true;
    Object.keys(peers).forEach(function (uid) {
      sendSignal(Number(uid), 'bye', {});
      try { peers[uid].pc.close(); } catch (e) {}
    });
    if (screenStream) screenStream.getTracks().forEach(function (t) { t.stop(); });
    if (localStream)  localStream.getTracks().forEach(function (t) { t.stop(); });
    try {
      var leaveData = new FormData();
      leaveData.append('action', 'leave');
      leaveData.append('session_id', BOOT.sessionId);
      leaveData.append('csrf_token', BOOT.csrf);
      if (navigator.sendBeacon) {
        navigator.sendBeacon(BOOT.api + '?action=leave', leaveData);
      } else {
        fetch(BOOT.api + '?action=leave', { method: 'POST', body: leaveData, keepalive: true });
      }
    } catch (e) {}
  }

  if (el.btnLeave) {
    el.btnLeave.addEventListener('click', function () {
      if (!window.confirm('Leave this live classroom? The session will remain open for other attendees.')) return;
      cleanupTracksAndNotifyLeave();
      setTimeout(function () {
        window.location.href = BOOT.leaveUrl || (BOOT.base + '/dashboard/');
      }, 120);
    });
  }

  if (el.btnEnd) {
    el.btnEnd.addEventListener('click', function () {
      if (!window.confirm('End this live session for ALL participants now?')) return;
      post('end', {}).then(function (r) {
        if (r && r.ok) {
          cleanupTracksAndNotifyLeave();
          window.alert('The live session has ended.');
          window.location.href = BOOT.leaveUrl || (BOOT.base + '/dashboard/');
        } else {
          window.alert((r && r.error) ? r.error : 'The session could not be ended.');
        }
      });
    });
  }

  window.addEventListener('beforeunload', cleanupTracksAndNotifyLeave);

  // ── Boot ────────────────────────────────────────────────────────────────
  startLocalMedia().then(function () {
    setConnBadge('connected', 'Room Ready');
    announce();
    loadMessages();
    pollSignals();
  });

  setInterval(pollSignals, 1500);
  setInterval(announce, 5000);
  setInterval(loadMessages, 3500);

  window.YmdepLive = { peers: peers, version: '2.0' };
})();
