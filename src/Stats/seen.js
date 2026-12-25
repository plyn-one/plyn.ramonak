/* Ramonak: tells the site that a page was opened, where site.json has visits: true (Stats\Direct). What is sent: the page's
   address; and as someone arrives from elsewhere, the address they came from without its query, the tags of a campaign, and
   of an ad's click only that there was one, not its number. Nothing is kept in the browser and no one else is told. */
(() => {
  if (navigator.webdriver) return;
  const TAGS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
  const MARKS = ['gclid', 'yclid', 'msclkid'];
  const send = (arrived) => {
    const here = new URLSearchParams(location.search);
    const told = new URLSearchParams({ p: location.pathname });
    if (here.get('q')) told.set('s', here.get('q').slice(0, 200));
    if (arrived) {
      for (const name of TAGS) if (here.get(name)) told.set(name, here.get(name).slice(0, 100));
      for (const name of MARKS) if (here.get(name)) told.set(name, '1');
      try {
        const from = new URL(document.referrer);
        if (from.host !== location.host) told.set('r', (from.protocol + '//' + from.host + from.pathname).slice(0, 300));
      } catch { /* came from nowhere the browser tells */ }
    }
    navigator.sendBeacon('/_ramonak/seen?' + told);
  };
  // a page reloaded or gone back to still names where it was first come from: that is no new arrival
  const opened = () => send((performance.getEntriesByType('navigation')[0]?.type ?? 'navigate') === 'navigate');
  if (document.prerendering) document.addEventListener('prerenderingchange', opened, { once: true });
  else opened();
  addEventListener('pageshow', (event) => { if (event.persisted) send(false); });
})();
