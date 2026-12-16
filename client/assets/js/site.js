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

// GCash receipt check — reads the chosen screenshot IN THE BROWSER (Tesseract.js)
// and refuses anything that is not a GCash receipt BEFORE the form is submitted,
// so an unrelated photo never reaches the staff/admin panel. This runs on every
// device, including hosts (like InfinityFree) that cannot run Tesseract on the
// server. The server still re-checks on submit wherever OCR is available.
(function () {
  var CDN = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
  var INVALID = 'Invalid Receipt Image! Please upload a clear screenshot or image of your GCash transaction receipt showing the payment amount and reference number.';
  var UNCLEAR = 'We could not read the payment amount and reference number from that image. Please upload a clearer screenshot or image of your GCash transaction receipt.';

  var loading = null;
  function loadTesseract() {
    if (window.Tesseract) return Promise.resolve(window.Tesseract);
    if (!loading) {
      loading = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = CDN; s.async = true;
        s.onload = function () { window.Tesseract ? resolve(window.Tesseract) : reject(new Error('Tesseract did not load')); };
        s.onerror = function () { loading = null; reject(new Error('Could not load the receipt reader')); };
        document.head.appendChild(s);
      });
    }
    return loading;
  }

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function money(n) { return (n == null) ? '—' : '₱' + Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

  // Same wording rules as the server (shared/ocr.php): only genuine GCash receipts pass.
  function looksLikeReceipt(text) {
    return /(gcash|g-cash|express\s+send|send\s+money|sent\s+money|reference\s*(no|number|#)?|ref\.?\s*(no|#)|amount\s+sent|total\s+amount|you\s+sent|sent\s+to|pay\s+to|paid\s+to|recipient|mpin|transaction\s+(no|id|ref|date)|successful|completed|receipt)/i.test(text || '');
  }
  function parseRef(text) {
    var m = text.match(/ref(?:erence)?\s*(?:no\.?|number|#|id)?\s*[:\-]?\s*((?:\d[\s\-]?){9,22})/i);
    var ref = m ? m[1].replace(/\D/g, '') : '';
    if (!ref) { var m2 = text.match(/(?:^|\D)((?:\d[ \-]?){11}\d)(?:\D|$)/); if (m2) ref = m2[1].replace(/\D/g, ''); }
    return (ref.length >= 10 && ref.length <= 20) ? ref : '';
  }
  function parseAmount(text) {
    var cands = [], m, re = /(?:₱|php|peso)\s*([0-9][0-9,]*(?:\.\d{1,2})?)/gi;
    while ((m = re.exec(text))) { var n = parseFloat(m[1].replace(/,/g, '')); if (n > 0) cands.push(n); }
    var ma = text.match(/amount[^\d]{0,15}([0-9][0-9,]*(?:\.\d{1,2})?)/i);
    if (ma) cands.push(parseFloat(ma[1].replace(/,/g, '')));
    return cands.length ? Math.max.apply(null, cands) : null;
  }

  // Block the form (and mark the field invalid) until the receipt passes.
  function setBlocked(form, blocked, message) {
    form.dataset.receiptBlocked = blocked ? '1' : '';
    form.dataset.receiptMsg = message || '';
    var btn = form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
    if (btn) btn.disabled = blocked;
    var fi = form.querySelector('input[name="gcash_proof"]');
    if (fi) fi.setCustomValidity(blocked ? (message || 'Please upload a valid GCash receipt.') : '');
  }
  function show(box, html) { if (box) { box.hidden = false; box.innerHTML = html; } }

  document.addEventListener('change', function (ev) {
    var input = ev.target;
    if (!input || input.tagName !== 'INPUT' || input.type !== 'file' || input.name !== 'gcash_proof') return;
    var form = input.closest('form');
    if (!form) return;
    var box = form.querySelector('[data-ocr-preview]');
    var file = input.files && input.files[0];

    input.setCustomValidity('');
    if (!file) { setBlocked(form, false, ''); if (box) { box.hidden = true; box.innerHTML = ''; } return; }

    setBlocked(form, true, 'Checking the receipt…');
    show(box, '<p class="ocr-loading">Reading your receipt… this can take a few seconds the first time.</p>');

    loadTesseract()
      .then(function (T) { return T.recognize(file, 'eng'); })
      .then(function (res) {
        var text = (res && res.data && res.data.text) ? res.data.text : '';
        var ref = parseRef(text), amount = parseAmount(text);

        if (!looksLikeReceipt(text)) {                    // selfie / chat / random image
          show(box, '<p class="ocr-warn">' + esc(INVALID) + '</p>');
          setBlocked(form, true, INVALID);
          return;
        }
        if (amount === null || ref === '') {              // receipt, but unreadable details
          show(box, '<div class="ocr-verdict ov-review">' + esc(UNCLEAR) + '</div>');
          setBlocked(form, true, UNCLEAR);
          return;
        }
        show(box, '<div class="ocr-head"><strong>GCash receipt recognised</strong><span class="ocr-badge">Read clearly</span></div>' +
          '<ul class="ocr-list">' +
          '<li class="ocr-line"><span class="ocr-k">Amount</span><span class="ocr-v">' + money(amount) + '</span></li>' +
          '<li class="ocr-line"><span class="ocr-k">Reference No.</span><span class="ocr-v">' + esc(ref) + '</span></li>' +
          '</ul><p class="ocr-note">We still check every payment by hand — this reading is not confirmation of payment.</p>');
        setBlocked(form, false, '');
        var refField = form.querySelector('input[name="gcash_ref"]');
        if (refField && !refField.value) refField.value = ref;   // only fill, never overwrite
      })
      .catch(function () {
        // The reader itself could not run (e.g. offline). Don't lock the form —
        // the server still validates wherever OCR is available.
        show(box, '<p class="ocr-note">We could not check that image automatically right now. Please make sure it is a clear screenshot of your GCash receipt.</p>');
        setBlocked(form, false, '');
      });
  });

  // Belt-and-braces: never submit while the receipt is still flagged invalid.
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (form && form.dataset && form.dataset.receiptBlocked === '1') {
      ev.preventDefault();
      var fi = form.querySelector('input[name="gcash_proof"]');
      if (fi && fi.reportValidity) fi.reportValidity();
    }
  }, true);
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

// Tap the generated QR to open the GCash payment slip. The QR is already a plain
// link (target="_blank"), so with no JS it still opens the slip in a new tab —
// keeping the booking form. With JS, a short scan-then-capture animation plays
// first, then the slip opens in a new tab, matching the "scan the code" feel.
// Phone-camera scanning is unchanged: the QR payload is the same link.
(function () {
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var busy = false;

  document.addEventListener('click', function (ev) {
    var link = ev.target && ev.target.closest ? ev.target.closest('[data-gcash-qr-link]') : null;
    if (!link || busy) return;

    // No animation wanted (or a middle/long click) — let the real link run.
    if (reduce || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.button !== 0) return;

    var href = link.getAttribute('href');
    if (!href) return;

    ev.preventDefault();
    busy = true;
    var scan = link.querySelector('[data-gcash-scan]');
    if (scan) scan.hidden = false;
    link.classList.add('is-scanning');

    window.setTimeout(function () {                       // sweep the code
      link.classList.add('is-captured');                  // flash — "captured"
      window.setTimeout(function () {
        // Open the slip in a NEW tab so the booking form is kept. A scripted
        // anchor click is a navigation (not a popup) and stays within the
        // click's user activation, so it is not blocked.
        var a = document.createElement('a');
        a.href = href;
        a.target = '_blank';
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        a.remove();
        link.classList.remove('is-scanning', 'is-captured');
        if (scan) scan.hidden = true;
        busy = false;
      }, 300);
    }, 820);
  });
})();

// Mobile number rule — exactly 11 digits, numbers only, everywhere a phone can
// be entered. As the visitor types, every non-digit (letters, symbols, spaces,
// +, -) is blocked and the value is never allowed past 11 digits, with a clear
// message explaining what was refused. The full "exactly 11 digits" rule is
// re-checked in real time and on submit. The server re-checks on POST, so the
// rule still holds with JavaScript switched off.
(function () {
  var MAX = 11;
  var MSG = 'Enter a mobile number with exactly 11 digits — numbers only.';
  var MSG_NUMBERS = 'Numbers only — letters and symbols are not allowed in a mobile number.';
  var MSG_LENGTH = 'A mobile number is exactly 11 digits — no more can be added.';

  function errorEl(input) {
    var box = input.parentNode || input;
    var el = box.querySelector('.field-error');
    if (!el) {
      el = document.createElement('p');
      el.className = 'field-error';
      el.setAttribute('role', 'alert');
      el.hidden = true;
      box.appendChild(el);
    }
    return el;
  }

  function setError(input, msg) {
    var el = errorEl(input);
    input.setCustomValidity(msg || '');
    input.classList.toggle('has-error', !!msg);
    el.textContent = msg || '';
    el.hidden = !msg;
  }

  // Real-time filter: drop every non-digit and never let the value pass 11 digits.
  function sanitize(input) {
    var raw = input.value;
    var hadNonDigit = /\D/.test(raw);
    var digits = raw.replace(/\D/g, '');
    var overLength = digits.length > MAX;
    if (overLength) digits = digits.slice(0, MAX);
    if (digits !== raw) input.value = digits;

    if (hadNonDigit) { setError(input, MSG_NUMBERS); return false; }
    if (overLength) { setError(input, MSG_LENGTH); return false; }
    return true;
  }

  // The full rule, used on blur and on submit.
  function check(input) {
    if (input.value === '') {                   // empty: leave it to the "required" rule
      setError(input, '');
      return !input.required;
    }
    var ok = /^\d{11}$/.test(input.value);
    setError(input, ok ? '' : MSG);
    return ok;
  }

  function onInput(input) { if (sanitize(input)) check(input); }

  function fieldsIn(scope) {
    return scope.querySelectorAll('input[type="tel"][name="phone"], input[data-mobile]');
  }

  fieldsIn(document).forEach(function (input) {
    input.setAttribute('inputmode', 'numeric');
    input.setAttribute('maxlength', String(MAX));
    input.addEventListener('input', function () { onInput(input); });
    input.addEventListener('keydown', function (e) {
      // Typing past 11 digits: refuse the keystroke and say why.
      var replacing = input.selectionStart !== input.selectionEnd;
      if (!replacing && e.key && e.key.length === 1 && /\d/.test(e.key) && input.value.length >= MAX) {
        e.preventDefault();
        setError(input, MSG_LENGTH);
      }
    });
    input.addEventListener('paste', function () { setTimeout(function () { onInput(input); }, 0); });
    input.addEventListener('blur', function () { check(input); });
  });

  document.querySelectorAll('form').forEach(function (form) {
    var fields = fieldsIn(form);
    if (!fields.length) return;
    form.addEventListener('submit', function (ev) {
      var bad = null;
      fields.forEach(function (input) { if (!check(input) && !bad) bad = input; });
      if (bad) { ev.preventDefault(); bad.focus(); }
    });
  });
})();
