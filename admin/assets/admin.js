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

/* ---------------------------------------------------------------
 * Session extension menu (Admin → Sessions)
 *
 * Opens whenever staff add time to — or go to end — a live session.
 * It checks the original therapist's calendar in real time and, when
 * they're booked, offers a curated list of free therapists who do the
 * same treatment. The whole request is capped at two hours (120 min).
 * --------------------------------------------------------------- */
(function () {
  const dialog = document.getElementById('extendDialog');
  if (!dialog) return;

  const form        = document.getElementById('extendForm');
  const bookingIn   = document.getElementById('exBookingId');
  const endBooking  = document.getElementById('exEndBookingId');
  const therapistIn = document.getElementById('exTherapistId');
  const minutesIn   = document.getElementById('exMinutes');
  const chips       = document.getElementById('exChips');
  const range       = document.getElementById('exRange');
  const output      = document.getElementById('exOutput');
  const limit       = document.getElementById('exLimit');
  const avail       = document.getElementById('exAvail');
  const alt         = document.getElementById('exAlt');
  const altList     = document.getElementById('exAltList');
  const chargeBox   = document.getElementById('exCharge');
  const sub         = document.getElementById('exSub');
  const confirmBtn  = document.getElementById('exConfirm');

  const MAX = (range && +range.max) || 120;
  const STORE_KEY = 'kiro.extension.state';
  const state = { booking: null, minutes: 30, therapist: null };
  let controller = null;

  const fmt = (m) => m >= 60
    ? (m % 60 ? `${Math.floor(m / 60)} h ${m % 60} min` : `${m / 60} hour${m > 60 ? 's' : ''}`)
    : `${m} min`;
  const money = (n) => '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: 2 });

  // Minutes → keeps the chips, slider, hidden field and the limit hint in sync.
  function setMinutes(m) {
    m = Math.max(5, Math.min(MAX, m));
    state.minutes = m;
    if (range) range.value = m;
    if (output) output.textContent = fmt(m);
    if (minutesIn) minutesIn.value = m;
    if (chips) chips.querySelectorAll('[data-min]').forEach((b) => b.classList.toggle('is-active', +b.dataset.min === m));
    if (limit) {
      const near = m >= MAX - 30;
      limit.classList.toggle('is-near', near && m < MAX);
      limit.classList.toggle('is-max', m >= MAX);
      limit.textContent = m >= MAX
        ? 'Maximum reached — 2 hours (120 min) is the most allowed per extension.'
        : near
          ? `${fmt(m)} — approaching the 2-hour (120 min) limit.`
          : 'Maximum 2 hours (120 min) per extension.';
    }
  }

  function showAlternatives(list) {
    altList.innerHTML = '';
    if (!list.length) { alt.hidden = true; return; }
    list.forEach((t, i) => {
      const label = document.createElement('label');
      label.className = 'extend-alt-opt';
      label.innerHTML =
        `<input type="radio" name="exAltPick" value="${t.id}" ${i === 0 ? 'checked' : ''}>` +
        `<span><strong>${t.name}</strong>${t.specialization ? `<em>${t.specialization}</em>` : ''}</span>`;
      altList.appendChild(label);
    });
    alt.hidden = false;
    altList.querySelectorAll('input[name=exAltPick]').forEach((r) =>
      r.addEventListener('change', () => { state.therapist = +r.value; therapistIn.value = r.value; confirmBtn.disabled = false; }));
  }

  function check() {
    if (!state.booking) return;
    avail.className = 'extend-avail is-loading';
    avail.innerHTML = '<span class="sub">Checking availability…</span>';
    confirmBtn.disabled = true;

    if (controller) controller.abort();
    controller = new AbortController();
    const params = new URLSearchParams({ booking_id: state.booking, minutes: state.minutes });

    fetch('session_extension_check.php?' + params, { signal: controller.signal })
      .then((r) => r.json())
      .then((d) => {
        if (!d.ok) throw new Error(d.error || 'That window can no longer be extended.');
        if (sub) sub.textContent = `Extra time ${d.window.start} → ${d.window.end}`;
        chargeBox.hidden = false;
        chargeBox.textContent = `Extra charge ${money(d.charge)} — charged pro-rata and added to the bill.`;

        if (d.original.free) {
          state.therapist = d.original.id;
          therapistIn.value = d.original.id;
          avail.className = 'extend-avail is-ok';
          avail.innerHTML = `<strong>${d.original.name}</strong> is free for this window.`;
          alt.hidden = true;
          confirmBtn.disabled = false;
        } else if (d.alternatives.length) {
          avail.className = 'extend-avail is-warn';
          avail.innerHTML = `<strong>${d.original.name}</strong> is booked during this window. Pick another therapist below — they do the same treatment and are free.`;
          showAlternatives(d.alternatives);
          state.therapist = d.alternatives[0].id;
          therapistIn.value = d.alternatives[0].id;
          confirmBtn.disabled = false;
        } else {
          avail.className = 'extend-avail is-error';
          avail.innerHTML = `No therapist is free for a ${fmt(state.minutes)} extension right now. Try a shorter time.`;
          alt.hidden = true;
          confirmBtn.disabled = true;
        }
      })
      .catch((err) => {
        if (err.name === 'AbortError') return;
        avail.className = 'extend-avail is-error';
        avail.textContent = err.message || 'Could not check availability. Please try again.';
        confirmBtn.disabled = true;
      });
  }

  const saveState = () => { try { sessionStorage.setItem(STORE_KEY, JSON.stringify(state)); } catch (e) {} };
  const loadState = () => { try { return JSON.parse(sessionStorage.getItem(STORE_KEY)) || null; } catch (e) { return null; } };

  function open(btn) {
    const booking = btn.dataset.booking;
    state.booking = booking;
    state.therapist = null;
    therapistIn.value = '';
    // Remember the last amount chosen for this booking if the user navigated away.
    const remembered = loadState();
    state.minutes = (remembered && remembered.booking === booking && remembered.minutes) ? remembered.minutes : 30;
    if (bookingIn) bookingIn.value = booking;
    if (endBooking) endBooking.value = booking;
    chargeBox.hidden = true;
    alt.hidden = true;
    setMinutes(state.minutes);
    if (sub) sub.textContent = (btn.dataset.client || 'This session') + (btn.dataset.therapist ? ' · ' + btn.dataset.therapist : '');
    dialog.showModal();
    dialog.dispatchEvent(new Event('opened'));
    check();
  }

  document.querySelectorAll('[data-extend-open]').forEach((btn) => {
    btn.addEventListener('click', (ev) => {
      ev.preventDefault();          // open the menu first — don't end the session straight away
      open(btn);
    });
  });

  if (chips) chips.querySelectorAll('[data-min]').forEach((b) =>
    b.addEventListener('click', () => { setMinutes(+b.dataset.min); saveState(); check(); }));
  if (range) {
    range.addEventListener('input', () => setMinutes(+range.value));
    range.addEventListener('change', () => { saveState(); check(); });
  }
  if (form) form.addEventListener('submit', (ev) => {
    if (confirmBtn.disabled || !state.therapist) { ev.preventDefault(); }
  });
  setMinutes(30);
})();
