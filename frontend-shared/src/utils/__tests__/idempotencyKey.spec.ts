import { describe, expect, it } from 'vitest';
import { newIdempotencyKey } from '../idempotencyKey';

describe('newIdempotencyKey', () => {
  it('returns a unique UUID v4', () => {
    const first = newIdempotencyKey();
    const second = newIdempotencyKey();

    expect(first).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    expect(first).not.toBe(second);
  });
});
