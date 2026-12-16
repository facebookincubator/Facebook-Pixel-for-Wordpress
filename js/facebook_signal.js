/**
 * Copyright (C) 2017-present, Meta, Inc.
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

window.FacebookSignal = window.FacebookSignal || {
  _held: false,
  _releasing: false,
  _releasePromise: null,
  _holdGeneration: 0,
  _requestedState: null,
  _consentProvider: null,
  _nonce: null,
  _pixelInitialized: false,
  _pixelId: null,
  _pixelUserInfo: {},
  _pixelOptions: {},
  _pendingPixelEvents: [],
  _queue: [],
  _config: {},
  _seenEventIds: {},
  _storedEventIds: {},
  _fbclid: (function () {
    try {
      var match = window.location.search.match(/[?&]fbclid=([^&]*)/);
      return match ? decodeURIComponent(match[1]) : null;
    } catch (e) {
      return null;
    }
  })(),

  _readCookie: function (name) {
    try {
      var pairs = (document.cookie || '').split(';');
      for (var i = 0; i < pairs.length; i++) {
        var pair = pairs[i].replace(/^\s+/, '');
        if (pair.indexOf(name + '=') === 0) {
          return decodeURIComponent(pair.substring(name.length + 1));
        }
      }
    } catch (e) {}
    return null;
  },

  // CMP bridges register this before the inline Pixel initialization.
  setConsentProvider: function (provider) {
    this._consentProvider = provider;
  },

  _isConsentDenied: function () {
    if (typeof this._consentProvider !== 'function') {
      return this._config.requiresConsent === true;
    }
    try {
      return this._consentProvider() !== true;
    } catch (e) {
      return true;
    }
  },

  _holdIfConsentDenied: function () {
    if (!this._held && this._isConsentDenied()) {
      this.hold();
    }
  },

  init: function (config) {
    this._config = config || {};

    // A configured CMP's current browser choice wins over both the derived
    // state cookie and any default embedded in cached HTML.
    var cookieState = this._readCookie('wc_facebook_signals_state');
    if (this._consentProvider || this._config.requiresConsent === true) {
      this._held = this._isConsentDenied();
      var state = this._held ? 'held' : 'active';
      if (cookieState !== state) {
        this._setStateCookie(state);
      }
    } else {
      this._held =
        cookieState === 'held' ||
        (cookieState !== 'active' && !!this._config.held);
    }

    // Sync consent immediately so fbevents.js obeys the current state.
    if (typeof fbq === 'function') {
      fbq('consent', this._held ? 'revoke' : 'grant');
    }

    // Ids that belong to this visitor alone are remembered for the session, so
    // a script a page replays on a later load is not queued again. Ids rendered
    // into cacheable markup are never stored: a cached copy repeats them for
    // every visitor and every load.
    var stored = {};
    try {
      var raw = window.sessionStorage.getItem('fbpix_seen_event_ids');
      var parsed = raw ? JSON.parse(raw) : null;
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
        stored = parsed;
      }
    } catch (e) {}
    this._storedEventIds = stored;
    for (var storedId in stored) {
      if (Object.prototype.hasOwnProperty.call(stored, storedId)) {
        this._seenEventIds[storedId] = 1;
      }
    }
  },

  // True when the page HTML is older than the configured threshold, which
  // means it was served from a page cache rather than generated for this
  // request. The age is measured from the moment the browser requested the
  // page, not from when the check runs, so a visitor who generated the page
  // stays fresh however long they take before an event fires, such as
  // granting consent. Pages no cache stores carry no generation time and are
  // never stale.
  isStalePage: function () {
    if (this._config.cacheWarmup === true) {
      return true;
    }
    var generatedAt = this._config.generatedAt;
    var staleAfter = this._config.staleAfter;
    if (!generatedAt || typeof staleAfter !== 'number') {
      return false;
    }
    return (
      Math.floor(this._navigationStart() / 1000) - generatedAt > staleAfter
    );
  },

  // Milliseconds since the epoch at which the browser requested this page.
  _navigationStart: function () {
    try {
      var perf = window.performance;
      if (perf) {
        if (perf.timeOrigin) {
          return perf.timeOrigin;
        }
        if (perf.timing && perf.timing.navigationStart) {
          return perf.timing.navigationStart;
        }
      }
    } catch (e) {}
    return Date.now();
  },

  // Inserts "_c" after the hosting flag in the agent string when the page
  // is stale, e.g. "wordpress_0-6.8-5.2.2" -> "wordpress_0_c-6.8-5.2.2".
  // An agent that already carries the flag is returned unchanged.
  tagAgent: function (agent) {
    if (agent && this.isStalePage()) {
      agent = agent.replace(/(wordpress_[0-7])(?!_c)/, '$1_c');
    }
    return agent;
  },

  initPixel: function (pixelId, userInfo, options) {
    var stale = this.isStalePage();
    this._pixelId = pixelId;
    // Drop embedded user info on cached pages, since it may belong to the
    // visitor the page was originally generated for.
    this._pixelUserInfo =
      !stale &&
      userInfo &&
      typeof userInfo === 'object' &&
      !Array.isArray(userInfo)
        ? userInfo
        : {};
    this._pixelOptions = options || {};
    if (this._pixelOptions.agent) {
      this._pixelOptions.agent = this.tagAgent(this._pixelOptions.agent);
    }
    this._holdIfConsentDenied();
    if (!this._held) {
      this._runPixelInit();
    }
  },

  _runPixelInit: function () {
    if (this._pixelInitialized || !this._pixelId || typeof fbq !== 'function') {
      return;
    }
    if (this._pixelOptions && this._pixelOptions.includeCapiIntegration) {
      var url = window.location.origin + '?ob=open-bridge';
      fbq('set', 'openbridge', this._pixelId, url);
    }

    if (this._config.capig === '1') {
      fbq('optinMetaEnabledCapi', this._pixelId);
    }

    fbq('init', this._pixelId, this._pixelUserInfo, this._pixelOptions);

    this._pixelInitialized = true;
    this._flushPendingPixelEvents();
  },

  _flushPendingPixelEvents: function () {
    var pending = this._pendingPixelEvents;
    this._pendingPixelEvents = [];
    for (var i = 0; i < pending.length; i++) {
      var ev = pending[i];
      this._firePixelEvent(ev.name, ev.params, ev.method, ev.eventId);
    }
  },

  _fireOrQueuePixelEvent: function (name, params, method, eventId) {
    // fbq can appear after initPixel() or a release when a consent tool
    // delays the Pixel base code; initializing here flushes pending events.
    this._runPixelInit();
    if (!this._pixelInitialized) {
      this._pendingPixelEvents.push({
        name: name,
        params: params || {},
        method: method || 'track',
        eventId: eventId || null,
      });
      return;
    }
    this._firePixelEvent(
      name,
      params || {},
      method || 'track',
      eventId || null,
    );
  },

  _firePixelEvent: function (name, params, method, eventId) {
    method = method || 'track';
    if (eventId) {
      fbq(method, name, params || {}, { eventID: eventId });
    } else {
      fbq(method, name, params || {});
    }
  },

  _syncCookie: function (name, serverValue, domain) {
    if (!serverValue) {
      return;
    }
    var encoded = encodeURIComponent(serverValue);
    var match = document.cookie.match(
      new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'),
    );
    var current = match ? match[1] : null;
    if (current && current !== encoded) {
      var cookie =
        name + '=' + encoded + ';path=/;max-age=7776000;SameSite=Lax';
      if (domain) {
        cookie += ';domain=' + domain;
      }
      document.cookie = cookie;
    }
  },

  // Takes an event PHP rendered into the page. While signals are held the
  // event waits for the release; otherwise it fires right away, which a
  // cached copy of a page generated while held needs when the visitor who
  // receives it has already granted consent.
  queueEvent: function (eventData) {
    if (!eventData || !eventData.event_name) {
      return;
    }

    this._holdIfConsentDenied();
    var originalId = eventData.event_id || null;
    if (originalId && this._seenEventIds[originalId]) {
      return;
    }

    // An id rendered into cacheable markup is shared by every visitor who
    // receives a cached copy, and no server event of theirs carries it, so it
    // is never sent as eventID and is remembered for this page load only, to
    // tell re-executions of the same script apart. An id delivered by a live
    // request, such as a form plugin's AJAX response, belongs to this visitor
    // alone: it is sent, and remembered for the session.
    var shared = eventData.cacheable !== false;
    var method =
      eventData.method || (eventData.is_custom ? 'trackCustom' : 'track');

    var stale = shared && this.isStalePage();
    if (!this._held) {
      if (originalId) {
        this._rememberEventId(originalId, !shared);
      }
      this._fireOrQueuePixelEvent(
        eventData.event_name,
        eventData.custom_data || {},
        method,
        !shared || (eventData.fresh_event_id === true && !stale)
          ? originalId
          : null,
      );
      return;
    }

    // The queued copy is this visitor's own, so the caller's object is left
    // alone. The release endpoint sends the queued id to the Conversions API
    // and the browser fires it after the release, so a shared id is replaced
    // by one minted here that only this visitor's pair of events will carry.
    // Every queued event needs an id anyway, so a release can report exactly
    // which ones it sent and Meta can deduplicate a resend.
    eventData = this._cloneEventData(eventData);
    if (shared || !eventData.event_id) {
      eventData.event_id = this.generateEventId();
    }
    // A cached copy carries the generating request's event_time, which the
    // release endpoint would refuse as too old, so a stale copy's events take
    // the browser clock instead. The release also reports how long ago each
    // event was queued, measured on the browser clock alone, and the server
    // places the event on its own clock from that, so a browser clock that
    // runs ahead of or behind the server never gets an event refused.
    eventData.event_time =
      (!stale && eventData.event_time) || Math.floor(Date.now() / 1000);
    eventData.event_source_url =
      eventData.event_source_url || window.location.href;
    eventData.queued_at = Date.now();
    this._queue.push(eventData);

    var idToMark = originalId || eventData.event_id;
    if (idToMark) {
      // Held events have not fired. Keep the same-page guard, but allow a
      // private page with a stable id to requeue after a reload before consent.
      this._rememberEventId(idToMark, false);
    }
  },

  // Copies a queued event for the release request, with the number of
  // seconds since it was queued in place of the browser's own notion of when
  // that was. Only differences of the browser clock are used, so the server
  // can place the event on its own clock whatever the browser's clock says.
  _withEventAge: function (eventData) {
    var copy = this._cloneEventData(eventData);
    var queuedAt = eventData.queued_at || Date.now();
    copy.event_age = Math.max(0, Math.floor((Date.now() - queuedAt) / 1000));
    delete copy.queued_at;
    return copy;
  },

  _cloneEventData: function (eventData) {
    var copy = {};
    for (var key in eventData) {
      if (Object.prototype.hasOwnProperty.call(eventData, key)) {
        copy[key] = eventData[key];
      }
    }
    return copy;
  },

  // Mints an event id that belongs to this visitor alone. Scripts that fire
  // an event whose id was rendered into a page a cache may store use it on a
  // stale page, for both the Pixel fire and the id they post to the server.
  generateEventId: function () {
    try {
      if (window.crypto && window.crypto.randomUUID) {
        return window.crypto.randomUUID();
      }
    } catch (e) {}
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(
      /[xy]/g,
      function (c) {
        var r = (Math.random() * 16) | 0;
        return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
      },
    );
  },

  // Remembers an id for this page load, and for the session when it belongs
  // to this visitor alone.
  _rememberEventId: function (id, persist) {
    this._seenEventIds[id] = 1;
    if (!persist) {
      return;
    }
    this._storedEventIds[id] = 1;
    try {
      window.sessionStorage.setItem(
        'fbpix_seen_event_ids',
        JSON.stringify(this._storedEventIds),
      );
    } catch (e) {}
  },

  trackEvent: function (name, params, userData, method, eventId, cacheable) {
    method = method || 'track';
    eventId = eventId || (params && params.eventID) || null;
    // Callers that say nothing count as cacheable markup, whose ids are never
    // remembered across page loads and are dropped on a stale copy.
    var shared = cacheable !== false;

    this._holdIfConsentDenied();
    if (this._held) {
      this.queueEvent({
        event_name: name,
        custom_data: params || {},
        event_id: eventId,
        event_time: Math.floor(Date.now() / 1000),
        method: method,
        cacheable: shared,
      });
      return;
    }

    if (eventId) {
      if (shared) {
        if (this.isStalePage()) {
          eventId = null;
        }
      } else {
        // A live id identifies one occurrence, so a script the page replays
        // on a later load in this session is not fired again.
        if (this._seenEventIds[eventId]) {
          return;
        }
        this._rememberEventId(eventId, true);
      }
    }
    this._fireOrQueuePixelEvent(name, params || {}, method, eventId);
  },

  hold: function () {
    // Hold a page that is active or mid-release. Bumping the generation makes
    // a release that is still in flight discard its response.
    this._held = true;
    this._holdGeneration++;
    this._requestedState = 'held';
    this._setStateCookie('held');
    if (typeof fbq === 'function') {
      fbq('consent', 'revoke');
    }
  },

  _setStateCookie: function (state) {
    // Same attributes as the fbwcsignal helper so both write one cookie.
    var expires = new Date();
    expires.setTime(expires.getTime() + 365 * 24 * 60 * 60 * 1000);
    document.cookie =
      'wc_facebook_signals_state=' +
      state +
      ';expires=' +
      expires.toUTCString() +
      ';path=/;SameSite=Lax';
  },

  _post: function (url, headers, body, onResponse) {
    return new Promise(function (resolve, reject) {
      var xhr = new XMLHttpRequest();
      xhr.open('POST', url, true);
      for (var name in headers) {
        xhr.setRequestHeader(name, headers[name]);
      }
      xhr.onload = function () {
        if (onResponse) {
          onResponse();
        }
        var response;
        try {
          response = JSON.parse(xhr.responseText);
        } catch (e) {}
        if (
          xhr.status >= 200 &&
          xhr.status < 300 &&
          response &&
          response.success === true
        ) {
          resolve(response);
          return;
        }
        var error = new Error('Signals AJAX failed: ' + xhr.status);
        error.invalidNonce =
          xhr.status === 403 &&
          response &&
          response.success === false &&
          response.data &&
          response.data.code === 'invalid_nonce';
        reject(error);
      };
      xhr.onerror = function () {
        reject(new Error('Network error'));
      };
      xhr.send(body);
    });
  },

  _withNonceRetry: function (send, isCurrent, onResponse) {
    var self = this;
    var config = window.facebookSignalConfig || {};
    var nonce = self._nonce || config.signalsNonce || '';
    return send(nonce).catch(function (error) {
      if (!error.invalidNonce || !config.nonceAction || !isCurrent()) {
        throw error;
      }
      var url = new URL(config.ajaxUrl, window.location.href);
      if (url.origin !== window.location.origin) {
        throw error;
      }
      return self
        ._post(
          url.href,
          {
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-FBPix-Nonce-Refresh': '1',
            'Cache-Control': 'no-cache',
          },
          'action=' + encodeURIComponent(config.nonceAction),
          onResponse,
        )
        .then(function (response) {
          var fresh = response.data && response.data.nonce;
          if (typeof fresh !== 'string' || !fresh || !isCurrent()) {
            throw error;
          }
          self._nonce = fresh;
          // Do not run the retry handler again if this second attempt fails.
          return send(fresh);
        });
    });
  },

  release: function () {
    var self = this;

    if (self._isConsentDenied()) {
      return Promise.reject(new Error('Browser consent is not granted'));
    }
    if (!self._held) {
      return Promise.resolve({ success: true, data: { sent_count: 0 } });
    }
    if (!self._config.ajaxUrl) {
      return Promise.reject(new Error('Signal release is not configured'));
    }

    self._requestedState = 'active';
    self._setStateCookie('active');

    if (self._releasing) {
      // Preserve a release requested after withdrawal, but do not replay one
      // superseded by a newer hold.
      var requestedAt = self._holdGeneration;
      var rerun = function () {
        if (self._holdGeneration !== requestedAt) {
          return { success: true, data: { sent_count: 0 } };
        }
        return self.release();
      };
      return self._releasePromise.then(rerun, rerun);
    }

    self._releasing = true;
    var generation = self._holdGeneration;
    var postedEvents = self._queue.slice();
    var isCurrent = function () {
      return self._holdGeneration === generation && !self._isConsentDenied();
    };
    var url =
      self._config.ajaxUrl +
      (self._config.ajaxUrl.indexOf('?') === -1 ? '?' : '&') +
      'action=' +
      encodeURIComponent(self._config.releaseAction);

    var repairCookie = function () {
      // A CMP bridge can respond with the state it saw on request, even on
      // the nonce refresh. Restore the latest state after any stale response.
      if (self._holdGeneration !== generation && self._requestedState) {
        self._setStateCookie(self._requestedState);
      }
    };

    self._releasePromise = self
      ._withNonceRetry(
        function (nonce) {
          var attribution = self.isStalePage()
            ? {}
            : self._config.attribution || {};
          return self._post(
            url,
            {
              'Content-Type': 'application/json',
              'X-FBPix-Signals-Nonce': nonce,
            },
            JSON.stringify({
              events: postedEvents.map(self._withEventAge, self),
              fbclid: self._fbclid,
              fbp: self._readCookie('_fbp') || attribution.fbp || null,
              fbc: self._readCookie('_fbc') || attribution.fbc || null,
            }),
            repairCookie,
          );
        },
        isCurrent,
        repairCookie,
      )
      .then(function (response) {
        if (isCurrent()) {
          self._handleReleaseResponse(response.data || {});
        } else {
          self._discardPostedEvents(postedEvents, response.data || {});
          if (self._holdGeneration === generation) {
            self.hold();
          }
        }
        self._releasing = false;
        return response;
      })
      .catch(function (error) {
        self._releasing = false;
        if (self._holdGeneration === generation) {
          self._requestedState = 'held';
          self._setStateCookie('held');
        }
        throw error;
      });

    return self._releasePromise;
  },

  _discardPostedEvents: function (postedEvents, data) {
    // Drop only what the server sent or durably queued. A count would
    // also drop events the server capped, filtered, or did not accept.
    var sentIds =
      data && Array.isArray(data.sent_event_ids) ? data.sent_event_ids : [];
    if (data && Array.isArray(data.deferred_event_ids)) {
      sentIds = sentIds.concat(data.deferred_event_ids);
    }
    if (!sentIds.length) {
      return;
    }
    this._queue = this._queue.filter(function (ev) {
      return (
        postedEvents.indexOf(ev) === -1 ||
        !ev.event_id ||
        sentIds.indexOf(ev.event_id) === -1
      );
    });
  },

  _handleReleaseResponse: function (data) {
    var attr = this._config.attribution || {};
    var stale = this.isStalePage();
    var fbpValue = data.fbp || (!stale && attr.fbp);
    var fbcValue = data.fbc || (!stale && attr.fbc);

    if (fbpValue) {
      var fbpCookie =
        '_fbp=' +
        encodeURIComponent(fbpValue) +
        ';path=/;max-age=7776000;SameSite=Lax';
      if (attr.fbpDomain) {
        fbpCookie += ';domain=' + attr.fbpDomain;
      }
      document.cookie = fbpCookie;
    }

    if (fbcValue) {
      var fbcCookie =
        '_fbc=' +
        encodeURIComponent(fbcValue) +
        ';path=/;max-age=7776000;SameSite=Lax';
      if (attr.fbcDomain) {
        fbcCookie += ';domain=' + attr.fbcDomain;
      }
      document.cookie = fbcCookie;
    }

    // Update user_info with fresh AAM data from the release response, then
    // run (or re-run) fbq('init') so the pixel has correct user_info.
    if (
      data.user_info &&
      typeof data.user_info === 'object' &&
      !Array.isArray(data.user_info)
    ) {
      this._pixelUserInfo = data.user_info;
    }
    this._pixelInitialized = false;
    this._runPixelInit();

    if (typeof fbq === 'function') {
      fbq('consent', 'grant');
    }

    // Without fbq these events wait in the pending queue; the next event
    // after fbq loads initializes the Pixel and flushes them.
    for (var i = 0; i < this._queue.length; i++) {
      var queuedEvent = this._queue[i];
      if (queuedEvent.cacheable === false && queuedEvent.event_id) {
        this._rememberEventId(queuedEvent.event_id, true);
      }
      var trackMethod =
        queuedEvent.method || (queuedEvent.is_custom ? 'trackCustom' : 'track');
      this._fireOrQueuePixelEvent(
        queuedEvent.event_name,
        queuedEvent.custom_data || {},
        trackMethod,
        queuedEvent.event_id,
      );
    }

    this._queue = [];
    this._held = false;
    this._releasing = false;
  },
};

window.fbwcsignal = window.fbwcsignal || {};
(function (api) {
  var signalConfig = window.facebookSignalConfig || {};
  var cookieName = signalConfig.cookieName || '';
  var ajaxUrl = signalConfig.ajaxUrl || '';
  var signalsAction = signalConfig.signalsAction || '';

  function setCookie(value) {
    var expires = new Date();
    expires.setTime(expires.getTime() + 365 * 24 * 60 * 60 * 1000);
    document.cookie =
      cookieName +
      '=' +
      encodeURIComponent(value) +
      ';expires=' +
      expires.toUTCString() +
      ';path=/;SameSite=Lax';
  }

  function getCookie() {
    var match = document.cookie.match(
      new RegExp('(?:^|;\\s*)' + cookieName + '=([^;]*)'),
    );
    return match ? decodeURIComponent(match[1]) : null;
  }

  /**
   * Sequence number of the most recent state request, and the state it asked
   * for. The server answers each request with a Set-Cookie for the state it
   * applied, so when responses arrive out of order the older one would leave
   * the cookie on a state the visitor has since changed.
   */
  var latestRequest = 0;
  var latestState = null;

  function updateState(state) {
    var normalizedState = state === 'active' ? 'active' : 'held';
    var sequence = ++latestRequest;
    latestState = normalizedState;
    setCookie(normalizedState);

    var signal = window.FacebookSignal;
    var isCurrent = function () {
      return (
        sequence === latestRequest &&
        (normalizedState === 'held' || !signal._isConsentDenied())
      );
    };
    var repairCookie = function () {
      // The browser has already applied the response Set-Cookie.
      if (sequence !== latestRequest && latestState) {
        setCookie(latestState);
      }
    };
    return signal
      ._withNonceRetry(
        function (nonce) {
          return signal._post(
            ajaxUrl,
            {
              'Content-Type':
                'application/x-www-form-urlencoded; charset=UTF-8',
            },
            'action=' +
              encodeURIComponent(signalsAction) +
              '&security=' +
              encodeURIComponent(nonce) +
              '&state=' +
              encodeURIComponent(normalizedState),
            repairCookie,
          );
        },
        isCurrent,
        repairCookie,
      )
      .catch(function (error) {
        if (
          sequence === latestRequest &&
          normalizedState === 'active' &&
          signal._held
        ) {
          latestState = 'held';
          setCookie('held');
        }
        throw error;
      });
  }

  api.hold = function () {
    window.FacebookSignal.hold();
    return updateState('held');
  };

  api.release = function () {
    var signal = window.FacebookSignal;
    if (signal._isConsentDenied()) {
      return Promise.reject(new Error('Browser consent is not granted'));
    }
    var generation = signal._holdGeneration;
    return updateState('active').then(function (response) {
      if (!signal._held || signal._holdGeneration !== generation) {
        return response;
      }
      if (signal._isConsentDenied()) {
        signal.hold();
        return response;
      }
      return signal.release().then(function () {
        return response;
      });
    });
  };

  api.getState = function () {
    var value = getCookie();
    if (value === 'active' || value === 'held') {
      return value;
    }
    return null;
  };
})(window.fbwcsignal);
