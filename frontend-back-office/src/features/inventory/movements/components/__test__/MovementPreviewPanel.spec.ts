import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementPreviewPanel from '../MovementPreviewPanel.vue';
import type { MovementPreview } from '@/features/inventory/types/inventory';

const preview = (overrides: Partial<MovementPreview> = {}): MovementPreview => ({
  raw_material_id: 1,
  outlet_id: 1,
  movement_type: 'PURCHASE_IN',
  input_unit_id: 2,
  input_unit_code: 'KARTON',
  input_qty: '2.0000',
  base_unit_id: 1,
  base_unit_code: 'KG',
  conversion_factor: '12.0000',
  conversion_path: [
    {
      from_unit_id: 2,
      from_unit_code: 'KARTON',
      to_unit_id: 3,
      to_unit_code: 'KOTAK',
      multiplier: '12.0000',
      factor: '12.0000',
      direction: 'forward',
      scope: 'global',
    },
    {
      from_unit_id: 3,
      from_unit_code: 'KOTAK',
      to_unit_id: 1,
      to_unit_code: 'KG',
      multiplier: '1.0000',
      factor: '1.0000',
      direction: 'reverse',
      scope: 'ingredient',
    },
  ],
  qty_delta: '24.0000',
  stock_before: '10.0000',
  stock_after: '34.0000',
  wac_before: '10000.0000',
  wac_after: '12500.0000',
  unit_cost: '12500.0000',
  gross_total_cost: '250000.0000',
  discount_amount: '0.0000',
  allocated_extra_cost: '0.0000',
  net_total_cost: '250000.0000',
  cost_source: 'purchase',
  value_before: '100000.0000',
  value_delta: '250000.0000',
  value_after: '350000.0000',
  requires_approval: false,
  variance_percent: '25.0000',
  ...overrides,
});

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(MovementPreviewPanel, {
    props: {
      preview: null,
      isLoading: false,
      error: null,
      errors: {},
      userRole: 'admin',
      acknowledged: false,
      hasMaterial: false,
      ...props,
    },
  });

describe('MovementPreviewPanel', () => {
  it('menampilkan empty state saat belum ada pratinjau', () => {
    const wrapper = createWrapper();

    expect(wrapper.text()).toContain('Pilih bahan untuk mulai');
  });

  it('menampilkan empty state berbeda saat bahan sudah dipilih', () => {
    const wrapper = createWrapper({ hasMaterial: true });

    expect(wrapper.text()).toContain('Lengkapi jumlah dan biaya');
  });

  it('menampilkan indikator loading', () => {
    const wrapper = createWrapper({ isLoading: true });

    expect(wrapper.text()).toContain('Menghitung...');
  });

  it('menampilkan pesan error', () => {
    const wrapper = createWrapper({ error: 'Stok tidak mencukupi' });

    expect(wrapper.text()).toContain('Stok tidak mencukupi');
  });

  it('merender rantai konversi, saldo, WAC, dan nilai persediaan', () => {
    const wrapper = createWrapper({ preview: preview() });

    const text = wrapper.text();
    expect(text).toContain('2 KARTON');
    expect(text).toContain('24 KG');
    expect(text).toContain('KARTON');
    expect(text).toContain('KOTAK');
    expect(text).toContain('bahan');
    expect(text).toContain('dibalik');
    expect(text).toContain('Rp 12.500');
    expect(text).toContain('Rp 350.000');
    expect(text).toContain('+25%');
  });

  it('menampilkan tanda WAC turun', () => {
    const wrapper = createWrapper({
      preview: preview({ wac_before: '10000.0000', wac_after: '8000.0000' }),
    });

    expect(wrapper.text()).toContain('-20%');
  });

  it('tidak menampilkan banner anomali bila tidak perlu approval', () => {
    const wrapper = createWrapper({ preview: preview() });

    expect(wrapper.text()).not.toContain('Selisih harga di luar ambang batas');
  });

  it('banner kuning untuk anomali sedang', () => {
    const wrapper = createWrapper({
      preview: preview({ requires_approval: true, variance_percent: '45.0000' }),
    });

    expect(wrapper.text()).toContain('Selisih harga di luar ambang batas');
    expect(wrapper.find('.bg-warning\\/10').exists()).toBe(true);
  });

  it('banner merah untuk anomali besar', () => {
    const wrapper = createWrapper({
      preview: preview({ requires_approval: true, variance_percent: '150.0000' }),
    });

    expect(wrapper.find('.bg-error\\/10').exists()).toBe(true);
  });

  it('admin/manager melihat checkbox verifikasi', async () => {
    const wrapper = createWrapper({
      preview: preview({ requires_approval: true, variance_percent: '45.0000' }),
      userRole: 'manager',
    });

    const checkbox = wrapper.find('input[type="checkbox"]');
    expect(checkbox.exists()).toBe(true);
    const label = wrapper.find('label');
    expect(label.text()).toContain('Saya sudah memverifikasi angka nota ini benar');

    await checkbox.setValue(true);
    expect(wrapper.emitted('update:acknowledged')).toContainEqual([true]);
  });

  it('checkbox mengikuti prop acknowledged', () => {
    const wrapper = createWrapper({
      preview: preview({ requires_approval: true, variance_percent: '45.0000' }),
      userRole: 'admin',
      acknowledged: true,
    });

    expect((wrapper.find('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true);
  });

  it('role inventory melihat label kirim untuk persetujuan, tanpa checkbox', () => {
    const wrapper = createWrapper({
      preview: preview({ requires_approval: true, variance_percent: '45.0000' }),
      userRole: 'inventory',
    });

    expect(wrapper.text()).toContain('Kirim untuk Persetujuan Manager');
    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
  });

  it('memakai aria-live untuk hasil pratinjau', () => {
    const wrapper = createWrapper({ preview: preview() });

    expect(wrapper.find('[aria-live="polite"]').exists()).toBe(true);
  });

  it('menampilkan catatan selisih dalam ambang batas', () => {
    const wrapper = createWrapper({ preview: preview({ variance_percent: '10.0000' }) });

    expect(wrapper.text()).toContain('masih dalam ambang batas');
  });

  it('menyembunyikan seluruh angka biaya, WAC, dan nilai dari role inventory', () => {
    const wrapper = createWrapper({ preview: preview(), userRole: 'inventory' });

    const text = wrapper.text();
    expect(text).not.toContain('Rp');
    expect(text).not.toContain('Biaya efektif');
    expect(text).not.toContain('WAC');
    expect(text).not.toContain('Nilai persediaan');
    expect(text).not.toContain('Total nota bersih');
    expect(text).toContain('2 KARTON');
    expect(text).toContain('24 KG');
  });

  it('menampilkan error anomaly_acknowledged dari server', () => {
    const wrapper = createWrapper({
      preview: preview({ requires_approval: true, variance_percent: '45.0000' }),
      errors: { anomaly_acknowledged: ['Anomali harus diverifikasi dulu.'] },
    });

    expect(wrapper.text()).toContain('Anomali harus diverifikasi dulu.');
  });

  it('menampilkan hint minimal 10 karakter saat alasan anomali terlalu pendek', () => {
    const wrapper = createWrapper({
      preview: preview({ requires_approval: true, variance_percent: '45.0000' }),
      acknowledged: true,
      reasonLength: 5,
    });

    expect(wrapper.text()).toContain('Alasan minimal 10 karakter');
    expect(wrapper.text()).toContain('5/10');
  });
});
