// Small helpers only. Every screen also works without this file.
document.addEventListener('click', e => {
  const t = e.target.closest('[data-print],[data-back],.fill,[data-all]'); if (!t) return;
  if (t.matches('[data-print]')) print();
  else if (t.matches('[data-back]')) { if (history.length > 1) { e.preventDefault(); history.back(); } }
  else if (t.matches('.fill')) { const f = document.querySelector('form[action="/login"]'); f.login.value = t.dataset.login; f.password.value = t.dataset.password; f.querySelector('button').focus(); }
  else for (const r of document.querySelectorAll('input[type=radio][value="' + t.dataset.all + '"]')) if (r.name.startsWith('m_')) r.checked = true;
});
document.addEventListener('submit', e => { const b = e.target.querySelector('button:not([type=button])'); if (b) setTimeout(() => { b.disabled = true; setTimeout(() => { b.disabled = false; }, 4000); }); });
document.addEventListener('change', e => { if (e.target.matches('[data-go]')) e.target.form.requestSubmit(); });
