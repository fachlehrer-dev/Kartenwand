// Login-Seite: aufgeklappte Info-Box schließen bei Klick außerhalb oder mit Esc.
document.addEventListener('click', (e) => {
  for (const d of document.querySelectorAll('details.about-mini[open]')) {
    if (!d.contains(e.target)) d.open = false;
  }
});
document.addEventListener('keydown', (e) => {
  if (e.key !== 'Escape') return;
  for (const d of document.querySelectorAll('details.about-mini[open]')) {
    d.open = false;
    d.querySelector('summary').focus();
  }
});

// Datenschutz-Hinweise als Dialog (Login-Seite)
document.addEventListener('click', (e) => {
  const open = e.target.closest('[data-dialog]');
  if (open) { document.getElementById(open.dataset.dialog)?.showModal(); return; }
  const dlg = e.target.closest('dialog');
  if (e.target.closest('[data-close]') || (e.target.tagName === 'DIALOG' && dlg)) dlg.close();
});
