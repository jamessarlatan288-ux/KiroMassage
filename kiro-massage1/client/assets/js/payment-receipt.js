(function () {
  const receipt = document.getElementById('submissionReceipt');
  if (!receipt) return;

  const status = document.querySelector('.receipt-action-status');
  const shareButton = document.querySelector('[data-receipt-share]');
  const rows = Array.from(receipt.querySelectorAll('.receipt-row')).map((row) => ({
    label: row.querySelector('dt').textContent.trim(),
    value: row.querySelector('dd').textContent.trim()
  }));

  if (shareButton && navigator.share) shareButton.hidden = false;
  document.querySelector('[data-receipt-print]').addEventListener('click', () => window.print());

  function wrapLines(context, text, maxWidth) {
    const words = String(text).split(/\s+/);
    const lines = [];
    let line = '';
    words.forEach((word) => {
      const next = line ? line + ' ' + word : word;
      if (line && context.measureText(next).width > maxWidth) {
        lines.push(line);
        line = word;
      } else {
        line = next;
      }
    });
    if (line) lines.push(line);
    return lines;
  }

  function makePngBlob() {
    const canvas = document.createElement('canvas');
    canvas.width = 1200;
    canvas.height = 420 + rows.length * 92;
    const context = canvas.getContext('2d');
    const pad = 72;

    context.fillStyle = '#f2f6ff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.fillStyle = '#fff';
    context.fillRect(34, 34, canvas.width - 68, canvas.height - 68);
    context.fillStyle = '#075ce5';
    context.fillRect(34, 34, canvas.width - 68, 190);

    context.fillStyle = '#fff';
    context.font = '700 31px Arial, sans-serif';
    context.fillText(receipt.querySelector('.receipt-business').textContent.trim(), pad, 96);
    context.font = '700 27px Arial, sans-serif';
    context.fillText('PAYMENT SUBMISSION RECEIPT', pad, 151);
    context.font = '19px Arial, sans-serif';
    context.fillText('Kiro Massage website submission only', pad, 185);

    let y = 270;
    rows.forEach((row) => {
      context.fillStyle = '#52627a';
      context.font = '16px Arial, sans-serif';
      context.fillText(row.label.toUpperCase(), pad, y);
      y += 30;
      context.fillStyle = '#1f2a1e';
      context.font = 'bold 21px Arial, sans-serif';
      const lines = wrapLines(context, row.value, canvas.width - pad * 2);
      lines.forEach((line) => {
        context.fillText(line, pad, y);
        y += 27;
      });
      y += 18;
      context.strokeStyle = '#e3e9f2';
      context.beginPath();
      context.moveTo(pad, y - 8);
      context.lineTo(canvas.width - pad, y - 8);
      context.stroke();
    });

    context.fillStyle = '#334764';
    context.font = '16px Arial, sans-serif';
    const note = 'This is not an official GCash receipt and does not prove that funds were received.';
    wrapLines(context, note, canvas.width - pad * 2).forEach((line) => {
      context.fillText(line, pad, y);
      y += 24;
    });
    return new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
  }

  document.querySelector('[data-receipt-png]').addEventListener('click', async () => {
    const blob = await makePngBlob();
    if (!blob) {
      if (status) status.textContent = 'Could not create the PNG on this device.';
      return;
    }
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = 'kiro-payment-submission.png';
    link.click();
    window.setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    if (status) status.textContent = 'PNG receipt downloaded.';
  });

  if (shareButton) {
    shareButton.addEventListener('click', async () => {
      try {
        const blob = await makePngBlob();
        const file = blob ? new File([blob], 'kiro-payment-submission.png', { type: 'image/png' }) : null;
        if (file && navigator.canShare && navigator.canShare({ files: [file] })) {
          await navigator.share({ title: 'Kiro Payment Submission Receipt', files: [file] });
        } else {
          await navigator.share({
            title: 'Kiro Payment Submission Receipt',
            text: 'Kiro Massage payment submission receipt. This is not an official GCash receipt.',
            url: window.location.href
          });
        }
      } catch (error) {
        if (error.name !== 'AbortError' && status) status.textContent = 'Sharing is not available on this device.';
      }
    });
  }
})();
