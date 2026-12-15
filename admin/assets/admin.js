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

  // Revenue report (Payments → Records): apply filters as soon as they change.
  // The Generate report button still works as a fallback.
  const reportForm = document.querySelector('.report-form');
  if (reportForm) {
    reportForm.querySelectorAll('input, select').forEach((f) => {
      if (f.type === 'hidden') return;
      f.addEventListener('change', () => {
        if (reportForm.requestSubmit) reportForm.requestSubmit();
        else reportForm.submit();
      });
    });
  }

  // Revenue report (Payments → Records): live numbers. Polls the report
  // fragment so a payment approved elsewhere shows up on its own — paused
  // while the tab is hidden, refreshed as soon as it comes back.
  const reportResults = document.getElementById('reportResults');
  if (reportResults) {
    // Non-destructive warning shown only after repeated refresh failures.
    const reportWarn = document.createElement('div');
    reportWarn.className = 'alert alert-warning';
    reportWarn.setAttribute('role', 'status');
    reportWarn.hidden = true;
    reportWarn.textContent = 'Live refresh is having trouble reaching the server — the figures below may be out of date. They’ll update on their own once the connection is back.';
    reportResults.parentNode.insertBefore(reportWarn, reportResults);

    let busy = false;
    let failures = 0;
    const refreshReport = () => {
      if (busy || document.hidden) return;
      busy = true;
      const url = location.pathname + location.search + (location.search ? '&' : '?') + 'partial=results';
      fetch(url, { headers: { 'X-Requested-With': 'fetch' } })
        .then((r) => (r.ok ? r.text() : Promise.reject(new Error('HTTP ' + r.status))))
        .then((html) => {
          reportResults.innerHTML = html;
          failures = 0;
          reportWarn.hidden = true;
        })
        .catch((err) => {
          failures += 1;
          console.warn('Kiro: revenue report refresh failed (attempt ' + failures + ')', err);
          if (failures >= 2) reportWarn.hidden = false;
        })
        .finally(() => { busy = false; });
    };
    setInterval(refreshReport, 15000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshReport(); });
  }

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

// Mobile number rule — exactly 11 digits, everywhere staff can enter a number.
// Strips spaces, letters, +, -, etc., checks the digit count in real time and on
// submit, and shows one clear message. The server re-checks on POST.
(function () {
  const MSG = 'Enter a mobile number with exactly 11 digits — numbers only.';
  const digits = (v) => String(v || '').replace(/\D/g, '');

  const errorEl = (input) => {
    const box = input.parentNode || input;
    let el = box.querySelector('.field-error');
    if (!el) {
      el = document.createElement('p');
      el.className = 'field-error';
      el.setAttribute('role', 'alert');
      el.hidden = true;
      box.appendChild(el);
    }
    return el;
  };

  const check = (input) => {
    const el = errorEl(input);
    if (input.value.trim() === '') {          // empty: leave it to the "required" rule
      input.setCustomValidity('');
      input.classList.remove('has-error');
      el.hidden = true; el.textContent = '';
      return !input.required;
    }
    const ok = digits(input.value).length === 11;
    input.setCustomValidity(ok ? '' : MSG);
    input.classList.toggle('has-error', !ok);
    el.textContent = ok ? '' : MSG;
    el.hidden = ok;
    return ok;
  };

  const fieldsIn = (scope) => scope.querySelectorAll('input[type="tel"][name="phone"], input[data-mobile]');

  fieldsIn(document).forEach((input) => {
    input.setAttribute('inputmode', 'numeric');
    input.addEventListener('input', () => check(input));
    input.addEventListener('blur', () => check(input));
  });

  document.querySelectorAll('form').forEach((form) => {
    const fields = fieldsIn(form);
    if (!fields.length) return;
    form.addEventListener('submit', (ev) => {
      let bad = null;
      fields.forEach((input) => { if (!check(input) && !bad) bad = input; });
      if (bad) { ev.preventDefault(); bad.focus(); }
    });
  });
})();
