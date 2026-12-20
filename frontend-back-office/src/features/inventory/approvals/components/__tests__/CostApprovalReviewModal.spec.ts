import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import CostApprovalReviewModal from '../CostApprovalReviewModal.vue';
import type { StockMovementRequest } from '../../types/approval';
import type { RawMaterial } from '@/features/inventory/types/inventory';

const material = (overrides: Partial<RawMaterial> = {}): RawMaterial =>
  ({
    id: 5,
    category_id: 1,
    sku: 'RM-0005-GLG',
    name: 'Gula Pasir',
    unit: 'KG',
    current_stock: 10,
    minimum_stock: 2,
    is_active: true,
    is_low_stock: false,
    created_at: null,
    updated_at: null,
    ...overrides,
  } as RawMaterial);

const request = (overrides: Partial<StockMovementRequest> = {}): StockMovementRequest => ({
  id: 1,
  status: 'pending',
  outlet_id: 1,
  raw_material_id: 5,
  movement_type: 'PURCHASE_IN',
  payload: {},
  quantity: null,
  input_qty: '12.0000',
  input_unit_id: 3,
  cost_input_mode: 'total',
  gross_total_cost: '600000.00',
  unit_cost: '50000.00',
  discount_amount: '10000.00',
  allocated_extra_cost: '5000.00',
  reason: 'Harga supplier naik',
  reference_id: 'INV-2026-001',
  variance_percent: '45.50',
  unit_cost_snapshot: '50000.0000',
  wac_before: '34364.0000',
  request_fingerprint: 'abc',
  resulting_movement_id: null,
  review_note: null,
  reviewed_at: null,
  requested_by: { id: 'u1', name: 'Budi', role: 'inventory' },
  raw_material: material(),
  created_at: '2026-12-19T10:00:00+08:00',
  updated_at: null,
  ...overrides,
});

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(CostApprovalReviewModal, {
    props: {
      isOpen: true,
      request: request(),
      unitLabels: { 3: 'KOTAK' },
      thresholdPercent: 30,
      isSubmitting: false,
      errors: {},
      serverError: null,
      ...props,
    },
    global: {
      stubs: {
        Teleport: true,
        Transition: false,
      },
    },
  });

const findButton = (wrapper: ReturnType<typeof createWrapper>, label: string) =>
  wrapper.findAll('button').find((button) => button.text().trim() === label);

describe('CostApprovalReviewModal.vue', () => {
  // =========================================================================
  // RENDER
  // =========================================================================
  describe('Render', () => {
    it('[Happy Path] menampilkan perbandingan input staf vs WAC acuan', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Tinjau Pengajuan Biaya');
      expect(wrapper.text()).toContain('Gula Pasir');
      expect(wrapper.text()).toContain('12 KOTAK');
      expect(wrapper.text()).toContain('Rp 50.000 / KOTAK');
      expect(wrapper.text()).toContain('HPP / satuan dasar');
      expect(wrapper.text()).toContain('Rp 50.000');
      expect(wrapper.text()).toContain('Rp 34.364');
      expect(wrapper.text()).toContain('+45,5%');
    });

    it('[Happy Path] menampilkan alasan staf dan referensi', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Harga supplier naik');
      expect(wrapper.text()).toContain('INV-2026-001');
    });

    it('[Happy Path] diskon dan biaya tambahan tampil', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Diskon');
      expect(wrapper.text()).toContain('Biaya tambahan');
    });

    it('[Edge Case] request null tidak merender isi dialog', () => {
      const wrapper = createWrapper({ request: null });

      expect(wrapper.find('textarea').exists()).toBe(false);
      expect(wrapper.text()).not.toContain('Gula Pasir');
    });
  });

  // =========================================================================
  // REJECT
  // =========================================================================
  describe('Reject', () => {
    it('[Negative Path] catatan kosong tidak mengirim dan menampilkan error', async () => {
      const wrapper = createWrapper();

      await findButton(wrapper, 'Tolak')!.trigger('click');

      expect(wrapper.emitted('reject')).toBeUndefined();
      expect(wrapper.text()).toContain('Catatan wajib diisi');
    });

    it('[Negative Path] catatan kurang dari 3 karakter ditolak', async () => {
      const wrapper = createWrapper();

      await wrapper.find('textarea').setValue('no');
      await findButton(wrapper, 'Tolak')!.trigger('click');

      expect(wrapper.emitted('reject')).toBeUndefined();
      expect(wrapper.text()).toContain('minimal 3 karakter');
    });

    it('[Happy Path] catatan valid mengirim payload reject', async () => {
      const wrapper = createWrapper();

      await wrapper.find('textarea').setValue('  Harga tidak wajar.  ');
      await findButton(wrapper, 'Tolak')!.trigger('click');

      expect(wrapper.emitted('reject')).toEqual([[{ id: 1, note: 'Harga tidak wajar.' }]]);
    });
  });

  // =========================================================================
  // APPROVE
  // =========================================================================
  describe('Approve', () => {
    it('[Negative Path] deviasi tinggi tanpa catatan tidak dikirim', async () => {
      const wrapper = createWrapper();

      await findButton(wrapper, 'Setujui')!.trigger('click');

      expect(wrapper.emitted('approve')).toBeUndefined();
      expect(wrapper.text()).toContain('Deviasi masih di atas ambang');
    });

    it('[Negative Path] deviasi tinggi dengan catatan pendek ditolak', async () => {
      const wrapper = createWrapper();

      await wrapper.find('textarea').setValue('cek nota');
      await findButton(wrapper, 'Setujui')!.trigger('click');

      expect(wrapper.emitted('approve')).toBeUndefined();
    });

    it('[Happy Path] deviasi tinggi dengan catatan ≥10 karakter dikirim', async () => {
      const wrapper = createWrapper();

      await wrapper.find('textarea').setValue('Sudah cek nota supplier.');
      await findButton(wrapper, 'Setujui')!.trigger('click');

      expect(wrapper.emitted('approve')).toEqual([
        [{ id: 1, note: 'Sudah cek nota supplier.' }],
      ]);
    });

    it('[Happy Path] deviasi rendah boleh approve tanpa catatan', async () => {
      const wrapper = createWrapper({
        request: request({ variance_percent: '8.25' }),
      });

      await findButton(wrapper, 'Setujui')!.trigger('click');

      expect(wrapper.emitted('approve')).toEqual([[{ id: 1, note: '' }]]);
    });

    it('[Edge Case] error validasi dari server tampil di catatan', () => {
      const wrapper = createWrapper({
        errors: { review_note: ['Catatan terlalu panjang.'] },
      });

      expect(wrapper.text()).toContain('Catatan terlalu panjang.');
    });
  });

  // =========================================================================
  // SUDAH DIREVIEW
  // =========================================================================
  describe('Sudah direview', () => {
    it('[Happy Path] tanpa form aksi, menampilkan hasil review', () => {
      const wrapper = createWrapper({
        request: request({
          status: 'approved',
          review_note: 'Sesuai nota asli.',
          reviewed_at: '2026-12-19T11:00:00+08:00',
          reviewed_by: { id: 'u2', name: 'Sari', role: 'manager' },
          resulting_movement_id: 44,
        }),
      });

      expect(wrapper.text()).toContain('Detail Pengajuan Biaya');
      expect(wrapper.text()).toContain('Sari');
      expect(wrapper.text()).toContain('Sesuai nota asli.');
      expect(wrapper.text()).toContain('Lihat movement #44');
      expect(wrapper.find('textarea').exists()).toBe(false);
      expect(findButton(wrapper, 'Tutup')).toBeTruthy();
    });
  });

  // =========================================================================
  // A11Y
  // =========================================================================
  describe('Accessibility', () => {
    it('[Happy Path] dialog punya role, aria-modal, dan label', () => {
      const wrapper = createWrapper();
      const dialog = wrapper.find('[role="dialog"]');

      expect(dialog.attributes('aria-modal')).toBe('true');
      expect(dialog.attributes('aria-labelledby')).toBeTruthy();
      expect(dialog.attributes('aria-describedby')).toBeTruthy();
    });

    it('[Happy Path] textarea punya label dan aria-invalid saat error', async () => {
      const wrapper = createWrapper();
      const textarea = wrapper.find('textarea');

      expect(wrapper.find(`label[for="${textarea.attributes('id')}"]`).exists()).toBe(true);

      await findButton(wrapper, 'Tolak')!.trigger('click');

      expect(wrapper.find('textarea').attributes('aria-invalid')).toBe('true');
    });
  });
});
