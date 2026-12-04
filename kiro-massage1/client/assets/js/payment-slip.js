/* Generated GCash payment slip — client/gcash_slip.php
 * Draws the slip on a canvas so it can be saved, shared or printed as a PNG,
 * then uploaded back on the booking page. The slip is a test slip made by
 * this website; the server marks it "SIMULATED" and staff still verify by hand.
 */
(function () {
  var card = document.getElementById('slipCard');
  var canvas = document.getElementById('slipCanvas');
  if (!card || !canvas || !canvas.getContext) return;

  var status = card.querySelector('[data-slip-status]');
  var amountInput = document.getElementById('slipAmount');
  var W = canvas.width, H = canvas.height;
  var D = {
    business: card.dataset.business || '',
    recipient: card.dataset.recipient || '',
    number: card.dataset.number || '',
    ref: card.dataset.ref || '',
    date: card.dataset.date || '',
    time: card.dataset.time || ''
  };

  function money(n) {
    return Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function say(msg) { if (status) status.textContent = msg; }

  function draw() {
    var amount = parseFloat(amountInput && amountInput.value) || 0;
    var ctx = canvas.getContext('2d');
    var x = 56, right = W - 56;
    ctx.clearRect(0, 0, W, H);
    ctx.textAlign = 'left';
    ctx.textBaseline = 'alphabetic';

    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, H);

    // Blue header
    ctx.fillStyle = '#0b6bd4';
    ctx.fillRect(0, 0, W, 170);
    ctx.beginPath();
    ctx.arc(70, 85, 34, 0, Math.PI * 2);
    ctx.fillStyle = '#ffffff';
    ctx.fill();
    ctx.fillStyle = '#0b6bd4';
    ctx.font = 'bold 40px Arial, Helvetica, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText('G', 70, 99);
    ctx.textAlign = 'left';
    ctx.fillStyle = '#ffffff';
    ctx.font = 'bold 44px Arial, Helvetica, sans-serif';
    ctx.fillText('GCash', 124, 78);
    ctx.fillStyle = '#cfe4ff';
    ctx.font = '24px Arial, Helvetica, sans-serif';
    ctx.fillText('Payment slip', 126, 118);

    // Amount
    ctx.fillStyle = '#6b7280';
    ctx.font = '24px Arial, Helvetica, sans-serif';
    ctx.fillText('Amount', x, 250);
    ctx.fillStyle = '#111827';
    ctx.font = 'bold 64px Arial, Helvetica, sans-serif';
    ctx.fillText('\u20b1' + money(amount), x, 318);

    ctx.strokeStyle = '#e5e7eb';
    ctx.lineWidth = 2;
    ctx.beginPath(); ctx.moveTo(x, 358); ctx.lineTo(right, 358); ctx.stroke();

    // Detail rows
    var rows = [
      ['Sent to', D.recipient],
      ['GCash number', D.number],
      ['Reference No.', D.ref],
      ['Date', D.date],
      ['Time', D.time],
      ['Payment amount', 'PHP ' + money(amount)],
      ['Status', 'Completed']
    ];
    var y = 414;
    rows.forEach(function (r) {
      ctx.fillStyle = '#6b7280';
      ctx.font = '26px Arial, Helvetica, sans-serif';
      ctx.textAlign = 'left';
      ctx.fillText(r[0], x, y);
      ctx.fillStyle = '#111827';
      ctx.font = 'bold 28px Arial, Helvetica, sans-serif';
      ctx.textAlign = 'right';
      ctx.fillText(r[1], right, y);
      y += 58;
    });

    // Simulated band
    y += 18;
    ctx.fillStyle = '#fff4e5';
    ctx.fillRect(x, y, right - x, 108);
    ctx.strokeStyle = '#f0b27a';
    ctx.lineWidth = 2;
    ctx.strokeRect(x, y, right - x, 108);
    ctx.fillStyle = '#8a4b08';
    ctx.textAlign = 'center';
    ctx.font = 'bold 26px Arial, Helvetica, sans-serif';
    ctx.fillText('SIMULATED TEST RECEIPT', W / 2, y + 46);
    ctx.font = '22px Arial, Helvetica, sans-serif';
    ctx.fillText('Not an official GCash receipt', W / 2, y + 80);

    // Footer
    ctx.fillStyle = '#9ca3af';
    ctx.font = '22px Arial, Helvetica, sans-serif';
    ctx.fillText(D.business, W / 2, H - 76);
    ctx.fillText('Generated on this device for testing.', W / 2, H - 42);
    ctx.textAlign = 'left';
  }

  function toBlob(cb) {
    if (canvas.toBlob) canvas.toBlob(cb, 'image/png');
    else cb(null);
  }

  function fileName() { return 'kiro-gcash-slip-' + (D.ref || 'payment') + '.png'; }

  /* Saves the slip to the phone. Called once on load (auto) and from the button. */
  function saveSlip(auto) {
    toBlob(function (blob) {
      if (!blob) { say('This browser can’t save the image — take a screenshot instead.'); return; }
      var url = URL.createObjectURL(blob);
      var a = document.createElement('a');
      a.href = url;
      a.download = fileName();
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
      say((auto ? 'Saved automatically. ' : 'Saved. ')
        + 'Look in your phone’s Downloads (Files app) for ' + fileName() + ', then upload it on the booking page.');
    });
  }

  var download = card.querySelector('[data-slip-download]');
  if (download) download.addEventListener('click', function () { saveSlip(false); });

  var share = card.querySelector('[data-slip-share]');
  if (share && navigator.canShare && window.File) {
    toBlob(function (blob) {
      if (blob && navigator.canShare({ files: [new File([blob], 'slip.png', { type: 'image/png' })] })) share.hidden = false;
    });
    share.addEventListener('click', function () {
      toBlob(function (blob) {
        if (!blob) return;
        var file = new File([blob], 'kiro-gcash-slip.png', { type: 'image/png' });
        if (navigator.canShare && navigator.canShare({ files: [file] })) {
          navigator.share({ files: [file], title: 'Kiro Massage payment slip' }).catch(function () {});
        } else {
          say('Sharing isn’t available here — use Save as image instead.');
        }
      });
    });
  }

  var print = card.querySelector('[data-slip-print]');
  if (print) print.addEventListener('click', function () {
    var data = canvas.toDataURL('image/png');
    var win = window.open('', '_blank');
    if (!win) { window.print(); return; }
    win.document.write('<title>Kiro Massage payment slip</title><body style="margin:0">'
      + '<img src="' + data + '" alt="Payment slip" style="width:100%;max-width:720px;display:block;margin:0 auto">');
    win.document.close();
    win.focus();
    setTimeout(function () { win.print(); }, 300);
  });

  if (amountInput) amountInput.addEventListener('input', draw);
  draw();

  // A scan lands here, so save the slip straight away and the client only has
  // to upload it. The buttons stay as a fallback if the browser blocks it.
  if ((parseFloat(amountInput && amountInput.value) || 0) > 0) {
    setTimeout(function () { saveSlip(true); }, 400);
  } else {
    say('Enter the amount, then tap Save as image.');
  }
})();
