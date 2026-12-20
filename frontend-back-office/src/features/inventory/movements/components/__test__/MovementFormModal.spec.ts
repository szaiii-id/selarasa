import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import MovementFormModal from '../MovementFormModal.vue';
import { unitApi } from '@/features/inventory/units/api/unitApi';
import { inventoryApi } from '@/features/inventory/api/inventoryApi';
import type { MaterialOption } from '@/features/inventory/materials/composables/useMaterialOptions';
import type {
  MaterialUnitOption,
} from '@/features/inventory/units/types/unit';
import type { MovementPreview } from '@/features/inventory/types/inventory';

vi.mock('@/features/inventory/units/api/unitApi', () => ({
  unitApi: { getMaterialUnits: vi.fn() },
}));

vi.mock('@/features/inventory/api/inventoryApi', () => ({
  inventoryApi: { previewMovement: vi.fn() },
}));

const materialOptions: MaterialOption[] = [
  {
    value: 1,
    label: 'Fresh Milk UHT',
    sku: 'RM-001',
    unit: 'L',
    currentStock: 100,
    minimumStock: 20,
    isLowStock: false,
    isActive: true,
  },
];

const unit = (overrides: Partial<MaterialUnitOption> = {}): MaterialUnitOption => ({
  id: 1,
  code: 'KG',
  name: 'Kilogram',
  dimension: 'mass',
  is_active: true,
  is_base_unit: false,
  is_default_purchase_unit: false,
  is_default_recipe_unit: false,
  factor_to_base: '1',
  ...overrides,
});

const baseUnit = unit({ id: 1, code: 'KG', is_base_unit: true });
const purchaseUnit = unit({ id: 2, code: 'KARTON', is_default_purchase_unit: true, factor_to_base: '12' });

const previewPayload = (overrides: Partial<MovementPreview> = {}): MovementPreview => ({
  raw_material_id: 1,
  outlet_id: 1,
  movement_type: 'PURCHASE_IN',
  input_unit_id: 2,
  input_unit_code: 'KARTON',
  input_qty: '2.0000',
  base_unit_id: 1,
  base_unit_code: 'KG',
  conversion_factor: '12.0000',
  conversion_path: [],
  qty_delta: '24.0000',
  stock_before: '10.0000',
  stock_after: '34.0000',
  wac_before: '10000.0000',
  wac_after: '12000.0000',
  unit_cost: '10416.6667',
  gross_total_cost: '250000.00',
  discount_amount: '0.00',
  allocated_extra_cost: '0.00',
  net_total_cost: '250000.00',
  cost_source: 'purchase',
  value_before: '100000.0000',
  value_delta: '250000.0000',
  value_after: '350000.0000',
  requires_approval: false,
  variance_percent: '4.17',
  ...overrides,
});

/** Bentuk respons axios minimal untuk mock API (status/headers tidak dipakai). */
const axiosResponse = <T>(data: T) => ({ data } as never);

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(MovementFormModal, {
    props: {
      isOpen: true,
      isLoading: false,
      materialOptions,
      errors: {},
      userRole: 'admin',
      ...props,
    },
    global: {
      stubs: { Teleport: true, Transition: false },
    },
  });

/** Jalankan timer palsu + antrean microtask tanpa flushPromises (yang memakai setTimeout). */
const settle = async (ms = 0) => {
  await vi.advanceTimersByTimeAsync(ms);
  await nextTick();
};

const findButton = (wrapper: VueWrapper, text: string) =>
  wrapper.findAll('button').find((button) => button.text().trim() === text);

const submitButton = (wrapper: VueWrapper) =>
  wrapper.findAll('button').find((button) => button.text().includes('Simpan Movement'))!;

const quantityInput = (wrapper: VueWrapper) =>
  wrapper.findAll('input[inputmode="decimal"]')[0]!;

const inputByLabel = (wrapper: VueWrapper, labelText: string) => {
  const label = wrapper.findAll('label').find((item) => item.text().includes(labelText))!;
  return wrapper.find(`input[id="${label.attributes('for')}"]`);
};

const reasonInput = (wrapper: VueWrapper) =>
  wrapper.find('input[placeholder*="Pengiriman supplier"]');

const unitSelect = (wrapper: VueWrapper) => wrapper.findAll('select').at(-1)!;

const fillBaseForm = async (
  wrapper: VueWrapper,
  options: { qty?: string; gross?: string; reason?: string; type?: string } = {},
) => {
  await wrapper.find('select').setValue('1');
  await settle();

  const category = options.type ?? 'Masuk';
  await findButton(wrapper, category)!.trigger('click');
  await settle();

  await quantityInput(wrapper).setValue(options.qty ?? '2');

  if (category === 'Masuk') {
    const costInput = wrapper.findAll('input[inputmode="decimal"]')[1]!;
    await costInput.setValue(options.gross ?? '250000');
  }

  await reasonInput(wrapper).setValue(options.reason ?? 'Pengiriman supplier');
};

describe('MovementFormModal', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();

    vi.mocked(unitApi.getMaterialUnits).mockResolvedValue(
      axiosResponse({ data: [baseUnit, purchaseUnit] }),
    );
    vi.mocked(inventoryApi.previewMovement).mockResolvedValue(
      axiosResponse({ data: previewPayload() }),
    );
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  describe('Rendering', () => {
    it('tidak render saat isOpen=false', () => {
      const wrapper = createWrapper({ isOpen: false });

      expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    });

    it('render dialog dengan judul dan deskripsi saat isOpen=true', () => {
      const wrapper = createWrapper();

      expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
      expect(wrapper.text()).toContain('Catat Stock Movement');
      expect(wrapper.text()).toContain('Pratinjau dihitung server');
    });

    it('merender field bahan, tipe, jumlah, satuan, alasan, dan referensi', () => {
      const wrapper = createWrapper();

      const text = wrapper.text();
      expect(text).toContain('Bahan Baku');
      expect(text).toContain('Tipe Movement');
      expect(text).toContain('Jumlah');
      expect(text).toContain('Satuan');
      expect(text).toContain('Alasan');
      expect(text).toContain('ID Referensi');
    });

    it('menampilkan opsi material dari props', () => {
      const wrapper = createWrapper();

      expect(wrapper.find('select').text()).toContain('Fresh Milk UHT');
    });

    it('merender tiga kategori tipe movement', () => {
      const wrapper = createWrapper();

      expect(findButton(wrapper, 'Masuk')).toBeTruthy();
      expect(findButton(wrapper, 'Keluar')).toBeTruthy();
      expect(findButton(wrapper, 'Penyesuaian')).toBeTruthy();
    });

    it('memakai dialog modal dengan aria-labelledby', () => {
      const wrapper = createWrapper();
      const dialog = wrapper.find('[role="dialog"]');

      expect(dialog.attributes('aria-modal')).toBe('true');
      expect(dialog.attributes('aria-labelledby')).toBeTruthy();
      expect(dialog.attributes('tabindex')).toBe('-1');
    });
  });

  describe('Satuan dan konversi', () => {
    it('memuat satuan valid saat bahan dipilih', async () => {
      const wrapper = createWrapper();

      await wrapper.find('select').setValue('1');
      await settle();

      expect(unitApi.getMaterialUnits).toHaveBeenCalledWith(1);
      expect(unitSelect(wrapper).text()).toContain('KG');
      expect(unitSelect(wrapper).text()).toContain('KARTON');
    });

    it('memakai satuan dasar sebagai default untuk tipe non-pembelian', async () => {
      const wrapper = createWrapper();

      await wrapper.find('select').setValue('1');
      await settle();

      expect((unitSelect(wrapper).element as HTMLSelectElement).value).toBe('1');
    });

    it('mengirim quantity dasar saat bahan belum punya satuan dasar', async () => {
      // Bahan lama (mis. hasil seeder) bisa belum punya base unit.
      vi.mocked(unitApi.getMaterialUnits).mockResolvedValue(
        axiosResponse({ data: [purchaseUnit] }),
      );

      const wrapper = createWrapper();
      await wrapper.find('select').setValue('1');
      await settle();

      await findButton(wrapper, 'Keluar')!.trigger('click');
      await settle();
      await quantityInput(wrapper).setValue('5');
      await reasonInput(wrapper).setValue('Stock opname');

      await settle(300);
      await settle();
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')![0]![0]).toMatchObject({
        movement_type: 'OUT',
        quantity: '5.0000',
      });
      expect(wrapper.emitted('submit')![0]![0]).not.toHaveProperty('input_qty');
    });

    it('berpindah ke default purchase unit saat memilih pembelian', async () => {
      const wrapper = createWrapper();

      await wrapper.find('select').setValue('1');
      await settle();
      await findButton(wrapper, 'Masuk')!.trigger('click');
      await settle();

      expect((unitSelect(wrapper).element as HTMLSelectElement).value).toBe('2');
    });

    it('menampilkan hint konversi satuan terpilih', async () => {
      const wrapper = createWrapper();

      await wrapper.find('select').setValue('1');
      await settle();
      await unitSelect(wrapper).setValue('2');

      expect(wrapper.text()).toContain('1 KARTON = 12 KG');
    });
  });

  describe('Biaya pembelian', () => {
    it('field biaya hanya muncul untuk PURCHASE_IN', async () => {
      const wrapper = createWrapper();

      await wrapper.find('select').setValue('1');
      await settle();
      await findButton(wrapper, 'Masuk')!.trigger('click');
      expect(wrapper.text()).toContain('Biaya Pembelian');

      await findButton(wrapper, 'Keluar')!.trigger('click');
      expect(wrapper.text()).not.toContain('Biaya Pembelian');
    });

    it('toggle mode mengubah label nominal', async () => {
      const wrapper = createWrapper();
      await wrapper.find('select').setValue('1');
      await settle();
      await findButton(wrapper, 'Masuk')!.trigger('click');

      expect(wrapper.text()).toContain('Total nota (Rp)');

      await findButton(wrapper, 'Harga per Satuan')!.trigger('click');
      expect(wrapper.text()).toContain('Harga per KARTON (Rp)');
    });

    it('menampilkan peringatan saat total bersih negatif', async () => {
      const wrapper = createWrapper();
      await wrapper.find('select').setValue('1');
      await settle();
      await findButton(wrapper, 'Masuk')!.trigger('click');

      const costInput = wrapper.findAll('input[inputmode="decimal"]')[1]!;
      await costInput.setValue('1000');

      const discountToggle = wrapper.findAll('button').find((b) => b.text().includes('Diskon'))!;
      await discountToggle.trigger('click');
      await inputByLabel(wrapper, 'Diskon (Rp)').setValue('5000');

      expect(wrapper.text()).toContain('Total bersih tidak boleh negatif');
    });
  });

  describe('Pratinjau server', () => {
    it('memanggil preview setelah debounce 300 ms', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper);

      expect(inventoryApi.previewMovement).not.toHaveBeenCalled();

      await settle(300);
      await settle();

      expect(inventoryApi.previewMovement).toHaveBeenCalledTimes(1);
      expect(inventoryApi.previewMovement).toHaveBeenCalledWith(
        expect.objectContaining({
          raw_material_id: 1,
          movement_type: 'PURCHASE_IN',
          input_qty: '2.0000',
          input_unit_id: 2,
          reason: 'Pengiriman supplier',
        }),
      );
    });

    it('hanya mengirim payload terakhir saat mengetik cepat', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper, { qty: '2' });

      await settle(150);
      await quantityInput(wrapper).setValue('3');
      await settle(300);
      await settle();

      expect(inventoryApi.previewMovement).toHaveBeenCalledTimes(1);
      expect(vi.mocked(inventoryApi.previewMovement).mock.calls[0]![0].input_qty).toBe('3.0000');
    });

    it('menampilkan hasil pratinjau dari server', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper);

      await settle(300);
      await settle();

      expect(wrapper.text()).toContain('24 KG');
      expect(wrapper.text()).toContain('Rp 12.000');
    });

    it('memakai reason placeholder agar pratinjau tetap jalan sebelum alasan diisi', async () => {
      const wrapper = createWrapper();
      await wrapper.find('select').setValue('1');
      await settle();
      await findButton(wrapper, 'Masuk')!.trigger('click');
      await quantityInput(wrapper).setValue('2');
      await wrapper.findAll('input[inputmode="decimal"]')[1]!.setValue('250000');

      await settle(300);
      await settle();

      expect(vi.mocked(inventoryApi.previewMovement).mock.calls[0]![0].reason).toBe('Pratinjau');
    });
  });

  describe('Anomali dan approval', () => {
    const fillAnomaly = async (wrapper: VueWrapper) => {
      vi.mocked(inventoryApi.previewMovement).mockResolvedValue(
        axiosResponse({
          data: previewPayload({ requires_approval: true, variance_percent: '45.00' }),
        }),
      );

      await fillBaseForm(wrapper);
      await settle(300);
      await settle();
    };

    it('admin/manager wajib mencentang verifikasi sebelum simpan', async () => {
      const wrapper = createWrapper();
      await fillAnomaly(wrapper);

      expect(wrapper.text()).toContain('Saya sudah memverifikasi angka nota ini benar');
      expect(submitButton(wrapper).attributes('disabled')).toBeDefined();

      await wrapper.find('input[type="checkbox"]').setValue(true);
      expect(submitButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('role inventory tidak melihat checkbox tetapi melihat label approval', async () => {
      const wrapper = createWrapper({ userRole: 'inventory' });
      await fillAnomaly(wrapper);

      expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
      expect(wrapper.text()).toContain('Kirim untuk Persetujuan Manager');
      expect(submitButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('verifikasi direset saat tipe movement berganti', async () => {
      const wrapper = createWrapper();
      await fillAnomaly(wrapper);

      await wrapper.find('input[type="checkbox"]').setValue(true);
      await findButton(wrapper, 'Keluar')!.trigger('click');
      await settle(300);

      const checkbox = wrapper.find('input[type="checkbox"]');
      expect(checkbox.exists()).toBe(true);
      expect((checkbox.element as HTMLInputElement).checked).toBe(false);
    });

    it('mengirim anomaly_acknowledged setelah verifikasi', async () => {
      const wrapper = createWrapper();
      await fillAnomaly(wrapper);

      await wrapper.find('input[type="checkbox"]').setValue(true);
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')).toHaveLength(1);
      expect(wrapper.emitted('submit')![0]![0]).toMatchObject({
        anomaly_acknowledged: true,
      });
    });

    it('tidak mengirim anomaly_acknowledged tanpa verifikasi', async () => {
      const wrapper = createWrapper({ userRole: 'inventory' });
      await fillAnomaly(wrapper);

      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')![0]![0]).not.toHaveProperty('anomaly_acknowledged');
    });

    it('tidak submit anomali dengan alasan kurang dari 10 karakter', async () => {
      const wrapper = createWrapper();
      await fillAnomaly(wrapper);

      await wrapper.find('input[type="checkbox"]').setValue(true);
      await reasonInput(wrapper).setValue('pendek');
      await settle(300);
      await settle();

      expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
      await submitButton(wrapper).trigger('click');
      expect(wrapper.emitted('submit')).toBeUndefined();
    });
  });

  describe('Submit payload', () => {
    it('mengirim decimal string bertitik, bukan float', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper, { qty: '2,5' });

      const costInput = wrapper.findAll('input[inputmode="decimal"]')[1]!;
      await costInput.setValue('250000');
      await settle(300);
      await settle();

      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')).toHaveLength(1);
      expect(wrapper.emitted('submit')![0]![0]).toMatchObject({
        raw_material_id: 1,
        movement_type: 'PURCHASE_IN',
        input_qty: '2.5000',
        input_unit_id: 2,
        cost_input_mode: 'total',
        gross_total_cost: '250000.00',
        reason: 'Pengiriman supplier',
        reference_id: null,
      });
    });

    it('mode per unit mengirim unit_cost', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper);
      await findButton(wrapper, 'Harga per Satuan')!.trigger('click');
      const costInput = wrapper.findAll('input[inputmode="decimal"]')[1]!;
      await costInput.setValue('12500');

      await settle(300);
      await settle();

      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')![0]![0]).toMatchObject({
        cost_input_mode: 'per_unit',
        unit_cost: '12500.00',
      });
    });

    it('mengirim diskon dan biaya tambahan dari accordion', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper);
      const costInput = wrapper.findAll('input[inputmode="decimal"]')[1]!;
      await costInput.setValue('250000');

      await wrapper.findAll('button').find((b) => b.text().includes('Diskon'))!.trigger('click');
      await inputByLabel(wrapper, 'Diskon (Rp)').setValue('5000');
      await inputByLabel(wrapper, 'Biaya tambahan').setValue('2000');

      await settle(300);
      await settle();

      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')![0]![0]).toMatchObject({
        discount_amount: '5000.00',
        allocated_extra_cost: '2000.00',
      });
    });

    it('men-trim alasan dan mengubah referensi kosong menjadi null', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper, { reason: '  Stock opname  ' });

      await settle(300);
      await settle();
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')![0]![0]).toMatchObject({
        reason: 'Stock opname',
        reference_id: null,
      });
    });

    it('tidak submit saat alasan kurang dari 3 karakter', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper, { reason: 'ab' });

      await settle(300);
      await settle();
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')).toBeUndefined();
    });

    it('tidak submit saat jumlah nol', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper, { qty: '0' });

      await settle(300);
      await settle();
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')).toBeUndefined();
    });

    it('menolak jumlah negatif untuk tipe masuk', async () => {
      const wrapper = createWrapper();
      await fillBaseForm(wrapper, { qty: '-2' });

      await settle(300);
      await settle();
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')).toBeUndefined();
    });

    it('penyesuaian menerima delta negatif', async () => {
      const wrapper = createWrapper();
      await wrapper.find('select').setValue('1');
      await settle();
      await findButton(wrapper, 'Penyesuaian')!.trigger('click');
      await quantityInput(wrapper).setValue('-3');
      await reasonInput(wrapper).setValue('Stock opname');

      await settle(300);
      await settle();
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')![0]![0]).toMatchObject({
        movement_type: 'ADJUSTMENT',
        input_qty: '-3.0000',
      });
    });

    it('submit disabled saat isLoading=true', async () => {
      const wrapper = createWrapper({ isLoading: true });

      expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
    });
  });

  describe('Error dan penutupan', () => {
    it('menampilkan error validasi dari props', () => {
      const wrapper = createWrapper({
        errors: {
          reason: ['Alasan wajib diisi'],
          input_qty: ['Jumlah tidak valid'],
        },
      });

      expect(wrapper.text()).toContain('Alasan wajib diisi');
      expect(wrapper.text()).toContain('Jumlah tidak valid');
    });

    it('emit close saat tombol X diklik', async () => {
      const wrapper = createWrapper();

      await wrapper.find('button[aria-label="Tutup dialog"]').trigger('click');

      expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('emit close saat Batal diklik', async () => {
      const wrapper = createWrapper();

      await findButton(wrapper, 'Batal')!.trigger('click');

      expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('emit close saat backdrop diklik', async () => {
      const wrapper = createWrapper();

      await wrapper.find('.fixed').trigger('click');

      expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('tidak emit close saat konten dialog diklik', async () => {
      const wrapper = createWrapper();

      await wrapper.find('[role="dialog"]').trigger('click');

      expect(wrapper.emitted('close')).toBeUndefined();
    });

    it('Batal disabled saat isLoading=true', () => {
      const wrapper = createWrapper({ isLoading: true });

      expect(findButton(wrapper, 'Batal')!.attributes('disabled')).toBeDefined();
    });
  });

  describe('Props reactivity', () => {
    it('form reset saat modal dibuka ulang', async () => {
      const wrapper = createWrapper();

      await wrapper.find('select').setValue('1');
      await settle();
      await wrapper.setProps({ isOpen: false });
      await wrapper.setProps({ isOpen: true });

      expect((wrapper.find('select').element as HTMLSelectElement).value).toBe('');
    });

    it('modal tertutup saat isOpen=false', async () => {
      const wrapper = createWrapper();

      await wrapper.setProps({ isOpen: false });

      expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    });
  });
});
