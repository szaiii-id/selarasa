import { getErrorMessage } from '../getErrorMessage';
import { AxiosError, AxiosHeaders } from 'axios';

it('prefers the backend message', () => {
  const error = new AxiosError('Request failed', 'ERR_BAD_RESPONSE', undefined, undefined, {
    data: { message: 'Invalid PIN code.' },
    status: 400,
    statusText: 'Bad Request',
    headers: {},
    config: { headers: new AxiosHeaders() },
  });
  expect(getErrorMessage(error, 'Fallback')).toBe('Invalid PIN code.');
});

it('falls back to curated fallback when axios error has no backend message', () => {
  const error = new AxiosError('Network Error', 'ERR_NETWORK');
  expect(getErrorMessage(error, 'Failed to fetch categories.')).toBe('Failed to fetch categories.');
});

it('returns plain Error message for non-axios errors', () => {
  expect(getErrorMessage(new Error('Boom'), 'Fallback')).toBe('Boom');
});

it('falls back for unknown errors', () => {
  expect(getErrorMessage('boom', 'Fallback')).toBe('Fallback');
});
