import { getErrorMessage } from '@shared/utils/getErrorMessage';

export const EXPORT_LIMIT_MESSAGE =
  'Laporan melebihi batas 10.000 baris. Persempit rentang tanggal atau filter.';

export const EXPORT_THROTTLED_MESSAGE =
  'Terlalu banyak permintaan ekspor (maksimal 10 kali per menit). Coba lagi sebentar lagi.';

interface CsvErrorPayload {
  code?: string;
  message?: string;
}

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null;

const stripQuotes = (value: string): string => {
  const trimmed = value.trim();
  if (
    (trimmed.startsWith('"') && trimmed.endsWith('"')) ||
    (trimmed.startsWith("'") && trimmed.endsWith("'"))
  ) {
    return trimmed.slice(1, -1);
  }
  return trimmed;
};

/** Parse Content-Disposition filename (filename* preferred over filename). */
export function parseContentDispositionFilename(header: unknown): string | null {
  if (typeof header !== 'string' || header.trim() === '') return null;

  const extended = /filename\*\s*=\s*([^;]+)/i.exec(header);
  if (extended?.[1]) {
    let value = stripQuotes(extended[1]);
    const encoded = /^[^']*'[^']*'(.*)$/.exec(value);
    if (encoded?.[1]) {
      value = encoded[1];
    }

    try {
      return decodeURIComponent(value);
    } catch {
      return value;
    }
  }

  const quoted = /filename\s*=\s*"((?:\\.|[^"])*)"/i.exec(header);
  if (quoted?.[1]) {
    return quoted[1].replace(/\\(.)/g, '$1');
  }

  const bare = /filename\s*=\s*([^;]+)/i.exec(header);
  if (bare?.[1]) {
    const value = stripQuotes(bare[1]);
    return value === '' ? null : value;
  }

  return null;
}

function getHeader(headers: unknown, name: string): string | null {
  if (!isRecord(headers)) return null;

  const maybeGet = headers.get;
  if (typeof maybeGet === 'function') {
    try {
      const value = (maybeGet as (key: string) => unknown).call(headers, name);
      if (typeof value === 'string' && value !== '') return value;
    } catch {
      // Fall through to plain-object lookup.
    }
  }

  const wanted = name.toLowerCase();
  for (const [key, value] of Object.entries(headers)) {
    if (key.toLowerCase() !== wanted) continue;
    if (typeof value === 'string') return value;
    if (Array.isArray(value) && typeof value[0] === 'string') return value[0];
  }

  return null;
}

/** Resolve the server filename from response headers, with a safe fallback. */
export function resolveDownloadFilename(headers: unknown, fallback: string): string {
  const disposition = getHeader(headers, 'content-disposition');
  return parseContentDispositionFilename(disposition) ?? fallback;
}

function getResponseStatus(error: unknown): number | undefined {
  if (!isRecord(error) || !isRecord(error.response)) return undefined;
  return typeof error.response.status === 'number' ? error.response.status : undefined;
}

function getResponseData(error: unknown): unknown {
  if (!isRecord(error) || !isRecord(error.response)) return undefined;
  return error.response.data;
}

function extractErrorPayload(data: unknown): CsvErrorPayload | null {
  if (isRecord(data)) {
    const code = typeof data.code === 'string' ? data.code : undefined;
    const message = typeof data.message === 'string' ? data.message : undefined;
    return code !== undefined || message !== undefined ? { code, message } : null;
  }

  if (typeof data === 'string' && data.trim() !== '') {
    try {
      return extractErrorPayload(JSON.parse(data) as unknown);
    } catch {
      return null;
    }
  }

  return null;
}

async function parseBlobErrorPayload(data: unknown): Promise<CsvErrorPayload | null> {
  if (typeof Blob !== 'undefined' && data instanceof Blob) {
    try {
      return extractErrorPayload(await data.text());
    } catch {
      return null;
    }
  }

  return extractErrorPayload(data);
}

/** Friendly CSV export error message, including blob-based 422 bodies. */
export async function getCsvExportErrorMessage(error: unknown, fallback: string): Promise<string> {
  const status = getResponseStatus(error);

  if (status === 429) {
    return EXPORT_THROTTLED_MESSAGE;
  }

  if (status === 422) {
    const payload = await parseBlobErrorPayload(getResponseData(error));
    if (payload?.code === 'export_limit_exceeded') {
      return EXPORT_LIMIT_MESSAGE;
    }
    if (payload?.message) {
      return payload.message;
    }
  }

  if (error instanceof Error && /too many requests/i.test(error.message)) {
    return EXPORT_THROTTLED_MESSAGE;
  }

  return getErrorMessage(error, fallback);
}

export function triggerBlobDownload(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  link.style.display = 'none';
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}
