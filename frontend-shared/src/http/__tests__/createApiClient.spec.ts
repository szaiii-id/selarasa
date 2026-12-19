// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Mock } from 'vitest';
import AxiosMockAdapter from 'axios-mock-adapter';
import { createApiClient } from '../createApiClient';

describe('createApiClient', () => {
  let mock: AxiosMockAdapter | undefined;
  let replaceMock: Mock;

  beforeEach(() => {
    replaceMock = vi.fn();
    vi.stubGlobal('window', {
      location: {
        pathname: '/dashboard',
        replace: replaceMock,
      },
    });
  });

  afterEach(() => {
    mock?.restore();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
  });

  it('redirects to /login on 401 for a normal URL', async () => {
    const api = createApiClient({ baseURL: 'http://api.test/api/v1' });
    mock = new AxiosMockAdapter(api);
    mock.onGet('/materials').reply(401);

    await expect(api.get('/materials')).rejects.toBeTruthy();
    expect(replaceMock).toHaveBeenCalledWith('/login');
  });

  it('does not redirect on 401 for /auth/me', async () => {
    const api = createApiClient({ baseURL: 'http://api.test/api/v1' });
    mock = new AxiosMockAdapter(api);
    mock.onGet('/auth/me').reply(401);

    await expect(api.get('/auth/me')).rejects.toBeTruthy();
    expect(replaceMock).not.toHaveBeenCalled();
  });

  it('rejects with the value returned by onError', async () => {
    const transformed = { userMessage: 'Custom error' };
    const api = createApiClient({
      baseURL: 'http://api.test/api/v1',
      onError: () => transformed,
    });
    mock = new AxiosMockAdapter(api);
    mock.onGet('/boom').reply(500);

    await expect(api.get('/boom')).rejects.toBe(transformed);
    expect(replaceMock).not.toHaveBeenCalled();
  });

  it('rejects with the original error when onError returns undefined', async () => {
    const api = createApiClient({
      baseURL: 'http://api.test/api/v1',
      onError: () => undefined,
    });
    mock = new AxiosMockAdapter(api);
    mock.onGet('/boom').reply(500);

    const error = await api.get('/boom').catch((e: unknown) => e) as { response?: { status?: number } };
    expect(error.response?.status).toBe(500);
  });
});
