/**
 * @file
 * Sends one cookieless page-view beacon per page load, and one download
 * beacon per click on a link to a tracked file type.
 */

((Drupal, drupalSettings, once) => {
  /**
   * Posts a JSON body to the endpoint, surviving page unload.
   */
  function send(endpoint, data) {
    const body = JSON.stringify(data);
    if (navigator.sendBeacon) {
      navigator.sendBeacon(endpoint, new Blob([body], { type: 'application/json' }));
    }
    else {
      fetch(endpoint, {
        method: 'POST',
        body,
        keepalive: true,
        headers: { 'Content-Type': 'application/json' },
      });
    }
  }

  Drupal.behaviors.cookielessStats = {
    attach() {
      once('cookieless-stats', 'html').forEach(() => {
        const settings = drupalSettings.cookielessStats;
        if (!settings) {
          return;
        }
        if (settings.dnt && (navigator.globalPrivacyControl === true || navigator.doNotTrack === '1')) {
          return;
        }
        send(settings.endpoint, {
          p: window.location.pathname,
          r: document.referrer,
          c: settings.ctx,
          s: settings.sig,
        });

        const extensions = settings.dl || [];
        if (!extensions.length) {
          return;
        }
        // Extensions are validated as letters and digits on save.
        const pattern = new RegExp(`\\.(${extensions.join('|')})$`, 'i');
        const onClick = (event) => {
          const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
          if (!link) {
            return;
          }
          let url;
          try {
            url = new URL(link.href, window.location.href);
          }
          catch (e) {
            return;
          }
          if ((url.protocol !== 'https:' && url.protocol !== 'http:') || !pattern.test(url.pathname)) {
            return;
          }
          send(settings.endpoint, {
            e: 'd',
            d: url.origin + url.pathname,
            p: window.location.pathname,
            c: settings.ctx,
            s: settings.sig,
          });
        };
        document.addEventListener('click', onClick, true);
        document.addEventListener('auxclick', (event) => {
          if (event.button === 1) {
            onClick(event);
          }
        }, true);
      });
    },
  };
})(Drupal, drupalSettings, once);
