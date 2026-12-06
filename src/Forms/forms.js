/* Ramonak: each form of a page asks, as the page opens, for a ticket of that moment; an entry sent with no ticket, or
   sooner than a person could write one, is kept on the site for a look and not mailed (Forms::doubts). No markup is made
   from a string, so it runs under Trusted Types. */
for (const form of document.querySelectorAll('form[action^="/_ramonak/form/"]')) {
  fetch(form.getAttribute('action') + '?ticket', { cache: 'no-store', credentials: 'same-origin' })
    .then((r) => (r.ok ? r.text() : ''))
    .then((ticket) => {
      if (!/^\d+\.[0-9a-f]{32}$/.test(ticket)) return;
      let field = form.querySelector('input[name="_ticket"]');
      if (!field) {
        field = document.createElement('input');
        field.type = 'hidden';
        field.name = '_ticket';
        form.append(field);
      }
      field.value = ticket;
    })
    .catch(() => {});
}
