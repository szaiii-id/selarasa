import { describe, expect, it } from 'vitest';
import {
  EXPORT_LIMIT_MESSAGE,
  EXPORT_THROTTLED_MESSAGE,
  getCsvExportErrorMessage,
  parseContentDispositionFilename,
  resolveDownloadFilename,
} from '../csvDownload';

describe('csvDownload utilities', () => {
  it('parses filename* UTF-8 and quoted filename values', () => {
    expect(
      parseContentDispositionFilename(
        "attachment; filename*=UTF-8''laporan-inventory-summary-OUTLET-01-2026-12-24_2026-12-24.csv",
      ),
    ).toBe('laporan-inventory-summary-OUTLET-01-2026-12-24_2026-12-24.csv');

    expect(
      parseContentDispositionFilename('attachment; filename="laporan-produk.csv"'),
    ).toBe('laporan-produk.csv');

    expect(
      parseContentDispositionFilename('attachment; filename=laporan-shift.csv'),
    ).toBe('laporan-shift.csv');

    expect(
      parseContentDispositionFilename("attachment; filename*=UTF-8''laporan%20inventory.csv"),
    ).toBe('laporan inventory.csv');
  });

  it('resolves headers case-insensitively and falls back when missing', () => {
    expect(
      resolveDownloadFilename(
        { 'Content-Disposition': 'attachment; filename="server-name.csv"' },
        'fallback.csv',
      ),
    ).toBe('server-name.csv');

    expect(resolveDownloadFilename({}, 'fallback.csv')).toBe('fallback.csv');
    expect(resolveDownloadFilename(undefined, 'fallback.csv')).toBe('fallback.csv');
  });

  it('maps 422 export_limit_exceeded from a blob response to a clear message', async () => {
    const blob = new Blob(
      [JSON.stringify({ code: 'export_limit_exceeded', message: 'The report exceeds the limit.' })],
      { type: 'application/json' },
    );

    const message = await getCsvExportErrorMessage(
      { response: { status: 422, data: blob } },
      'Fallback',
    );

    expect(message).toBe(EXPORT_LIMIT_MESSAGE);
    expect(message).toContain('10.000');
  });

  it('maps 429 and transformed rate limit errors to a clear throttle message', async () => {
    expect(
      await getCsvExportErrorMessage({ response: { status: 429 } }, 'Fallback'),
    ).toBe(EXPORT_THROTTLED_MESSAGE);

    expect(
      await getCsvExportErrorMessage(new Error('Too many requests. Please try again later.'), 'Fallback'),
    ).toBe(EXPORT_THROTTLED_MESSAGE);
  });

  it('falls back to the provided message for other failures', async () => {
    expect(await getCsvExportErrorMessage(new Error('Boom'), 'Fallback')).toBe('Boom');
    expect(await getCsvExportErrorMessage({}, 'Fallback')).toBe('Fallback');
  });
});
