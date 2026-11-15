/**
 * @file
 * Sends one cookieless page-view beacon per page load.
 */

((Drupal, drupalSettings, once) => {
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
        const body = JSON.stringify({
          p: window.location.pathname,
          r: document.referrer,
          c: settings.ctx,
          s: settings.sig,
        });
        if (navigator.sendBeacon) {
          navigator.sendBeacon(settings.endpoint, new Blob([body], { type: 'application/json' }));
        }
        else {
          fetch(settings.endpoint, {
            method: 'POST',
            body,
            keepalive: true,
            headers: { 'Content-Type': 'application/json' },
          });
        }
      });
    },
  };
})(Drupal, drupalSettings, once);
