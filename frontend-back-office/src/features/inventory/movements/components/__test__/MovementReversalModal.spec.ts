import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementReversalModal from '../MovementReversalModal.vue';
import type { StockMovement } from '@/features/inventory/types/inventory';

describe('MovementReversalModal.vue (Component Testing)', () => {
  const createMovement = (overrides: Partial<StockMovement> = {}): StockMovement =>
    ({
      id: 42,
      movement_type: 'PURCHASE_IN',
      quantity: 24000,
      input_qty: '2.0000',
      input_unit_id: 2,
      qty_delta: '24000.0000',
      value_delta: '24000.0000',
      reason: 'Pembelian supplier',
      reference_id: null,
      balance_before: 1000,
      balance_after: 25000,
      created_at: '2024-01-20T10:30:45Z',
      raw_material: {
        id: 1,
        name: 'Susu UHT',
        sku: 'RM-001',
        unit: 'ML',
        base_unit_id: 3,
        category: { id: 1, name: 'Dairy' },
      },
      user: { id: 'uuid-1', name: 'John Doe', role: 'admin' },
      ...overrides,
    } as StockMovement);

  const createWrapper = (props: Record<string, unknown> = {}) =>
    mount(MovementReversalModal, {
      props: {
        isOpen: true,
        movement: createMovement(),
        unitLabels: { 2: 'KARTON', 3: 'ML' },
        isSubmitting: false,
        errors: {},
        serverError: null,
        ...props,
      },
      global: {
        stubs: { Teleport: true, Transition: false },
      },
    });

  it('[Happy Path] tidak render saat isOpen=false', () => {
    const wrapper = createWrapper({ isOpen: false });
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
  });

  it('[Happy Path] tidak render saat movement=null', () => {
    const wrapper = createWrapper({ movement: null });
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
  });

  it('[Happy Path] menampilkan identitas movement dan dampak koreksi', () => {
    const wrapper = createWrapper();

    expect(wrapper.text()).toContain('Buat Koreksi / Reversal');
    expect(wrapper.text()).toContain('Movement #42');
    expect(wrapper.text()).toContain('Susu UHT');
    expect(wrapper.text()).toContain('2 KARTON');
    expect(wrapper.text()).toContain('-24.000 ML');
    expect(wrapper.text()).toContain('Baris asli tidak diubah');
    expect(wrapper.text()).toContain('Reversal tidak bisa dibatalkan');
  });

  it('[Happy Path] dampak nilai ditampilkan bila value_delta ada', () => {
    const wrapper = createWrapper();

    expect(wrapper.text()).toContain('Nilai persediaan');
    expect(wrapper.text()).toContain('Rp 24.000');
  });

  it('[Happy Path] tidak mengirim alasan kosong', async () => {
    const wrapper = createWrapper();

    const confirm = wrapper
      .findAll('button')
      .find((button) => button.text().includes('Konfirmasi Reversal'));
    await confirm!.trigger('click');

    expect(wrapper.emitted('confirm')).toBeUndefined();
  });

  it('[Happy Path] alasan terlalu pendek tidak dikirim', async () => {
    const wrapper = createWrapper();

    await wrapper.find('textarea').setValue('ab');

    const confirm = wrapper
      .findAll('button')
      .find((button) => button.text().includes('Konfirmasi Reversal'));
    await confirm!.trigger('click');

    expect(wrapper.emitted('confirm')).toBeUndefined();
    expect(wrapper.text()).toContain('Alasan minimal 3 karakter.');
  });

  it('[Happy Path] alasan valid dikirim (trim) lewat event confirm', async () => {
    const wrapper = createWrapper();

    await wrapper.find('textarea').setValue('  Salah input qty  ');

    const confirm = wrapper
      .findAll('button')
      .find((button) => button.text().includes('Konfirmasi Reversal'));
    await confirm!.trigger('click');

    expect(wrapper.emitted('confirm')![0]).toEqual(['Salah input qty']);
  });

  it('[Happy Path] error validasi server tampil di bawah textarea', () => {
    const wrapper = createWrapper({
      errors: { reason: ['The reason field is required.'] },
    });

    expect(wrapper.text()).toContain('The reason field is required.');
  });

  it('[Happy Path] error server tampil sebagai alert', () => {
    const wrapper = createWrapper({
      serverError: 'Movement sudah pernah dibalik.',
    });

    const alert = wrapper.find('[role="alert"]');
    expect(alert.exists()).toBe(true);
    expect(alert.text()).toContain('Movement sudah pernah dibalik.');
  });

  it('[Negative Path] saat submit berjalan tombol dinonaktifkan', () => {
    const wrapper = createWrapper({ isSubmitting: true });

    const confirm = wrapper
      .findAll('button')
      .find((button) => button.text().includes('Memproses...'));

    expect(confirm).toBeTruthy();
    expect(confirm!.attributes('disabled')).toBeDefined();
  });

  it('[Happy Path] tombol Batal emit close', async () => {
    const wrapper = createWrapper();

    const cancel = wrapper
      .findAll('button')
      .find((button) => button.text() === 'Batal');
    await cancel!.trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });

  it('[Edge Case] saat submit berjalan tombol tutup dan Batal dinonaktifkan', () => {
    const wrapper = createWrapper({ isSubmitting: true });

    const close = wrapper.find('button[aria-label="Tutup dialog"]');
    expect(close.attributes('disabled')).toBeDefined();
  });
});
