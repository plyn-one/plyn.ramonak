/* Ramonak: lets a Matomo of the owner count the page as well, where site.json names it (matomo). Its script is asked for only
   once the page has loaded and the browser is idle, so it delays nothing of the page. It sets no cookie. When Matomo has
   answered that the page is counted, the site is told so, and tells Matomo itself of the visits it did not count. */
(() => {
  const own = document.currentScript;
  if (!own || navigator.webdriver) return;
  const { matomo: base, site } = own.dataset;
  const file = `${base}/matomo.js`;
  const counted = (answer) => {
    if (!answer?.success) return;
    navigator.sendBeacon('/_ramonak/measured');
    window._paq.push(['alwaysUseSendBeacon']);
  };
  const start = () => {
    const paq = window._paq = window._paq || [];
    // the answer to an image is read, that to a beacon is not: hence the first page without one
    paq.push(['disableCookies'], ['setTrackerUrl', `${base}/matomo.php`], ['setSiteId', site], ['disableAlwaysUseSendBeacon'],
      ['enableLinkTracking'], ['trackPageView', undefined, undefined, counted]);
    const sent = /^#([a-z0-9_-]+)-sent$/.exec(location.hash);
    if (sent) paq.push(['trackEvent', 'form', 'sent', sent[1]]);
    addEventListener('pageshow', (event) => { if (event.persisted) window._paq.push(['trackPageView']); });
    const script = document.createElement('script');
    script.async = true;
    // the one address the policy of the page lets a script be made from
    script.src = window.trustedTypes ? trustedTypes.createPolicy('ramonak-matomo', { createScriptURL: () => file }).createScriptURL('') : file;
    document.head.append(script);
  };
  const idle = () => (window.requestIdleCallback ? requestIdleCallback(start, { timeout: 4000 }) : setTimeout(start, 1000));
  const loaded = () => (document.readyState === 'complete' ? idle() : addEventListener('load', idle, { once: true }));
  if (document.prerendering) document.addEventListener('prerenderingchange', loaded, { once: true });
  else loaded();
})();
