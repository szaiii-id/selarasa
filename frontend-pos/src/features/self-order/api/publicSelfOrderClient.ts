import axios from 'axios';

/**
 * Dedicated public table QR self-order HTTP client.
 *
 * No Sanctum cookies, no CSRF bootstrap, and no staff 401 redirect: the
 * opaque table QR token in the URL is the only credential on this surface.
 */
export const publicSelfOrderClient = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL,
  timeout: 12000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  withCredentials: false,
});

export default publicSelfOrderClient;
