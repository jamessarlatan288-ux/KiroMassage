/* Booking wizard — client/book.php
 * Steps: 1 treatment + method → 2 therapist → 3 schedule → 4 details → 5 confirm
 *
 * Step 1 asks HOW to book: automatic (we find the earliest free time) or manual
 * (the client picks from a calendar). Both paths use the same customer form and
 * the same server-side re-validation in process_booking.php.
 */
(function () {
  const D = window.BOOKING_DATA;
  if (!D) return;

  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const peso = (n) => '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: 0 });
  const fmtTime = (hm) => {
    const [h, m] = String(hm).split(':').map(Number);
    return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
  };
  const parseDate = (ymd) => { const [y, m, d] = ymd.split('-').map(Number); return new Date(y, m - 1, d); };
  const toYmd = (dt) => `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;
  const longDate = (ymd) => parseDate(ymd).toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' });
  const shortDate = (ymd) => parseDate(ymd).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });

  const ratingHtml = (r) => r
    ? `<span class="rating"><span class="stars" style="--rating:${r.avg}" role="img" aria-label="${r.avg} out of 5 stars">★★★★★</span> <strong>${r.avg.toFixed(1)}</strong> <span class="rating-n">(${r.count})</span></span>`
    : '<span class="rating rating-new">New — no reviews yet</span>';
  const payMethod = () => (document.querySelector('input[name="payment_method"]:checked') || {}).value || 'cash';

  const state = {
    step: 1, method: null,
    service: null, therapist: null, anyTherapist: false,
    date: null, time: null,
    auto: null,            // { appointment, alternatives, accepted, selected }
    autoSeen: {},          // "date|H:i|therapist_id" already offered (Find another time)
    calMonth: D.today.slice(0, 7), calDays: {},
    serviceAvail: null,    // { <serviceId>: {found, date, time, therapist_name} } for Automatic mode
    availWindow: 30,
  };

  /* ---------- step 1: method + treatment ---------- */
  function renderMethodCards() {
    document.querySelectorAll('#methodCards .method-card').forEach((card) => {
      const inp = card.querySelector('input');
      inp.checked = inp.value === state.method;
      card.classList.toggle('is-selected', inp.checked);
    });
  }

  function setMethod(m) {
    state.method = m;
    if (m !== 'auto') state.anyTherapist = false;   // "any therapist" only makes sense with automatic
    if (state.anyTherapist) state.therapist = null;
    state.time = null;
    state.auto = null;
    state.autoSeen = {};
    if (m === 'auto') loadServiceAvailability();    // Automatic lists only truly bookable treatments
    renderMethodCards();
    applyServiceAvailability();
    sync();
  }

  function renderServices() {
    const pre = D.preselect.therapist ? D.therapists.find((t) => t.id === D.preselect.therapist) : null;
    $('serviceChoices').innerHTML = D.services.map((s) => {
      const offered = !pre || pre.services.includes(s.id);
      return `
      <label class="choice ${offered ? '' : 'is-disabled'}" data-sid="${s.id}" data-offered="${offered ? 1 : 0}">
        <input type="radio" name="_service" value="${s.id}" ${offered ? '' : 'disabled'}>
        <span class="choice-body">
          <span class="choice-title">${esc(s.name)}</span>
          <span class="choice-desc">${esc(s.desc || '')}</span>
          ${offered ? '' : `<span class="choice-desc">Not offered by ${esc(pre.name)}</span>`}
          <span class="choice-desc js-unavail" hidden></span>
        </span>
        <span class="choice-side"><strong>${peso(s.price)}</strong><span>${s.duration} min</span></span>
      </label>`;
    }).join('') || '<p class="empty">No treatments are available online right now.</p>';

    $('serviceChoices').querySelectorAll('input').forEach((inp) => {
      inp.addEventListener('change', () => {
        state.service = D.services.find((s) => s.id === Number(inp.value));
        if (state.therapist && !state.therapist.services.includes(state.service.id)) state.therapist = null;
        state.time = null;
        state.auto = null;
        state.autoSeen = {};
        state.calDays = {};
        if (state.date) { /* keep the chosen day — the month list reloads on step 3 */ }
        sync();
      });
    });

    applyServiceAvailability();
  }

  /* ---------- step 1: which treatments are actually bookable ----------
   * In Automatic mode we only offer treatments that have a genuinely free
   * slot within the scan window. Manual mode keeps every treatment (the
   * client can pick any date on the calendar). The list comes from
   * api/service_availability.php — never invented on the client. */
  let availReq = 0;
  function loadServiceAvailability() {
    if (state.serviceAvail !== null) { applyServiceAvailability(); return; }
    const req = ++availReq;
    fetch('api/service_availability.php')
      .then((r) => r.json())
      .then((data) => {
        if (req !== availReq) return;
        state.availWindow = data.window || 30;
        state.serviceAvail = {};
        (data.services || []).forEach((s) => { state.serviceAvail[s.id] = s; });
        applyServiceAvailability();
      })
      .catch(() => { /* leave the full list in place if the check fails */ });
  }

  function applyServiceAvailability() {
    const useAvail = state.method === 'auto' && state.serviceAvail !== null;
    document.querySelectorAll('#serviceChoices .choice').forEach((label) => {
      const sid = Number(label.dataset.sid);
      const inp = label.querySelector('input');
      const note = label.querySelector('.js-unavail');
      const offered = label.dataset.offered === '1';
      const info = useAvail ? state.serviceAvail[sid] : null;
      const noSlot = offered && info && !info.found;
      const disabled = !offered || noSlot;

      label.classList.toggle('is-disabled', disabled);
      inp.disabled = disabled;
      if (note) {
        note.hidden = !noSlot;
        note.textContent = noSlot
          ? `No free times in the next ${state.availWindow} days — try Manual scheduling or call us.`
          : '';
      }
      // Don't leave an unbookable treatment checked while in Automatic mode.
      if (disabled && inp.checked && state.step === 1) {
        inp.checked = false;
        state.service = null;
        state.time = null;
        state.auto = null;
        sync();
      }
    });
  }

  /* ---------- step 2: therapist ---------- */
  function renderTherapists() {
    const list = D.therapists.filter((t) => state.service && t.services.includes(state.service.id));
    $('therapistHint').textContent = state.service ? `Therapists who offer ${state.service.name}:` : '';

    const anyCard = state.method === 'auto'
      ? `<label class="choice ${state.anyTherapist ? 'is-selected' : ''}">
           <input type="radio" name="_therapist" value="any" ${state.anyTherapist ? 'checked' : ''}>
           <span class="choice-body">
             <span class="choice-title">Any available therapist</span>
             <span class="choice-desc">We’ll book you with whoever is free soonest. You can still change it later.</span>
           </span>
         </label>`
      : '';

    $('therapistChoices').innerHTML = anyCard + (list.map((t) => `
      <label class="choice">
        <input type="radio" name="_therapist" value="${t.id}" ${state.therapist && state.therapist.id === t.id ? 'checked' : ''}>
        <img class="choice-photo" src="${esc(t.photo)}" alt="">
        <span class="choice-body">
          <span class="choice-title">${esc(t.name)}</span>
          <span class="choice-desc">${esc(t.spec || '')}</span>
          ${ratingHtml(t.rating)}
        </span>
      </label>`).join('') || '<p class="empty">Nobody offers this treatment at the moment. Go back and choose another.</p>');

    $('therapistChoices').querySelectorAll('input').forEach((inp) => {
      inp.addEventListener('change', () => {
        if (inp.value === 'any') { state.anyTherapist = true; state.therapist = null; }
        else { state.anyTherapist = false; state.therapist = D.therapists.find((t) => t.id === Number(inp.value)); }
        state.time = null;
        state.auto = null;
        state.autoSeen = {};
        state.calDays = {};
        sync();
      });
    });
  }

  /* ---------- step 3a: manual calendar ---------- */
  const monthKey = (dt) => `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}`;

  function renderCalendar() {
    const grid = $('calGrid');
    const [y, m] = state.calMonth.split('-').map(Number);
    const first = new Date(y, m - 1, 1);
    const daysInMonth = new Date(y, m, 0).getDate();
    $('calLabel').textContent = first.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });

    let html = '';
    for (let i = 0; i < first.getDay(); i++) html += '<span class="cal-cell is-blank"></span>';
    for (let d = 1; d <= daysInMonth; d++) {
      const ymd = `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
      const info = state.calDays[ymd];
      const sel = state.date === ymd;
      html += `<button type="button" class="cal-cell ${info ? 'is-free' : 'is-off'} ${sel ? 'is-selected' : ''}"
                 ${info ? '' : 'disabled'} data-date="${ymd}"
                 title="${info ? info.n + ' free time' + (info.n === 1 ? '' : 's') + ', from ' + fmtTime(info.first) : 'No free times'}">
                 <span class="cal-day">${d}</span>
               </button>`;
    }
    grid.innerHTML = html;
    grid.querySelectorAll('button[data-date]:not([disabled])').forEach((b) => b.addEventListener('click', () => {
      state.date = b.dataset.date;
      state.time = null;
      renderCalendar();
      loadSlots();
      sync();
    }));

    const today = parseDate(D.today);
    const lastMonth = monthKey(new Date(today.getTime() + D.windowDays * 864e5));
    $('calPrev').disabled = state.calMonth <= monthKey(today);
    $('calNext').disabled = state.calMonth >= lastMonth;
  }

  let calReq = 0;
  function loadMonth(month) {
    if (!state.service) return;
    state.calMonth = month;
    const req = ++calReq;
    $('calGrid').innerHTML = '<p class="cal-loading muted">Checking the diary…</p>';
    const tid = state.therapist ? state.therapist.id : 0;
    fetch(`api/calendar.php?service_id=${state.service.id}&therapist_id=${tid}&month=${month}`)
      .then((r) => r.json())
      .then((data) => {
        if (req !== calReq) return;
        state.calDays = data.days || {};
        renderCalendar();
      })
      .catch(() => {
        if (req !== calReq) return;
        state.calDays = {};
        $('calGrid').innerHTML = '<p class="empty">Could not load the calendar. Check your connection and try again.</p>';
      });
  }

  let slotReq = 0;
  function loadSlots() {
    const area = $('slotArea');
    if (!state.date || !state.therapist || !state.service) {
      area.innerHTML = state.date && !state.therapist
        ? '<p class="empty">Pick a therapist on the previous step to see times.</p>'
        : '';
      return;
    }
    const req = ++slotReq;
    area.innerHTML = '<p class="is-loading">Checking free times…</p>';
    fetch(`api/availability.php?therapist_id=${state.therapist.id}&service_id=${state.service.id}&date=${state.date}`)
      .then((r) => r.json())
      .then((data) => {
        if (req !== slotReq) return;
        const slots = data.slots || [];
        if (!slots.length) {
          area.innerHTML = `<p class="empty">${esc(state.therapist.name)} has no free times on ${longDate(state.date)}. Try another day.</p>`;
          return;
        }
        const groups = { Morning: [], Afternoon: [], Evening: [] };
        slots.forEach((s) => { const h = +s.slice(0, 2); groups[h < 12 ? 'Morning' : h < 17 ? 'Afternoon' : 'Evening'].push(s); });
        area.innerHTML = Object.entries(groups).filter(([, v]) => v.length).map(([label, v]) => `
          <div class="slot-group"><h3>${label}</h3><div class="slot-grid">
            ${v.map((s) => `<button type="button" class="slot ${state.time === s ? 'is-selected' : ''}" aria-pressed="${state.time === s}" data-time="${s}">${fmtTime(s)}</button>`).join('')}
          </div></div>`).join('');
        area.querySelectorAll('.slot').forEach((b) => b.addEventListener('click', () => {
          state.time = b.dataset.time;
          area.querySelectorAll('.slot').forEach((x) => { x.classList.toggle('is-selected', x === b); x.setAttribute('aria-pressed', x === b); });
          sync();
        }));
      })
      .catch(() => { if (req === slotReq) area.innerHTML = '<p class="empty">Could not load times. Check your connection and try again.</p>'; });
  }

  /* ---------- step 3b: automatic scheduling ---------- */
  const candKey = (c) => `${c.date}|${c.time}|${c.therapist_id}`;

  /* Mirror whichever candidate is currently chosen into the booking state so
   * the summary, the hidden form fields and the review step stay in step with
   * the card the client tapped. Reads ONE candidate only — it never mutates or
   * reuses any other card's data. */
  function applyAutoSelection(a) {
    const c = !a ? null
      : (a.selected === 'rec' ? a.appointment
        : (a.selected != null ? a.alternatives[a.selected] : null));
    if (!c) { state.date = null; state.time = null; return; }
    state.date = c.date;
    state.time = c.time;
    state.therapist = D.therapists.find((t) => t.id === c.therapist_id) || state.therapist;
    state.anyTherapist = false;
  }

  let autoReq = 0;
  function runAutoSchedule(more = false) {
    const box = $('autoResult');
    if (!state.service) { box.innerHTML = ''; return; }
    const req = ++autoReq;

    // Keep everything we are currently showing. If "Find another time" comes
    // back empty we restore this, so the client never loses the cards in view.
    const prev = state.auto;

    // A fresh search starts a new "seen" set; "Find another time" builds on it.
    if (!more) {
      state.autoSeen = {};
      state.auto = null;
      applyAutoSelection(null);
    }
    box.innerHTML = `<p class="is-loading">${more ? 'Looking for other times…' : 'Finding the best available time…'}</p>`;
    if (!more) $('autoActions').hidden = true;
    sync();

    const tid = state.therapist ? state.therapist.id : 0;
    const from = D.preselect.date && D.preselect.date >= D.today ? D.preselect.date : D.today;
    const seen = Object.keys(state.autoSeen);
    const url = `api/auto_schedule.php?service_id=${state.service.id}&therapist_id=${tid}&date=${from}`
      + (seen.length ? `&exclude=${encodeURIComponent(seen.join(','))}` : '');

    fetch(url)
      .then((r) => r.json())
      .then((data) => {
        if (req !== autoReq) return;
        if (!data.found) {
          if (more) {
            // Nothing new to add — bring back the set that was on screen and
            // tell the client, instead of leaving empty cards behind.
            state.auto = prev;
            applyAutoSelection(prev);
            renderAutoResult();
            sync();
            showNoSchedulePopup();
          } else {
            state.auto = null;
            box.innerHTML = `<div class="auto-none">
                <strong>No available appointment found.</strong>
                <p>Please choose another date or use Manual Scheduling.</p>
                <button type="button" class="btn btn-ghost btn-sm" data-goto-manual>Switch to manual scheduling</button>
              </div>`;
            box.querySelector('[data-goto-manual]').addEventListener('click', () => setMethod('manual'));
            $('autoActions').hidden = true;
            sync();
          }
          return;
        }
        const list = [data.appointment, ...(data.alternatives || [])];
        list.forEach((c) => { state.autoSeen[candKey(c)] = true; });
        state.auto = {
          appointment: data.appointment,
          alternatives: data.alternatives || [],
          accepted: false,
          selected: null,
        };
        applyAutoSelection(state.auto);
        renderAutoResult();
        sync();
      })
      .catch(() => {
        if (req !== autoReq) return;
        if (more && prev) {
          state.auto = prev;
          applyAutoSelection(prev);
          renderAutoResult();
          sync();
        } else {
          box.innerHTML = '<p class="empty">Could not reach the scheduler. Check your connection, or switch to manual scheduling.</p>';
        }
      });
  }

  function renderAutoResult() {
    const box = $('autoResult');
    const a = state.auto;
    if (!a || !a.appointment) { box.innerHTML = ''; $('autoActions').hidden = true; return; }
    $('autoActions').hidden = false;

    // The card at the top always shows the client's CURRENT choice: the
    // auto-recommended slot until they pick something else, or the alternative
    // they tapped. An explicit choice is never overwritten by the recommendation.
    const fromAlt = a.selected != null && a.selected !== 'rec';
    const shown   = a.selected === 'rec' ? a.appointment
                  : (fromAlt ? a.alternatives[a.selected] : null);
    const card    = shown || a.appointment;        // default view = the recommendation
    const chosen  = !!shown;

    const alts = a.alternatives.length
      ? `<div class="auto-alts"><h4>Other available times</h4><div class="auto-alt-list">
          ${a.alternatives.map((x, i) => `<button type="button" class="auto-alt ${a.selected === i ? 'is-selected' : ''}"
              data-alt="${i}" aria-pressed="${a.selected === i}">
              <strong>${shortDate(x.date)}</strong><span>${fmtTime(x.time)} – ${fmtTime(x.end_time)} · ${esc(x.therapist_name)}</span></button>`).join('')}
         </div></div>`
      : '';

    box.innerHTML = `
      <div class="auto-card ${chosen ? 'is-accepted' : ''}">
        <span class="auto-tag">${fromAlt ? 'Your selected time' : 'Recommended appointment'}</span>
        <div class="auto-when">
          <strong>${longDate(card.date)}</strong>
          <span class="auto-time">${fmtTime(card.time)} – ${fmtTime(card.end_time)}</span>
        </div>
        <dl class="auto-meta">
          <div><dt>Therapist</dt><dd>${esc(card.therapist_name)}</dd></div>
          <div><dt>Treatment</dt><dd>${esc(state.service.name)} · ${state.service.duration} min</dd></div>
        </dl>
        <div class="auto-btns">
          ${chosen
            ? `<span class="auto-ok">Selected — booking summary updated below</span>
               <button type="button" class="btn btn-ghost btn-sm" data-decline>Clear</button>`
            : `<button type="button" class="btn btn-primary btn-sm" data-accept>Accept this time</button>`}
        </div>
      </div>${alts}`;

    box.querySelectorAll('[data-accept]').forEach((b) => b.addEventListener('click', () => selectAutoCandidate('rec')));
    box.querySelectorAll('[data-decline]').forEach((b) => b.addEventListener('click', clearAutoSelection));
    box.querySelectorAll('[data-alt]').forEach((b) => b.addEventListener('click', () => selectAutoCandidate(Number(b.dataset.alt))));
  }

  /* Pick ONE suggestion. Only the chosen card's "selected" state changes — no
   * other card's date, time or therapist is ever touched. */
  function selectAutoCandidate(which) {
    const a = state.auto;
    if (!a) return;
    const c = which === 'rec' ? a.appointment : a.alternatives[which];
    if (!c) return;
    a.selected = which;
    a.accepted = true;
    applyAutoSelection(a);
    renderAutoResult();
    sync();
  }

  function clearAutoSelection() {
    const a = state.auto;
    if (!a) return;
    a.selected = null;
    a.accepted = false;
    applyAutoSelection(a);
    renderAutoResult();
    sync();
  }

  /* ---------- "no more times" popup ---------- */
  function showNoSchedulePopup() {
    let dlg = $('autoNoneModal');
    if (!dlg) {
      dlg = document.createElement('div');
      dlg.id = 'autoNoneModal';
      dlg.className = 'modal';
      dlg.hidden = true;
      dlg.innerHTML = `
        <div class="modal-backdrop" data-close-modal></div>
        <div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="autoNoneTitle">
          <h3 id="autoNoneTitle" class="modal-title">No Available Schedule</h3>
          <p class="modal-body">No other available schedules for this therapist. Please try again later or choose another therapist.</p>
          <div class="modal-actions">
            <button type="button" class="btn btn-primary btn-sm" data-close-modal>Got it</button>
          </div>
        </div>`;
      document.body.appendChild(dlg);
      dlg.addEventListener('click', (e) => { if (e.target.closest('[data-close-modal]')) hideNoSchedulePopup(); });
      document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !dlg.hidden) hideNoSchedulePopup(); });
    }
    dlg.hidden = false;
    const btn = dlg.querySelector('.modal-actions .btn');
    if (btn) btn.focus();
  }

  function hideNoSchedulePopup() {
    const dlg = $('autoNoneModal');
    if (dlg) dlg.hidden = true;
  }

  /* ---------- step 5: review ---------- */
  function renderReview() {
    const v = (id) => $(id).value.trim();
    const fullName = [v('first_name'), v('last_name')].filter(Boolean).join(' ');
    const rows = [
      ['Treatment', `${esc(state.service.name)} <span class="muted">(${state.service.duration} min)</span>`],
      ['Scheduling', state.method === 'auto' ? 'Automatic — best available time' : 'Manual — my own choice'],
      ['Therapist', esc(state.therapist.name)],
      ['Date', longDate(state.date)],
      ['Time', fmtTime(state.time)],
      ['Name', esc(fullName)],
      ['Mobile', esc(v('phone'))],
    ];
    if (v('email')) rows.push(['Email', esc(v('email'))]);
    if (v('notes')) rows.push(['Notes', esc(v('notes'))]);
    rows.push(['Total', `<strong>${peso(state.service.price)}</strong>`]);
    $('reviewList').innerHTML = rows.map(([k, val]) => `<div><dt>${k}</dt><dd>${val}</dd></div>`).join('');
  }

  /* ---------- state → UI ---------- */
  function sync() {
    $('f_service').value = state.service ? state.service.id : '';
    $('f_therapist').value = state.therapist ? state.therapist.id : '';
    $('f_date').value = state.date || '';
    $('f_time').value = state.time || '';
    $('f_method').value = state.method || '';

    const set = (id, text) => { const el = $(id); el.innerHTML = text || '—'; el.classList.toggle('muted', !text); };
    set('sumService', state.service && esc(state.service.name));
    set('sumMethod', state.method === 'auto' ? 'Automatic scheduling' : state.method === 'manual' ? 'Manual scheduling' : '');
    set('sumTherapist', state.therapist && esc(state.therapist.name));
    set('sumDate', state.date && longDate(state.date));
    set('sumTime', state.time && fmtTime(state.time));
    $('sumPrice').textContent = state.service ? peso(state.service.price) : '—';
    document.querySelectorAll('.js-amount').forEach((el) => { el.textContent = state.service ? peso(state.service.price) : ''; });

    // Keep the generated QR (and its tap-to-open link) pointed at the chosen amount
    const qr = document.querySelector('[data-gcash-qr]');
    if (qr && state.service) {
      const src = 'api/gcash_qr.php?amt=' + encodeURIComponent(state.service.price);
      qr.src = src;
      const dl = document.querySelector('a[download][href^="api/gcash_qr.php"]');
      if (dl) dl.href = src + '&download=1';
      const tap = document.querySelector('[data-gcash-qr-link]');
      if (tap) tap.href = 'gcash_slip.php?amt=' + encodeURIComponent(state.service.price);
    }
    const gc = payMethod() === 'gcash';
    if ($('gcashPanel')) $('gcashPanel').hidden = !gc;
    const proofInput = $('gcash_proof');
    if (proofInput) proofInput.required = gc;
    $('sumPay').textContent = gc ? 'Paying now with GCash.' : 'Pay at the studio after your session.';
    $('submitBtn').lastChild.textContent = gc ? ' Confirm & submit payment' : ' Confirm booking';

    // Which scheduling panel is on screen
    if ($('autoPanel')) $('autoPanel').hidden = state.method !== 'auto';
    if ($('manualPanel')) $('manualPanel').hidden = state.method !== 'manual';
  }

  function stepError(n) {
    if (n === 1 && !state.method) return 'Choose automatic or manual scheduling to continue.';
    if (n === 1 && !state.service) return 'Choose a treatment to continue.';
    if (n === 2 && !state.therapist && !state.anyTherapist) return 'Choose a therapist to continue.';
    if (n === 3 && state.method === 'auto' && (!state.auto || !state.auto.accepted)) {
      return 'Accept the suggested appointment to continue, find another time, or switch to manual scheduling.';
    }
    if (n === 3 && state.method === 'manual' && (!state.date || !state.time)) return 'Pick a date and a time to continue.';
    if (n === 5 && payMethod() === 'gcash' && !$('gcash_proof').files.length) {
      return 'Upload the actual GCash transaction receipt to submit this payment, or choose “Pay at the studio”.';
    }
    if (n === 4) {
      if (!$('first_name').value.trim()) return 'Enter your first name.';
      if (!$('last_name').value.trim()) return 'Enter your last name.';
      const phone = $('phone').value.trim();
      if (!/^\d{11}$/.test(phone)) return 'Enter a mobile number with exactly 11 digits — numbers only.';
      const email = $('email').value.trim();
      if (email && !/^\S+@\S+\.\S+$/.test(email)) return 'That email address doesn’t look right.';
    }
    return null;
  }

  function showAlert(msg) {
    const a = $('stepAlert');
    a.textContent = msg || '';
    a.hidden = !msg;
  }

  function go(n, initial) {
    state.step = n;
    showAlert(null);
    document.querySelectorAll('.step').forEach((el) => { el.hidden = Number(el.dataset.step) !== n; });
    document.querySelectorAll('[data-step-tab]').forEach((el) => {
      const i = Number(el.dataset.stepTab);
      el.classList.toggle('is-current', i === n);
      el.classList.toggle('is-done', i < n);
      if (i === n) el.setAttribute('aria-current', 'step'); else el.removeAttribute('aria-current');
    });
    $('backBtn').hidden = n === 1;
    $('nextBtn').hidden = n === 5;
    $('submitBtn').hidden = n !== 5;

    if (n === 2) renderTherapists();
    if (n === 3) {
      sync();
      if (state.method === 'auto') {
        if (!state.auto) runAutoSchedule();
      } else {
        const start = state.date || (D.preselect.date && D.preselect.date >= D.today ? D.preselect.date : D.today);
        loadMonth(start.slice(0, 7));
        if (state.date) loadSlots();
      }
    }
    if (n === 5) renderReview();
    if (initial) return;
    const panel = $('bookingForm');
    if (panel.getBoundingClientRect().top < 0) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    const legend = panel.querySelector(`.step[data-step="${n}"] legend`);
    if (legend) { legend.tabIndex = -1; legend.focus({ preventScroll: true }); }
  }

  /* ---------- events ---------- */
  document.querySelectorAll('input[name="scheduling_method"]').forEach((r) => r.addEventListener('change', () => setMethod(r.value)));
  $('nextBtn').addEventListener('click', () => {
    const err = stepError(state.step);
    if (err) { showAlert(err); return; }
    go(state.step + 1);
  });
  $('backBtn').addEventListener('click', () => go(state.step - 1));
  $('calPrev').addEventListener('click', () => {
    const [y, m] = state.calMonth.split('-').map(Number);
    loadMonth(monthKey(new Date(y, m - 2, 1)));
  });
  $('calNext').addEventListener('click', () => {
    const [y, m] = state.calMonth.split('-').map(Number);
    loadMonth(monthKey(new Date(y, m, 1)));
  });
  $('autoRetry').addEventListener('click', () => runAutoSchedule(true));
  $('bookingForm').addEventListener('submit', (e) => {
    for (let i = 1; i <= 5; i++) { const err = stepError(i); if (err) { e.preventDefault(); go(i); showAlert(err); return; } }
    $('submitBtn').disabled = true;
    $('submitBtn').textContent = 'Booking…';
  });

  document.querySelectorAll('input[name="payment_method"]').forEach((r) => r.addEventListener('change', sync));
  $('bookingForm').addEventListener('input', () => showAlert(null));

  /* ---------- start ---------- */
  renderServices();
  renderMethodCards();
  loadServiceAvailability();   // prefetch so Automatic filters the list instantly

  if (D.preselect.service) {
    const inp = document.querySelector(`#serviceChoices input[value="${D.preselect.service}"]:not(:disabled)`);
    if (inp) { inp.checked = true; state.service = D.services.find((s) => s.id === D.preselect.service); }
  }
  if (D.preselect.therapist) {
    const t = D.therapists.find((x) => x.id === D.preselect.therapist);
    if (t && (!state.service || t.services.includes(state.service.id))) state.therapist = t;
  }
  if (D.preselect.method) setMethod(D.preselect.method); else sync();

  // Jump ahead if the visitor arrived with choices already made
  const startStep = !state.method ? 1
    : (state.service && (state.therapist || state.anyTherapist)) ? 3
    : state.service ? 2 : 1;
  go(startStep, true);
})();
