import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { salesChannelApi } from '../../api/salesChannelApi';
import { useBulkPricingStore } from '../bulkPricingStore';
import type { BulkPricingPreview } from '../../types/salesChannel';

vi.mock('../../api/salesChannelApi', () => ({
  salesChannelApi: {
    simulateBulkPricing: vi.fn(),
    executeBulkPricing: vi.fn(),
  },
}));

vi.mock('@/shared/utils/idempotencyKey', () => ({
  createIdempotencyKey: vi.fn(() => 'generated-key'),
}));

const preview: BulkPricingPreview = {
  summary: {
    variants: { created: 1, updated: 0, unchanged: 0, skipped: 0 },
    modifier_options: { created: 0, updated: 0, unchanged: 0, skipped: 0 },
  },
  items: [{ type: 'variant', item_id: 7, status: 'created', price: '11000.00' }],
};

const simulatedStore = async () => {
  vi.mocked(salesChannelApi.simulateBulkPricing).mockResolvedValue({ data: { data: preview } } as never);

  const store = useBulkPricingStore();
  store.setDraft({ reason: 'Markup test' });
  await store.simulate(2);

  return store;
};

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useBulkPricingStore', () => {
  it('drops the preview and the execution key when the draft changes', async () => {
    vi.mocked(salesChannelApi.simulateBulkPricing).mockResolvedValue({ data: { data: preview } } as never);

    const store = useBulkPricingStore();
    await store.simulate(2);

    expect(store.preview).toEqual(preview);

    store.setDraft({ markup_value: '20.00' });

    expect(store.preview).toBeNull();
    expect(store.idempotencyKey).toBeNull();
  });

  it('drops a simulation invalidated by a draft change', async () => {
    let resolveSimulation!: (value: unknown) => void;
    vi.mocked(salesChannelApi.simulateBulkPricing).mockReturnValue(
      new Promise((resolve) => {
        resolveSimulation = resolve;
      }) as never,
    );

    const store = useBulkPricingStore();
    const pending = store.simulate(2);

    store.setDraft({ markup_value: '20.00' });
    resolveSimulation({ data: { data: preview } });

    expect(await pending).toBe(false);
    expect(store.preview).toBeNull();
  });

  it('requires a reason before executing', async () => {
    vi.mocked(salesChannelApi.simulateBulkPricing).mockResolvedValue({ data: { data: preview } } as never);

    const store = useBulkPricingStore();
    await store.simulate(2);

    expect(await store.execute(2)).toBeNull();
    expect(store.errorMessage).toContain('reason');
    expect(salesChannelApi.executeBulkPricing).not.toHaveBeenCalled();
  });

  it('reuses the key across retries and clears it after success', async () => {
    vi.mocked(salesChannelApi.executeBulkPricing)
      .mockRejectedValueOnce({ response: { status: 500 } })
      .mockResolvedValueOnce({ data: { data: preview } });

    const store = await simulatedStore();

    expect(await store.execute(2)).toBeNull();
    expect(store.idempotencyKey).toBe('generated-key');

    expect(await store.execute(2)).toEqual(preview);
    expect(salesChannelApi.executeBulkPricing).toHaveBeenNthCalledWith(
      1,
      2,
      { ...store.draft, reason: 'Markup test' },
      'generated-key',
    );
    expect(salesChannelApi.executeBulkPricing).toHaveBeenNthCalledWith(
      2,
      2,
      { ...store.draft, reason: 'Markup test' },
      'generated-key',
    );
    expect(store.idempotencyKey).toBeNull();
  });

  it('cannot re-execute after success', async () => {
    vi.mocked(salesChannelApi.executeBulkPricing).mockResolvedValue({ data: { data: preview } } as never);

    const store = await simulatedStore();

    expect(await store.execute(2)).toEqual(preview);
    expect(store.preview).toBeNull();
    expect(await store.execute(2)).toBeNull();
    expect(salesChannelApi.executeBulkPricing).toHaveBeenCalledOnce();
  });

  it('clears the key when the payload conflicts', async () => {
    vi.mocked(salesChannelApi.executeBulkPricing).mockRejectedValue({ response: { status: 409 } });

    const store = await simulatedStore();

    expect(await store.execute(2)).toBeNull();
    expect(store.idempotencyKey).toBeNull();
    expect(store.errorMessage).toContain('already used');
  });

  it('ignores draft changes while an execution is in flight', async () => {
    let resolveExecution!: (value: unknown) => void;
    vi.mocked(salesChannelApi.executeBulkPricing).mockReturnValue(
      new Promise((resolve) => {
        resolveExecution = resolve;
      }) as never,
    );

    const store = await simulatedStore();
    const pending = store.execute(2);

    store.setDraft({ markup_value: '99.00' });

    expect(store.draft.markup_value).toBe('0.00');
    expect(store.idempotencyKey).toBe('generated-key');

    resolveExecution({ data: { data: preview } });
    await pending;
  });

  it('clears the preview and key on reset', async () => {
    const store = await simulatedStore();
    store.reset();

    expect(store.preview).toBeNull();
    expect(store.idempotencyKey).toBeNull();
  });

  it('does not execute without a simulation', async () => {
    const store = useBulkPricingStore();

    expect(await store.execute(2)).toBeNull();
    expect(salesChannelApi.executeBulkPricing).not.toHaveBeenCalled();
  });
});
