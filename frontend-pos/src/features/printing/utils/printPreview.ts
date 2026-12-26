import type { PrintPreviewDocument } from '@shared/types/printing';

const escapeHtml = (value: string): string =>
  value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');

const rowHtml = (left: string, right: string, bold = false): string =>
  `<div class="row${bold ? ' bold' : ''}"><span>${escapeHtml(left)}</span><span>${escapeHtml(right)}</span></div>`;

export const printPreviewHtml = (preview: PrintPreviewDocument): string => {
  const lines: string[] = [];

  if (preview.is_reprint) {
    lines.push(`<div class="banner">CETAK ULANG #${preview.copy_number}${preview.reprint_reason ? ` - ${escapeHtml(preview.reprint_reason)}` : ''}</div>`);
  }

  lines.push(`<div class="center"><div class="title">${escapeHtml(preview.title)}</div>`);
  for (const line of preview.header) lines.push(`<div>${escapeHtml(line)}</div>`);
  for (const line of preview.subtitle) lines.push(`<div class="bold">${escapeHtml(line)}</div>`);
  lines.push('</div>');

  if (preview.meta.length) {
    lines.push('<div class="sep"></div>');
    for (const meta of preview.meta) lines.push(rowHtml(meta.label, meta.value));
  }

  if (preview.items.length) {
    lines.push('<div class="sep"></div>');
    for (const item of preview.items) {
      lines.push(rowHtml(`${item.qty}x ${item.name}`, item.amount ?? '', true));
      for (const modifier of item.modifiers) lines.push(`<div class="indent">+ ${escapeHtml(modifier)}</div>`);
      for (const note of item.notes) lines.push(`<div class="indent italic">* ${escapeHtml(note)}</div>`);
    }
  }

  if (preview.rows.length) {
    lines.push('<div class="sep"></div>');
    for (const row of preview.rows) lines.push(rowHtml(row.label, row.value, row.emphasis || row.divider));
  }

  if (preview.payments.length) {
    lines.push('<div class="sep"></div>');
    for (const payment of preview.payments) {
      lines.push(rowHtml(payment.label, payment.value, true));
      if (payment.detail) lines.push(`<div class="indent">${escapeHtml(payment.detail)}</div>`);
    }
  }

  if (preview.notes.length) {
    lines.push('<div class="sep"></div>');
    for (const note of preview.notes) lines.push(`<div>${escapeHtml(note)}</div>`);
  }

  if (preview.footer.length) {
    lines.push('<div class="sep"></div><div class="center">');
    for (const line of preview.footer) lines.push(`<div>${escapeHtml(line)}</div>`);
    lines.push('</div>');
  }

  if (preview.open_drawer) {
    lines.push('<div class="center bold">[ BUKA LACI KAS ]</div>');
  }

  return `<!doctype html><html><head><meta charset="utf-8"><title>${escapeHtml(preview.title)}</title><style>
    @page { size: 58mm auto; margin: 2mm; }
    body { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; color: #000; margin: 0; }
    .center { text-align: center; }
    .bold { font-weight: 700; }
    .title { font-size: 13px; font-weight: 800; letter-spacing: .04em; }
    .sep { border-top: 1px dashed #555; margin: 6px 0; }
    .row { display: flex; justify-content: space-between; gap: 8px; }
    .indent { padding-left: 10px; }
    .italic { font-style: italic; }
    .banner { border-top: 2px solid #000; border-bottom: 2px solid #000; text-align: center; font-weight: 800; margin-bottom: 6px; }
  </style></head><body>${lines.join('')}</body></html>`;
};

export const printPreviewInBrowser = (preview: PrintPreviewDocument): void => {
  if (typeof document === 'undefined') return;

  const existing = document.getElementById('selarasa-print-fallback-frame');
  existing?.remove();

  const iframe = document.createElement('iframe');
  iframe.id = 'selarasa-print-fallback-frame';
  iframe.setAttribute('aria-hidden', 'true');
  iframe.style.position = 'fixed';
  iframe.style.right = '0';
  iframe.style.bottom = '0';
  iframe.style.width = '1px';
  iframe.style.height = '1px';
  iframe.style.opacity = '0.01';
  iframe.style.border = '0';
  document.body.appendChild(iframe);

  const frameWindow = iframe.contentWindow;
  if (!frameWindow) {
    iframe.remove();
    window.print();
    return;
  }

  frameWindow.document.open();
  frameWindow.document.write(printPreviewHtml(preview));
  frameWindow.document.close();
  frameWindow.focus();
  frameWindow.print();

  window.setTimeout(() => iframe.remove(), 1000);
};
