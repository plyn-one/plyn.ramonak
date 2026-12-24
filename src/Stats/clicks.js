/* Ramonak: tells the site that something it counts was clicked, by a request its access log keeps (Stats\Collect). What a
   template marks with data-click="name" is counted; with data-contacts on this script (site.json clicks: true) also the
   links to a phone, mail or messenger, and each form of the engine: begun (form-start) and its button pressed (form-send).
   Only the name and the page's address are sent, never what was written or whom a link calls; nothing is kept in the browser. */
(() => {
  const contacts = document.currentScript?.hasAttribute('data-contacts') ?? false;
  const FORM = '/_ramonak/form/';
  const PROTOCOLS = { 'tel:': 'phone', 'sms:': 'sms', 'mailto:': 'email', 'viber:': 'viber', 'tg:': 'telegram', 'whatsapp:': 'whatsapp', 'sgnl:': 'signal' };
  const HOSTS = { 't.me': 'telegram', 'telegram.me': 'telegram', 'wa.me': 'whatsapp', 'api.whatsapp.com': 'whatsapp', 'signal.me': 'signal', 'm.me': 'messenger' };
  let left = 30; // of one opened page
  const send = (name) => {
    if (!name || left-- <= 0) return;
    navigator.sendBeacon('/_ramonak/click?n=' + encodeURIComponent(name) + '&p=' + encodeURIComponent(location.pathname));
  };
  const formName = (form) => {
    const action = form?.getAttribute('action') ?? '';
    return action.startsWith(FORM) ? action.slice(FORM.length) : '';
  };
  const clicked = (event) => {
    if (!(event.target instanceof Element) || (event.type === 'auxclick' && event.button !== 1)) return;
    const marked = event.target.closest('[data-click]');
    if (marked) return send(marked.getAttribute('data-click'));
    if (!contacts) return;
    const link = event.target.closest('a[href]');
    if (link) return send(PROTOCOLS[link.protocol] ?? HOSTS[link.hostname]);
    const button = event.target.closest('button, input');
    const form = button && (button.type === 'submit' || button.type === 'image') ? formName(button.form) : '';
    if (form) send('form-send:' + form);
  };
  addEventListener('click', clicked, true);
  addEventListener('auxclick', clicked, true);
  if (contacts) {
    const begun = new Set();
    addEventListener('input', (event) => {
      const form = event.target instanceof Element ? event.target.closest('form') : null;
      const name = formName(form);
      if (!name || begun.has(form)) return;
      begun.add(form);
      send('form-start:' + name);
    }, true);
  }
})();
