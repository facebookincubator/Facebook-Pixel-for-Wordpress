/**
 * Copyright (C) 2017-present, Meta, Inc.
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

/**
 * Tests for the browser side of signal hold/release in js/facebook_signal.js:
 * the FacebookSignal runtime and the fbwcsignal helper.
 *
 * The script is executed exactly as shipped so the tests cover the real code
 * paths, in particular a visitor withdrawing consent while a release is still
 * in flight.
 */

const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const STATE_COOKIE = 'wc_facebook_signals_state';
const SCRIPT = fs.readFileSync(
  path.join(ROOT, 'js', 'facebook_signal.js'),
  'utf8',
);

/**
 * Minimal XMLHttpRequest stand-in: records every request and lets a test
 * answer it whenever it wants, which is what makes the race reproducible.
 */
class FakeXHR {
  constructor() {
    this.headers = {};
    this.status = 0;
    this.responseText = '';
    FakeXHR.instances.push(this);
  }
  open(method, url) {
    this.method = method;
    this.url = url;
  }
  setRequestHeader(name, value) {
    this.headers[name] = value;
  }
  send(body) {
    this.body = body || '';
  }
  /**
   * Applies a response cookie without completing the request, the way the
   * browser does when a response's headers arrive before its body.
   */
  applyCookie(cookie) {
    document.cookie = cookie;
  }
  /**
   * Answers the request. `setCookie` mimics a Set-Cookie header: the browser
   * applies it before the load event reaches page code.
   */
  respond(status, body, options) {
    this.status = status;
    this.responseText = typeof body === 'string' ? body : JSON.stringify(body);
    if (options && options.setCookie) {
      document.cookie = options.setCookie;
    }
    if (this.onload) {
      this.onload();
    }
  }
}
FakeXHR.instances = [];

function setStateCookie(value) {
  document.cookie = `${STATE_COOKIE}=${value};path=/`;
}

function clearStateCookie() {
  document.cookie = `${STATE_COOKIE}=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/`;
}

function readStateCookie() {
  const match = document.cookie.match(
    new RegExp(`(?:^|;\\s*)${STATE_COOKIE}=([^;]*)`),
  );
  return match ? match[1] : null;
}

function flushPromises() {
  return new Promise((resolve) => setTimeout(resolve, 0));
}

function fbqCalls(name) {
  return global.fbq.mock.calls.filter((call) => call[0] === name);
}

function consentCalls() {
  return fbqCalls('consent').map((call) => call[1]);
}

/**
 * Boots the page the way PHP renders it: config, then the script, then the
 * init calls from FacebookWordpressPixelInjection.
 *
 * @param {string|null} cookie Initial state cookie, as the server would have set it.
 */
function bootPage(cookie, config = {}, bridge) {
  delete window.FacebookSignal;
  delete window.fbwcsignal;
  clearStateCookie();
  if (cookie) {
    setStateCookie(cookie);
  }
  window.facebookSignalConfig = {
    cookieName: STATE_COOKIE,
    ajaxUrl: '/wp-admin/admin-ajax.php',
    signalsAction: 'fbpix_set_pixel_signals',
    signalsNonce: 'nonce',
    nonceAction: 'fbpix_refresh_signals_nonce',
  };

  new Function(SCRIPT)();
  if (bridge) {
    new Function(bridge)();
  }
  window.FacebookSignal.init({
    held: false,
    ajaxUrl: '/wp-admin/admin-ajax.php',
    releaseAction: 'fbpix_release_signals',
    pixelId: '123',
    attribution: {},
    capig: '0',
    ...config,
  });
  window.FacebookSignal.initPixel('123', {}, { agent: 'test-agent' });

  return window.FacebookSignal;
}

function releaseRequests() {
  return FakeXHR.instances.filter(
    (xhr) => xhr.url.indexOf('action=fbpix_release_signals') !== -1,
  );
}

function stateRequests() {
  return FakeXHR.instances.filter(
    (xhr) => xhr.body.indexOf('action=fbpix_set_pixel_signals&') === 0,
  );
}

function refreshRequests() {
  return FakeXHR.instances.filter(
    (xhr) => xhr.body === 'action=fbpix_refresh_signals_nonce',
  );
}

function cmpBridge(name) {
  const guide = fs.readFileSync(
    path.join(ROOT, 'docs', `hold-release-signals-${name}.md`),
    'utf8',
  );
  return guide.match(/<<<'JS'\n([\s\S]+?)\nJS;/)[1];
}

const invalidNonce = { success: false, data: { code: 'invalid_nonce' } };

function queueActiveHtml(signal) {
  signal.queueEvent({ event_name: 'PageView', cacheable: true });
  signal.queueEvent({
    event_name: 'ViewContent',
    event_id: 'id-from-html',
    fresh_event_id: true,
    cacheable: true,
  });
}

function postedEvents(xhr) {
  return JSON.parse(xhr.body).events;
}

describe('Signal hold/release browser runtime', () => {
  beforeEach(() => {
    global.fbq = jest.fn();
    global.XMLHttpRequest = FakeXHR;
    FakeXHR.instances = [];
    try {
      window.sessionStorage.clear();
    } catch (e) {
      // ignore
    }
  });

  afterEach(() => {
    delete global.fbq;
    delete window.facebookSignalConfig;
    delete window.FacebookSignal;
    delete window.fbwcsignal;
    clearStateCookie();
    document.cookie = 'cookieyes-consent=;max-age=0;path=/';
    delete window.cmplz_has_consent;
    jest.restoreAllMocks();
  });

  describe('cached HTML and CMP consent', () => {
    function captureListeners() {
      const listeners = {};
      jest
        .spyOn(document, 'addEventListener')
        .mockImplementation((name, callback) => {
          listeners[name] = callback;
        });
      jest
        .spyOn(window, 'addEventListener')
        .mockImplementation((name, callback) => {
          listeners[name] = callback;
        });
      return listeners;
    }

    it.each([null, 'active'])(
      'holds active CookieYes HTML with an unset choice and Meta state %s',
      async (state) => {
        const listeners = captureListeners();
        document.cookie =
          'cookieyes-consent=action:no%2Cadvertisement:yes;path=/';
        const signal = bootPage(
          state,
          { requiresConsent: true },
          cmpBridge('cookieyes'),
        );
        queueActiveHtml(signal);
        expect(consentCalls()).toEqual(['revoke']);
        expect(fbqCalls('init')).toHaveLength(0);
        expect(fbqCalls('track')).toHaveLength(0);
        expect(FakeXHR.instances).toHaveLength(0);
        expect(signal._queue.map((event) => event.event_name)).toEqual([
          'PageView',
          'ViewContent',
        ]);

        document.cookie =
          'cookieyes-consent=action%3Ayes%2Cadvertisement%3Ayes;path=/';
        listeners.cookieyes_consent_update();
        stateRequests()[0].respond(200, {
          success: true,
          data: { state: 'active' },
        });
        await flushPromises();
        const events = postedEvents(releaseRequests()[0]);
        expect(events[1].event_id).not.toBe('id-from-html');
        releaseRequests()[0].respond(200, { success: true, data: {} });
        await flushPromises();
        expect(consentCalls()).toEqual(['revoke', 'grant']);
        expect(
          fbqCalls('track').map((call) => [call[1], call[3].eventID]),
        ).toEqual(events.map((event) => [event.event_name, event.event_id]));
      },
    );

    it('honors a stored advertisement allowance even when the cached state says held', () => {
      captureListeners();
      document.cookie =
        'cookieyes-consent=action:yes%2Cadvertisement:yes;path=/';
      const signal = bootPage(
        'held',
        { requiresConsent: true, held: true },
        cmpBridge('cookieyes'),
      );
      queueActiveHtml(signal);
      expect(consentCalls()).toEqual(['grant']);
      expect(fbqCalls('track')).toHaveLength(2);
      expect(FakeXHR.instances).toHaveLength(0);
    });

    it('queues warmup HTML until Complianz supplies positive browser consent', async () => {
      const listeners = captureListeners();
      const signal = bootPage(
        'active',
        { requiresConsent: true, cacheWarmup: true },
        cmpBridge('complianz'),
      );
      queueActiveHtml(signal);
      expect(fbqCalls('track')).toHaveLength(0);
      expect(signal.isStalePage()).toBe(true);
      window.cmplz_has_consent = () => false;
      listeners.load();
      expect(FakeXHR.instances).toHaveLength(0);
      window.cmplz_has_consent = (category) => category === 'marketing';
      listeners.cmplz_status_change({
        detail: { category: 'marketing', value: 'allow' },
      });
      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();
      expect(postedEvents(releaseRequests()[0])).toHaveLength(2);
      releaseRequests()[0].respond(200, { success: true, data: {} });
      await flushPromises();
      expect(fbqCalls('track').map((call) => call[1])).toEqual([
        'PageView',
        'ViewContent',
      ]);
    });

    it('fails closed if the configured bridge did not load', async () => {
      const signal = bootPage('active', { requiresConsent: true });
      queueActiveHtml(signal);
      await expect(window.fbwcsignal.release()).rejects.toThrow(
        'Browser consent',
      );
      expect(fbqCalls('track')).toHaveLength(0);
      expect(FakeXHR.instances).toHaveLength(0);
    });

    it('preserves a fresh deduplication ID for ordinary guests but not warmup HTML', () => {
      queueActiveHtml(bootPage(null));
      queueActiveHtml(bootPage(null, { cacheWarmup: true }));
      const viewContent = fbqCalls('track').filter(
        (call) => call[1] === 'ViewContent',
      );
      expect(viewContent[0][3]).toEqual({ eventID: 'id-from-html' });
      expect(viewContent[1][3]).toBeUndefined();
    });
  });

  describe('cached nonce recovery', () => {
    it('fetches a fresh nonce then retries the state request and releases the same queued events', async () => {
      const signal = bootPage('held');
      queueActiveHtml(signal);
      const pending = window.fbwcsignal.release();
      stateRequests()[0].respond(403, invalidNonce);
      await flushPromises();
      const refresh = refreshRequests()[0];
      expect(refresh.method).toBe('POST');
      expect(refresh.headers['X-FBPix-Nonce-Refresh']).toBe('1');
      expect(refresh.headers['Cache-Control']).toBe('no-cache');
      expect(new URL(refresh.url).origin).toBe(window.location.origin);
      refresh.respond(200, { success: true, data: { nonce: 'fresh' } });
      await flushPromises();
      expect(stateRequests()[1].body).toContain('security=fresh');
      stateRequests()[1].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();
      const release = releaseRequests()[0];
      expect(release.headers['X-FBPix-Signals-Nonce']).toBe('fresh');
      expect(postedEvents(release)).toHaveLength(2);
      release.respond(200, { success: true, data: {} });
      await pending;
      expect(fbqCalls('track')).toHaveLength(2);
    });

    it('retries a queue POST only once, without losing IDs or granting on failure', async () => {
      const signal = bootPage('held');
      queueActiveHtml(signal);
      const pending = signal.release();
      const failed = expect(pending).rejects.toThrow('403');
      const events = postedEvents(releaseRequests()[0]);
      releaseRequests()[0].respond(403, invalidNonce);
      await flushPromises();
      refreshRequests()[0].respond(200, {
        success: true,
        data: { nonce: 'fresh' },
      });
      await flushPromises();
      expect(
        postedEvents(releaseRequests()[1]).map((event) => event.event_id),
      ).toEqual(events.map((event) => event.event_id));
      releaseRequests()[1].respond(403, invalidNonce);
      await failed;
      expect(refreshRequests()).toHaveLength(1);
      expect(signal._queue).toHaveLength(2);
      expect(readStateCookie()).toBe('held');
      expect(consentCalls()).toEqual(['revoke']);
    });

    it('does not retry a consent rejection or unsuccessful JSON', async () => {
      const signal = bootPage('held');
      queueActiveHtml(signal);
      for (const status of [403, 200]) {
        const pending = signal.release();
        const failed = expect(pending).rejects.toThrow(String(status));
        releaseRequests()
          .at(-1)
          .respond(status, {
            success: false,
            data: { message: 'Signals are held.' },
          });
        await failed;
      }
      expect(refreshRequests()).toHaveLength(0);
      expect(signal._queue).toHaveLength(2);
      expect(fbqCalls('track')).toHaveLength(0);
    });

    it('does not retry after withdrawal during the nonce refresh', async () => {
      const signal = bootPage('held');
      queueActiveHtml(signal);
      const pending = signal.release();
      const failed = expect(pending).rejects.toThrow('403');
      releaseRequests()[0].respond(403, invalidNonce);
      await flushPromises();
      signal.hold();
      refreshRequests()[0].respond(
        200,
        { success: true, data: { nonce: 'fresh' } },
        {
          setCookie: `${STATE_COOKIE}=active;path=/`,
        },
      );
      await failed;
      expect(readStateCookie()).toBe('held');
      expect(releaseRequests()).toHaveLength(1);
      expect(fbqCalls('track')).toHaveLength(0);
    });
  });

  describe('FacebookSignal.release()', () => {
    it('grants consent and replays the queue after an uninterrupted round-trip', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });
      expect(signals._queue).toHaveLength(1);
      const queuedId = signals._queue[0].event_id;
      expect(queuedId).toBeTruthy();

      const pending = signals.release();

      expect(releaseRequests()).toHaveLength(1);
      const request = releaseRequests()[0];
      expect(request.method).toBe('POST');
      expect(postedEvents(request)).toHaveLength(1);

      request.respond(200, {
        success: true,
        data: { sent_count: 1, sent_event_ids: [queuedId] },
      });
      await pending;

      expect(signals._held).toBe(false);
      expect(signals._releasing).toBe(false);
      expect(signals._pixelInitialized).toBe(true);
      expect(consentCalls()).toEqual(['revoke', 'grant']);
      expect(fbqCalls('init')).toHaveLength(1);
      expect(fbqCalls('track')).toEqual([
        ['track', 'ViewContent', { content_ids: ['1'] }, { eventID: queuedId }],
      ]);
      expect(signals._queue).toHaveLength(0);
    });

    it('stays held and replays nothing when a hold lands while the release is in flight', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });

      const pending = signals.release();
      expect(releaseRequests()).toHaveLength(1);

      // Visitor withdraws before the server answers.
      signals.hold();

      const queuedId = postedEvents(releaseRequests()[0])[0].event_id;
      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 1, sent_event_ids: [queuedId] },
      });
      const response = await pending;

      expect(response.data.sent_count).toBe(1);
      expect(signals._held).toBe(true);
      expect(signals._releasing).toBe(false);
      expect(signals._pixelInitialized).toBe(false);
      expect(consentCalls()).toEqual(['revoke', 'revoke']);
      expect(fbqCalls('init')).toHaveLength(0);
      expect(fbqCalls('track')).toHaveLength(0);
      // The server already sent it, so it must not be posted again.
      expect(signals._queue).toHaveLength(0);
    });

    it('keeps the queue when the interrupted release sent nothing', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });

      const pending = signals.release();
      signals.hold();

      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 0, sent_event_ids: [] },
      });
      await pending;

      expect(signals._held).toBe(true);
      expect(signals._queue).toHaveLength(1);
      expect(fbqCalls('track')).toHaveLength(0);
    });

    it('drops only the events the server reports as sent', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });
      signals.trackEvent('AddToCart', { content_ids: ['1'] });
      signals.trackEvent('Purchase', { value: 10, currency: 'USD' });

      const pending = signals.release();
      signals.hold();

      // The server capped or filtered the batch: it sent the first two only.
      const posted = postedEvents(releaseRequests()[0]);
      expect(posted).toHaveLength(3);
      releaseRequests()[0].respond(200, {
        success: true,
        data: {
          sent_count: 2,
          sent_event_ids: [posted[0].event_id, posted[1].event_id],
        },
      });
      await pending;

      expect(signals._held).toBe(true);
      expect(signals._queue.map((ev) => ev.event_name)).toEqual(['Purchase']);
      expect(signals._queue[0].event_id).toBe(posted[2].event_id);
    });

    it('keeps every event when the response does not list sent ids', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });

      const pending = signals.release();
      signals.hold();

      // An older server build answers with a count only.
      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 1 },
      });
      await pending;

      expect(signals._held).toBe(true);
      expect(signals._queue).toHaveLength(1);
    });

    it('puts the held cookie back when a stale release response carries an active cookie', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });

      const pending = signals.release();
      signals.hold();
      expect(readStateCookie()).toBe('held');

      // A CMP bridge answered the release request with the state it saw then.
      const queuedId = postedEvents(releaseRequests()[0])[0].event_id;
      releaseRequests()[0].respond(
        200,
        { success: true, data: { sent_count: 1, sent_event_ids: [queuedId] } },
        {
          setCookie: `${STATE_COOKIE}=active;path=/`,
        },
      );
      await pending;

      expect(signals._held).toBe(true);
      expect(readStateCookie()).toBe('held');
      expect(window.fbwcsignal.getState()).toBe('held');
    });

    it('puts the held cookie back when a stale release response fails with an active cookie', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });

      const pending = signals.release();
      signals.hold();

      releaseRequests()[0].respond(
        403,
        { success: false, data: { message: 'Signals are held.' } },
        {
          setCookie: `${STATE_COOKIE}=active;path=/`,
        },
      );
      await pending.catch(() => {});

      expect(signals._held).toBe(true);
      expect(readStateCookie()).toBe('held');
      expect(signals._queue).toHaveLength(1);
    });

    it('records the active state itself, as hold() records held', async () => {
      const signals = bootPage('held');
      signals.trackEvent('ViewContent', { content_ids: ['1'] });

      const pending = signals.release();

      expect(readStateCookie()).toBe('active');
      expect(releaseRequests()).toHaveLength(1);

      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 1, sent_event_ids: [signals._queue[0].event_id] },
      });
      await pending;
      expect(signals._held).toBe(false);
    });
  });

  describe('fbwcsignal.hold()', () => {
    it('revokes browser consent synchronously, before the state update returns', async () => {
      const signals = bootPage('active');
      expect(signals._held).toBe(false);
      expect(signals._pixelInitialized).toBe(true);

      const pending = window.fbwcsignal.hold();

      // Everything below is observable before the server has answered.
      expect(signals._held).toBe(true);
      expect(consentCalls()).toEqual(['grant', 'revoke']);
      expect(readStateCookie()).toBe('held');
      expect(stateRequests()).toHaveLength(1);
      expect(stateRequests()[0].body).toContain('state=held');

      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'held' },
      });
      await pending;

      expect(signals._held).toBe(true);
      expect(signals._holdGeneration).toBe(1);
    });
  });

  describe('fbwcsignal.release()', () => {
    it('releases the runtime after the state update succeeds', async () => {
      const signals = bootPage('held');
      signals.trackEvent('AddToCart', { content_ids: ['2'] });

      const pending = window.fbwcsignal.release();
      expect(readStateCookie()).toBe('active');
      expect(stateRequests()).toHaveLength(1);

      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();

      expect(releaseRequests()).toHaveLength(1);
      const queuedId = postedEvents(releaseRequests()[0])[0].event_id;
      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 1, sent_event_ids: [queuedId] },
      });
      await pending;

      expect(signals._held).toBe(false);
      expect(fbqCalls('track')).toHaveLength(1);
      expect(signals._queue).toHaveLength(0);
    });

    it('skips the runtime release when a hold lands during the state update', async () => {
      const signals = bootPage('held');
      signals.trackEvent('AddToCart', { content_ids: ['2'] });

      const pending = window.fbwcsignal.release();
      expect(stateRequests()).toHaveLength(1);

      // Visitor withdraws while the `active` state update is still in flight.
      window.fbwcsignal.hold();
      expect(stateRequests()).toHaveLength(2);
      expect(readStateCookie()).toBe('held');

      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();
      await pending;

      expect(releaseRequests()).toHaveLength(0);
      expect(signals._held).toBe(true);
      expect(signals._queue).toHaveLength(1);
      expect(fbqCalls('track')).toHaveLength(0);

      stateRequests()[1].respond(200, {
        success: true,
        data: { state: 'held' },
      });
    });

    it('keeps the cookie on the latest requested state when a stale response lands last', async () => {
      const signals = bootPage('held');
      signals.trackEvent('AddToCart', { content_ids: ['2'] });

      const releasing = window.fbwcsignal.release();
      const holding = window.fbwcsignal.hold();
      expect(stateRequests()).toHaveLength(2);
      expect(readStateCookie()).toBe('held');

      // The newer hold is answered first; PHP sets the cookie it applied.
      stateRequests()[1].respond(
        200,
        { success: true, data: { state: 'held' } },
        {
          setCookie: `${STATE_COOKIE}=held;path=/`,
        },
      );
      await holding;
      expect(readStateCookie()).toBe('held');

      // Then the older release-state response arrives with its own Set-Cookie.
      stateRequests()[0].respond(
        200,
        { success: true, data: { state: 'active' } },
        {
          setCookie: `${STATE_COOKIE}=active;path=/`,
        },
      );
      await flushPromises();
      await releasing;

      expect(readStateCookie()).toBe('held');
      expect(window.fbwcsignal.getState()).toBe('held');
      expect(signals._held).toBe(true);
      expect(releaseRequests()).toHaveLength(0);
      expect(signals._queue).toHaveLength(1);
    });

    it('still releases when an older hold response applies its cookie before the release body completes', async () => {
      const signals = bootPage('active');
      signals.hold();
      signals.trackEvent('AddToCart', { content_ids: ['2'] });

      const holding = window.fbwcsignal.hold();
      const releasing = window.fbwcsignal.release();
      expect(stateRequests()).toHaveLength(2);
      expect(readStateCookie()).toBe('active');

      // Headers of the newer release response, then headers of the older hold
      // response, then the release body completes.
      stateRequests()[1].applyCookie(`${STATE_COOKIE}=active;path=/`);
      stateRequests()[0].applyCookie(`${STATE_COOKIE}=held;path=/`);
      expect(readStateCookie()).toBe('held');
      stateRequests()[1].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();

      // The runtime must have posted the queue, not refused on the stale cookie.
      expect(releaseRequests()).toHaveLength(1);
      const queuedId = postedEvents(releaseRequests()[0])[0].event_id;
      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 1, sent_event_ids: [queuedId] },
      });
      await releasing;

      // The older hold body completes last; its cookie must not win either.
      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'held' },
      });
      await holding;

      expect(signals._held).toBe(false);
      expect(signals._queue).toHaveLength(0);
      expect(readStateCookie()).toBe('active');
      expect(window.fbwcsignal.getState()).toBe('active');
    });

    it('does not re-hold the page when the hold state response arrives after a new release', async () => {
      const signals = bootPage('active');

      const holding = window.fbwcsignal.hold();
      expect(signals._held).toBe(true);

      // Consent is granted again before the hold request has answered.
      const releasing = window.fbwcsignal.release();
      stateRequests()[1].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();
      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 0, sent_event_ids: [] },
      });
      await releasing;
      expect(signals._held).toBe(false);

      // The late hold response must not undo the newer release.
      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'held' },
      });
      await holding;

      expect(signals._held).toBe(false);
      expect(readStateCookie()).toBe('active');
    });

    it('honours a release requested after a withdrawal while the first release is in flight', async () => {
      const signals = bootPage('held');
      signals.trackEvent('AddToCart', { content_ids: ['2'] });

      // 1. Release: state update, then the release POST goes out.
      const first = window.fbwcsignal.release();
      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();
      expect(releaseRequests()).toHaveLength(1);

      // 2. Withdraw while that POST is pending.
      const holding = window.fbwcsignal.hold();
      stateRequests()[1].respond(200, {
        success: true,
        data: { state: 'held' },
      });
      await holding;
      expect(signals._held).toBe(true);

      // 3. Consent again, still before the first POST has answered.
      const second = window.fbwcsignal.release();
      stateRequests()[2].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();
      expect(releaseRequests()).toHaveLength(1);

      // 4. The first POST answers: its response is stale and discarded...
      const firstPosted = postedEvents(releaseRequests()[0]);
      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 1, sent_event_ids: [firstPosted[0].event_id] },
      });
      await first;
      await flushPromises();

      // ...and the newer release now runs instead of being dropped.
      expect(releaseRequests()).toHaveLength(2);
      releaseRequests()[1].respond(200, {
        success: true,
        data: { sent_count: 0, sent_event_ids: [] },
      });
      await second;

      expect(signals._held).toBe(false);
      expect(signals._releasing).toBe(false);
      expect(signals._pixelInitialized).toBe(true);
      expect(consentCalls().slice(-1)).toEqual(['grant']);
      expect(window.fbwcsignal.getState()).toBe('active');
      expect(signals._queue).toHaveLength(0);
    });

    it('drops a queued release when another hold arrives before it runs', async () => {
      const signals = bootPage('held');
      signals.trackEvent('AddToCart', { content_ids: ['2'] });

      const first = window.fbwcsignal.release();
      stateRequests()[0].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();
      expect(releaseRequests()).toHaveLength(1);

      window.fbwcsignal.hold();
      stateRequests()[1].respond(200, {
        success: true,
        data: { state: 'held' },
      });
      const second = window.fbwcsignal.release();
      stateRequests()[2].respond(200, {
        success: true,
        data: { state: 'active' },
      });
      await flushPromises();

      // A further withdrawal before the first POST answers.
      window.fbwcsignal.hold();
      stateRequests()[3].respond(200, {
        success: true,
        data: { state: 'held' },
      });

      const postedOnce = postedEvents(releaseRequests()[0]);
      releaseRequests()[0].respond(200, {
        success: true,
        data: { sent_count: 1, sent_event_ids: [postedOnce[0].event_id] },
      });
      await first;
      await second;
      await flushPromises();

      expect(releaseRequests()).toHaveLength(1);
      expect(signals._held).toBe(true);
      expect(signals._pixelInitialized).toBe(false);
      expect(window.fbwcsignal.getState()).toBe('held');
    });
  });
});
