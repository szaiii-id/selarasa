import axios from 'axios';

/**
 * Dedicated public payment-link HTTP client.
 *
 * It deliberately does NOT share the staff POS client: no Sanctum cookies,
 * no CSRF bootstrapping, and no 401 redirect to /login. The opaque link token
 * is the only credential on this surface.
 */
export const publicPayClient = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL,
  timeout: 12000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  withCredentials: false,
});

export default publicPayClient;
