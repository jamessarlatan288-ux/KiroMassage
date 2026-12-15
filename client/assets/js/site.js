// Footer feedback: only ask for a therapist when the feedback is about one.
(function () {
  var form = document.querySelector('.footer-feedback-form');
  if (!form) return;
  var target = form.querySelector('select[name="target"]');
  var wrap = form.querySelector('[data-therapist-field]');
  var select = wrap && wrap.querySelector('select[name="therapist_id"]');
  if (!target || !wrap || !select) return;
  function sync() {
    var isTherapist = target.value === 'therapist';
    wrap.hidden = !isTherapist;
    select.required = isTherapist;
    if (!isTherapist) select.value = '';
  }
  target.addEventListener('change', sync);
  sync();
})();

// Client site: mobile menu toggle
(function () {
  var btn = document.getElementById('navToggle');
  var nav = document.getElementById('siteNav');
  if (!btn || !nav) return;
  btn.addEventListener('click', function () {
    var open = nav.classList.toggle('is-open');
    btn.setAttribute('aria-expanded', open);
  });
})();

// GCash receipt OCR preview — reads the chosen screenshot and shows what was found.
// (Server-side OCR; the result is only a reading, never proof of payment.)
(function () {
  var TAGS = { match: 'matches booking', mismatch: 'differs', unknown: 'couldn’t read' };
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function money(n) {
    return (n == null) ? '—' : '₱' + Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function note(msg) { return '<p class="ocr-note">' + msg + '</p>'; }

  document.addEventListener('change', function (ev) {
    var input = ev.target;
    if (!input || input.tagName !== 'INPUT' || input.type !== 'file' || input.name !== 'gcash_proof') return;
    var form = input.closest('form');
    var box = form && form.querySelector('[data-ocr-preview]');
    if (!box) return;
    var file = input.files && input.files[0];
    if (!file) { box.hidden = true; box.innerHTML = ''; return; }

    box.hidden = false;
    box.innerHTML = '<p class="ocr-loading">Reading your receipt…</p>';

    var fd = new FormData();
    fd.append('gcash_proof', file);
    var csrf = form.querySelector('input[name="_csrf"]');
    if (csrf) fd.append('_csrf', csrf.value);
    var bid = form.querySelector('input[name="booking_id"]');
    if (bid && bid.value) fd.append('booking_id', bid.value);

    fetch('api/ocr_receipt.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
      .then(function (d) {
        if (!d.ok) {
          box.innerHTML = note('We couldn’t read that screenshot automatically — no problem, you can type the reference number below or leave it blank.');
          return;
        }
        var rows = '';
        if (d.checks && d.checks.length) {
          d.checks.forEach(function (c) {
            var tag = (c.status && c.status !== 'unknown') ? '<em class="ocr-tag ocr-' + esc(c.status) + '">' + TAGS[c.status] + '</em>' : '';
            rows += '<li class="ocr-line"><span class="ocr-k">' + esc(c.label) + '</span><span class="ocr-v">' + esc(c.found) + '</span>' + tag + '</li>';
          });
        } else {
          if (d.ref) rows += '<li class="ocr-line"><span class="ocr-k">Reference No.</span><span class="ocr-v">' + esc(d.ref) + '</span></li>';
          if (d.amount != null) rows += '<li class="ocr-line"><span class="ocr-k">Amount</span><span class="ocr-v">' + money(d.amount) + '</span></li>';
          if (d.date) rows += '<li class="ocr-line"><span class="ocr-k">Date</span><span class="ocr-v">' + esc(d.date) + '</span></li>';
          if (d.time) rows += '<li class="ocr-line"><span class="ocr-k">Transaction time</span><span class="ocr-v">' + esc(d.time) + '</span></li>';
          if (d.recipient) rows += '<li class="ocr-line"><span class="ocr-k">Recipient</span><span class="ocr-v">' + esc(d.recipient) + '</span></li>';
        }
        box.innerHTML =
          '<div class="ocr-head"><strong>What we read from your receipt</strong>' +
          '<span class="ocr-badge">' + (d.confidence >= 75 ? 'Read clearly' : 'Partly read') + '</span></div>' +
          '<ul class="ocr-list">' + (rows || '<li class="ocr-line"><span class="ocr-v">Nothing clear found — enter the reference number below or leave it blank.</span></li>') + '</ul>' +
          note('We still check every payment by hand — this reading is not confirmation of payment.');

        var refField = form.querySelector('input[name="gcash_ref"]');
        if (refField && !refField.value && d.ref) refField.value = d.ref;
      })
      .catch(function () {
        box.innerHTML = note('We couldn’t read that screenshot — you can type the reference number below or leave it blank.');
      });
  });
})();

// Password visibility — every password field has its own eye toggle.
// Each toggle only affects the field it sits inside, and the button is
// type="button" so clicking it never submits the form.
document.addEventListener('click', function (ev) {
  var btn = ev.target.closest ? ev.target.closest('[data-toggle-password]') : null;
  if (!btn) return;
  var wrap = btn.closest('.pass-wrap');
  var input = wrap && wrap.querySelector('input');
  if (!input) return;
  var show = input.type === 'password';
  input.type = show ? 'text' : 'password';
  btn.setAttribute('aria-pressed', show ? 'true' : 'false');
  btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
});

// Copy the configured GCash account number for manual account transfers.
document.addEventListener('click', function (ev) {
  var button = ev.target.closest('.js-copy-gcash');
  if (!button) return;
  var number = button.getAttribute('data-copy') || '';
  var status = button.parentElement.querySelector('.gcash-copy-status');
  function done(ok) {
    if (status) status.textContent = ok ? 'Copied' : 'Copy failed';
    window.setTimeout(function () { if (status) status.textContent = ''; }, 2200);
  }
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(number).then(function () { done(true); }, function () { done(false); });
    return;
  }
  var field = document.createElement('textarea');
  field.value = number;
  field.setAttribute('readonly', '');
  field.style.position = 'fixed';
  field.style.opacity = '0';
  document.body.appendChild(field);
  field.select();
  var copied = document.execCommand('copy');
  field.remove();
  done(copied);
});
