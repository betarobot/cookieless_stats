/**
 * @file
 * Sends one cookieless page-view beacon per page load, and one download
 * beacon per click on a link to a tracked file type. A prerendered page
 * sends its page view only once the visitor actually sees it. Browsers driven
 * by WebDriver (Puppeteer, Playwright, Selenium) send nothing. With the
 * engagement gate on, the page view waits for the visitor to act or to have
 * the page visible for a while.
 */

// Attach tracking behavior once per document.
((Drupal, drupalSettings, once) => {
  /**
   * Posts a JSON body to the endpoint, surviving page unload.
   *
   * @param {string} endpoint
   *   Beacon endpoint URL.
   * @param {Object} data
   *   Payload to serialize as JSON.
   */
  function send(endpoint, data) {
    const body = JSON.stringify(data);
    if (
      navigator.sendBeacon &&
      navigator.sendBeacon(
        endpoint,
        new Blob([body], { type: 'application/json' }),
      )
    ) {
      return;
    }
    fetch(endpoint, {
      method: 'POST',
      body,
      keepalive: true,
      headers: { 'Content-Type': 'application/json' },
    }).catch(() => {});
  }

  /**
   * Visible time after which a visitor counts as engaged, in milliseconds.
   */
  const ENGAGED_MS = 2000;

  /**
   * Runs the callback once the visitor engages with the page.
   *
   * Engaged means a scroll, pointer, touch or key event, or the page having
   * been visible for ENGAGED_MS in total. The timer pauses while the page is
   * hidden, so a background tab does not count by itself.
   *
   * @param {Function} callback
   *   Callback invoked once engagement is detected.
   */
  function whenEngaged(callback) {
    const events = ['pointerdown', 'keydown', 'scroll', 'touchstart'];
    const options = { passive: true, capture: true };
    let remaining = ENGAGED_MS;
    let started = 0;
    let timer = null;
    let done = false;
    let onVisibility = null;

    function pause() {
      if (timer !== null) {
        clearTimeout(timer);
        timer = null;
        remaining -= Date.now() - started;
      }
    }
    function finish() {
      if (done) {
        return;
      }
      done = true;
      pause();
      events.forEach((name) =>
        window.removeEventListener(name, finish, options),
      );
      document.removeEventListener('visibilitychange', onVisibility);
      callback();
    }
    function resume() {
      if (timer === null && !done) {
        started = Date.now();
        timer = setTimeout(finish, Math.max(0, remaining));
      }
    }
    onVisibility = () => {
      if (document.hidden) {
        pause();
      } else {
        resume();
      }
    };

    events.forEach((name) => window.addEventListener(name, finish, options));
    document.addEventListener('visibilitychange', onVisibility);
    if (!document.hidden) {
      resume();
    }
  }

  /**
   * Runs the callback now, or once a prerendered page is shown.
   *
   * @param {Function} callback
   *   Callback invoked once the document is shown.
   */
  function whenShown(callback) {
    if (document.prerendering) {
      document.addEventListener('prerenderingchange', callback, { once: true });
    } else {
      callback();
    }
  }

  Drupal.behaviors.cookielessStats = {
    attach() {
      once('cookieless-stats', 'html').forEach(() => {
        const settings = drupalSettings.cookielessStats;
        if (!settings) {
          return;
        }
        const signal =
          navigator.globalPrivacyControl === true ||
          navigator.doNotTrack === '1';
        if (signal && settings.ps === 'exclude') {
          return;
        }
        // In reduce mode, tell the server in case the header was not sent.
        const reduced = signal && settings.ps === 'reduce' ? { g: 1 } : {};
        if (navigator.webdriver === true) {
          return;
        }
        const sendPageView = () => {
          send(settings.endpoint, {
            p: window.location.pathname,
            r: document.referrer,
            c: settings.ctx,
            s: settings.sig,
            ...reduced,
          });
        };
        whenShown(() => {
          if (settings.eng) {
            whenEngaged(sendPageView);
          } else {
            sendPageView();
          }
        });

        const extensions = settings.dl || [];
        if (!extensions.length) {
          return;
        }
        const escaped = extensions.map((ext) =>
          String(ext).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'),
        );
        const pattern = new RegExp(`\\.(${escaped.join('|')})$`, 'i');
        const onClick = (event) => {
          const target =
            event.target instanceof Element
              ? event.target
              : event.target?.parentElement;
          const link = target ? target.closest('a[href]') : null;
          if (!link) {
            return;
          }
          let url;
          try {
            url = new URL(link.href, window.location.href);
          } catch {
            return;
          }
          if (
            (url.protocol !== 'https:' && url.protocol !== 'http:') ||
            !pattern.test(url.pathname)
          ) {
            return;
          }
          // The download route counts these itself (both language-prefixed and root /dl/).
          if (
            url.origin === window.location.origin &&
            ((settings.dlr && url.pathname.startsWith(settings.dlr)) ||
              (settings.dlb && url.pathname.startsWith(settings.dlb)))
          ) {
            return;
          }
          send(settings.endpoint, {
            e: 'd',
            d: url.origin + url.pathname,
            p: window.location.pathname,
            c: settings.ctx,
            s: settings.sig,
            ...reduced,
          });
        };
        document.addEventListener(
          'click',
          (event) => {
            if (event.button === 0) {
              onClick(event);
            }
          },
          true,
        );
        document.addEventListener(
          'auxclick',
          (event) => {
            if (event.button === 1) {
              onClick(event);
            }
          },
          true,
        );
      });
    },
  };
})(Drupal, drupalSettings, once);
