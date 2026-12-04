/* Kiro staff panel — small helpers, no libraries */
(function () {
  // Sidebar toggle on small screens
  const sb = document.getElementById('sidebar');
  const scrim = document.getElementById('sbScrim');
  const toggle = document.getElementById('sbToggle');
  if (toggle) {
    const set = (open) => { sb.classList.toggle('is-open', open); scrim.classList.toggle('is-open', open); };
    toggle.addEventListener('click', () => set(!sb.classList.contains('is-open')));
    scrim.addEventListener('click', () => set(false));
  }

  // <dialog> open/close buttons: data-open="id" / data-close
  document.querySelectorAll('[data-open]').forEach((b) => b.addEventListener('click', () => {
    const d = document.getElementById(b.dataset.open);
    if (d) { d.showModal(); d.dispatchEvent(new Event('opened')); }
  }));
  document.querySelectorAll('dialog').forEach((d) => {
    d.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => d.close()));
    d.addEventListener('click', (e) => { if (e.target === d) d.close(); });
    if (d.hasAttribute('data-autoopen')) { d.showModal(); d.dispatchEvent(new Event('opened')); }
  });

  // Fill a <select> with free times from slots.php
  function loadTimes(select, params, keep) {
    select.innerHTML = '<option value="">Loading…</option>';
    fetch('slots.php?' + new URLSearchParams(params))
      .then((r) => r.json())
      .then((d) => {
        const slots = d.slots || [];
        select.innerHTML = slots.length
          ? slots.map((s) => `<option value="${s.value}" ${s.value === keep ? 'selected' : ''}>${s.label}</option>`).join('')
          : '<option value="">No free times</option>';
      })
      .catch(() => { select.innerHTML = '<option value="">Could not load</option>'; });
  }

  // Walk-in dialog (Schedule page)
  const wf = document.getElementById('walkinForm');
  if (wf) {
    const refresh = () => loadTimes(wf.querySelector('#w_time'), {
      service_id: wf.querySelector('#w_service').value,
      therapist_id: wf.querySelector('#w_therapist').value,
      date: wf.querySelector('#w_date').value,
    });
    ['#w_service', '#w_therapist', '#w_date'].forEach((s) => wf.querySelector(s).addEventListener('change', refresh));
    document.getElementById('walkinDialog').addEventListener('opened', refresh);
  }

  // Move form (Booking page)
  const mf = document.getElementById('moveForm');
  if (mf) {
    const sel = mf.querySelector('#m_s');
    const original = { t: mf.querySelector('#m_t').value, d: mf.querySelector('#m_d').value };
    const refresh = () => {
      const t = mf.querySelector('#m_t').value, d = mf.querySelector('#m_d').value;
      loadTimes(sel, { service_id: mf.dataset.service, therapist_id: t, date: d, exclude: mf.dataset.exclude },
        t === original.t && d === original.d ? sel.dataset.current : null);
    };
    mf.querySelector('#m_t').addEventListener('change', refresh);
    mf.querySelector('#m_d').addEventListener('change', refresh);
    refresh();
  }

  // Weekly hours: dim days that are switched off
  document.querySelectorAll('[data-hours-toggle]').forEach((cb) => {
    const row = cb.closest('tr');
    const sync = () => {
      row.classList.toggle('is-off', !cb.checked);
      row.querySelectorAll('input[type=time]').forEach((i) => { i.disabled = !cb.checked; });
    };
    cb.addEventListener('change', sync); sync();
  });

  // Live session timers
  const timers = document.querySelectorAll('.timer[data-start]');
  if (timers.length) {
    const tick = () => timers.forEach((el) => {
      const mins = Math.max(0, Math.floor((Date.now() - new Date(el.dataset.start)) / 60000));
      const left = Number(el.dataset.minutes) - mins;
      el.textContent = `${mins} min in · ${left > 0 ? left + ' min left' : Math.abs(left) + ' min over'}`;
      el.classList.toggle('is-over', left < 0);
    });
    tick(); setInterval(tick, 30000);
  }
})();
