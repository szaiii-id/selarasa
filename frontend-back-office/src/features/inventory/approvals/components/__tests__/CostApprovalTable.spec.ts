import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import CostApprovalTable from '../CostApprovalTable.vue';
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
    category: { id: 1, name: 'Bahan Kering', description: null, created_at: null, updated_at: null },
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
  payload: { reason: 'Harga supplier naik' },
  quantity: null,
  input_qty: '12.0000',
  input_unit_id: 3,
  cost_input_mode: 'total',
  gross_total_cost: '600000.00',
  unit_cost: '50000.00',
  discount_amount: null,
  allocated_extra_cost: null,
  reason: 'Harga supplier naik',
  reference_id: null,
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
  mount(CostApprovalTable, {
    props: {
      requests: [request()],
      isLoading: false,
      errorMessage: null,
      unitLabels: { 3: 'KOTAK' },
      thresholdPercent: 30,
      ...props,
    },
  });

describe('CostApprovalTable.vue', () => {
  // =========================================================================
  // STATES
  // =========================================================================
  describe('States', () => {
    it('[Happy Path] skeleton saat loading tanpa data', () => {
      const wrapper = createWrapper({ requests: [], isLoading: true });

      expect(wrapper.find('.animate-pulse').exists()).toBe(true);
      expect(wrapper.find('table').exists()).toBe(false);
    });

    it('[Happy Path] tabel tetap tampil saat refresh dengan data lama', () => {
      const wrapper = createWrapper({ isLoading: true });

      expect(wrapper.find('table').exists()).toBe(true);
    });

    it('[Happy Path] error state + emit retry', async () => {
      const wrapper = createWrapper({ requests: [], errorMessage: 'Gagal memuat' });

      expect(wrapper.text()).toContain('Gagal memuat');
      await wrapper.find('button').trigger('click');

      expect(wrapper.emitted('retry')).toHaveLength(1);
    });

    it('[Happy Path] empty state', () => {
      const wrapper = createWrapper({ requests: [] });

      expect(wrapper.text()).toContain('Tidak ada pengajuan');
      expect(wrapper.find('table').exists()).toBe(false);
    });
  });

  // =========================================================================
  // DATA
  // =========================================================================
  describe('Data pengajuan', () => {
    it('[Happy Path] menampilkan nama bahan, SKU, dan kategori', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Gula Pasir');
      expect(wrapper.text()).toContain('RM-0005-GLG');
      expect(wrapper.text()).toContain('Bahan Kering');
    });

    it('[Happy Path] qty input memakai kode satuan dari unitLabels', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('12 KOTAK');
    });

    it('[Edge Case] unit tidak ada di peta → fallback Satuan #id', () => {
      const wrapper = createWrapper({ unitLabels: {} });

      expect(wrapper.text()).toContain('Satuan #3');
    });

    it('[Edge Case] tanpa input_qty memakai quantity satuan dasar', () => {
      const wrapper = createWrapper({
        requests: [request({ input_qty: null, input_unit_id: null, quantity: '6.5' })],
      });

      expect(wrapper.text()).toContain('6,5 KG');
    });

    it('[Happy Path] menampilkan harga satuan input dan total nota', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Rp 50.000 / KOTAK');
      expect(wrapper.text()).toContain('Total Rp 600.000');
    });

    it('[Happy Path] menampilkan HPP per satuan dasar saat berbeda dari harga input', () => {
      const wrapper = createWrapper({
        requests: [
          request({
            unit_cost: null,
            unit_cost_snapshot: '4166.6700',
            raw_material: material({ unit: 'KG' }),
          }),
        ],
      });

      expect(wrapper.text()).toContain('HPP Rp 4.166,67 / KG');
    });

    it('[Edge Case] HPP disembunyikan saat sama dengan harga input', () => {
      const wrapper = createWrapper({
        requests: [request({ unit_cost: '50000.0000', unit_cost_snapshot: '50000.0000' })],
      });

      expect(wrapper.text()).not.toContain('HPP');
    });

    it('[Happy Path] menampilkan WAC acuan dan deviasi bertanda', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Rp 34.364');
      expect(wrapper.text()).toContain('+45,5%');
    });

    it('[Happy Path] badge "Di atas ambang" saat deviasi ≥ threshold', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Di atas ambang');
    });

    it('[Edge Case] tanpa badge saat deviasi di bawah threshold', () => {
      const wrapper = createWrapper({ requests: [request({ variance_percent: '12.50' })] });

      expect(wrapper.text()).not.toContain('Di atas ambang');
    });

    it('[Happy Path] menampilkan alasan staf', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Harga supplier naik');
    });

    it('[Happy Path] badge "Perlu Baseline" saat kebutuhan baseline', () => {
      const wrapper = createWrapper({
        requests: [request({ raw_material: material({ needs_cost_baseline: true }) })],
      });

      expect(wrapper.text()).toContain('Perlu Baseline');
    });

    it('[Happy Path] status dan pengaju tampil', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Menunggu');
      expect(wrapper.text()).toContain('Budi');
    });
  });

  // =========================================================================
  // ACTIONS
  // =========================================================================
  describe('Actions', () => {
    it('[Happy Path] pending menampilkan Tinjau dan emit request', async () => {
      const item = request();
      const wrapper = createWrapper({ requests: [item] });

      const buttons = wrapper.findAll('button');
      const review = buttons.find((button) => button.text().includes('Tinjau'));
      expect(review).toBeTruthy();

      await review!.trigger('click');

      expect(wrapper.emitted('review')).toEqual([[item]]);
    });

    it('[Happy Path] sudah direview menampilkan Lihat, bukan Tinjau', () => {
      const wrapper = createWrapper({
        requests: [request({ status: 'approved', review_note: 'Sesuai nota.' })],
      });

      expect(wrapper.text()).toContain('Disetujui');
      expect(wrapper.text()).toContain('Lihat');
      expect(wrapper.text()).not.toContain('Tinjau');
    });

    it('[Happy Path] tombol aksi punya aria-label kontekstual', () => {
      const wrapper = createWrapper();

      const button = wrapper
        .findAll('button')
        .find((item) => item.text().includes('Tinjau'));

      expect(button?.attributes('aria-label')).toBe('Tinjau pengajuan Gula Pasir');
    });
  });

  // =========================================================================
  // RESPONSIVE
  // =========================================================================
  describe('Responsive', () => {
    it('[Happy Path] tabel desktop dan card mobile sama-sama dirender', () => {
      const wrapper = createWrapper();

      expect(wrapper.find('.md\\:hidden').exists()).toBe(true);
      expect(wrapper.find('.hidden.md\\:block').exists()).toBe(true);
    });
  });
});
