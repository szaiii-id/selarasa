// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import CatalogSettingsForm from '../CatalogSettingsForm.vue';
import ReconciliationSettingsForm from '../ReconciliationSettingsForm.vue';
import PaymentSettingsForm from '../PaymentSettingsForm.vue';
import DiningSettingsForm from '../DiningSettingsForm.vue';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { shiftApi } from '@/features/shifts/api/shiftApi';
import { diningApi } from '@/features/dining/api/diningApi';

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getCatalogSetting: vi.fn(),
    updateCatalogSetting: vi.fn(),
  },
}));

vi.mock('@/features/shifts/api/shiftApi', () => ({
  shiftApi: {
    getReconciliationSettings: vi.fn(),
    updateReconciliationSettings: vi.fn(),
    getPaymentSettings: vi.fn(),
    updatePaymentSettings: vi.fn(),
  },
}));

vi.mock('@/features/dining/api/diningApi', () => ({
  diningApi: {
    settings: vi.fn(),
    updateSettings: vi.fn(),
  },
}));

const catalogSetting = {
  outlet_id: 1,
  target_food_cost_percent: '35.00',
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const reconciliationSetting = {
  outlet_id: 1,
  cash_out_approval_threshold: '500000.00',
  variance_note_threshold: '10000.00',
  blind_close_enabled: true,
  enforce_cash_out_balance_guard: true,
  version: 2,
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const paymentSetting = {
  outlet_id: 1,
  cash_rounding_mode: 'nearest_100' as const,
  enabled_payment_methods: ['cash', 'qris', 'bank_transfer'],
  require_reference_for_edc: false,
  require_reference_for_transfer: true,
  max_split_payments: 3,
  gateway_enabled: false,
  gateway_provider: null,
  credential_profile_key: null,
  qris_mode: 'manual_static' as const,
  qris_expiry_seconds: 300,
  version: 4,
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const diningSetting = {
  outlet_id: 1,
  enforce_stock_soft_check: true,
  require_pin_for_reprint: false,
  allow_hold_without_table: true,
  version: 5,
};

describe('Unified outlet settings forms', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();

    vi.mocked(recipeApi.getCatalogSetting).mockResolvedValue({
      data: { data: catalogSetting },
    } as never);
    vi.mocked(recipeApi.updateCatalogSetting).mockResolvedValue({
      data: { data: { ...catalogSetting, target_food_cost_percent: '20.50' } },
    } as never);

    vi.mocked(shiftApi.getReconciliationSettings).mockResolvedValue({
      data: { data: reconciliationSetting },
    } as never);
    vi.mocked(shiftApi.updateReconciliationSettings).mockResolvedValue({
      data: { data: { ...reconciliationSetting, blind_close_enabled: false, version: 3 } },
    } as never);
    vi.mocked(shiftApi.getPaymentSettings).mockResolvedValue({
      data: { data: paymentSetting },
    } as never);
    vi.mocked(shiftApi.updatePaymentSettings).mockResolvedValue({
      data: { data: { ...paymentSetting, version: 5 } },
    } as never);

    vi.mocked(diningApi.settings).mockResolvedValue({
      data: { data: diningSetting },
    } as never);
    vi.mocked(diningApi.updateSettings).mockResolvedValue({
      data: { data: { ...diningSetting, enforce_stock_soft_check: false, version: 6 } },
    } as never);
  });

  it('loads, validates, and saves the catalog target with a dot-decimal payload', async () => {
    const wrapper = mount(CatalogSettingsForm, {
      props: { canEdit: true, outletInactive: false },
    });
    await flushPromises();

    const input = wrapper.find<HTMLInputElement>('#food-cost-target');
    expect(input.element.value).toBe('35');
    expect(wrapper.text()).toContain('Admin Sela');

    await input.setValue('20,5');
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(recipeApi.updateCatalogSetting).toHaveBeenCalledWith({
      target_food_cost_percent: '20.50',
    });
    expect(wrapper.text()).toContain('Tersimpan.');
  });

  it('blocks invalid catalog percentages and shows server field errors', async () => {
    vi.mocked(recipeApi.getCatalogSetting).mockResolvedValueOnce({
      data: { data: { ...catalogSetting, target_food_cost_percent: '35.00' } },
    } as never);
    const wrapper = mount(CatalogSettingsForm, {
      props: { canEdit: true, outletInactive: false },
    });
    await flushPromises();

    const input = wrapper.find('#food-cost-target');
    await input.setValue('0');
    expect(wrapper.text()).toContain('Masukkan angka antara 0,01 dan 100');
    await wrapper.find('form').trigger('submit');
    expect(recipeApi.updateCatalogSetting).not.toHaveBeenCalled();
  });

  it('keeps the catalog form read-only for managers and inactive outlets', async () => {
    const manager = mount(CatalogSettingsForm, {
      props: { canEdit: false, outletInactive: false },
    });
    await flushPromises();

    expect(manager.find<HTMLInputElement>('#food-cost-target').element.disabled).toBe(true);
    expect(manager.text()).toContain('Hanya admin yang dapat mengubah target food cost.');
    expect(manager.text()).not.toContain('Simpan target');

    const inactive = mount(CatalogSettingsForm, {
      props: { canEdit: true, outletInactive: true },
    });
    await flushPromises();

    expect(inactive.find<HTMLInputElement>('#food-cost-target').element.disabled).toBe(true);
    expect(inactive.text()).toContain('Outlet nonaktif');
    expect(inactive.text()).not.toContain('Simpan target');
  });

  it('loads and saves reconciliation settings with expected_version', async () => {
    const wrapper = mount(ReconciliationSettingsForm, {
      props: { canEdit: true, outletInactive: false },
    });
    await flushPromises();

    const threshold = wrapper.find<HTMLInputElement>('#reconciliation-cash-out-threshold');
    expect(threshold.element.value).toBe('500000.00');
    expect(wrapper.text()).toContain('Rp 500.000');

    await threshold.setValue('750000.00');
    await wrapper.find('#reconciliation-blind-close').setValue(false);
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(shiftApi.updateReconciliationSettings).toHaveBeenCalledWith({
      cash_out_approval_threshold: '750000.00',
      variance_note_threshold: '10000.00',
      blind_close_enabled: false,
      enforce_cash_out_balance_guard: true,
      expected_version: 2,
    });
    expect(wrapper.text()).toContain('Tersimpan.');
  });

  it('forces reconciliation settings read-only when the backend returns 409 outlet_inactive', async () => {
    vi.mocked(shiftApi.getReconciliationSettings).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'outlet_inactive' } },
    });
    const wrapper = mount(ReconciliationSettingsForm, {
      props: { canEdit: true, outletInactive: false },
    });
    await flushPromises();

    expect(wrapper.text()).toContain('Outlet nonaktif. Pengaturan hanya dapat dibaca.');
    expect(wrapper.find('form').exists()).toBe(false);
  });

  it('loads and saves payment settings including toggled payment methods', async () => {
    const wrapper = mount(PaymentSettingsForm, {
      props: { canEdit: true, outletInactive: false },
    });
    await flushPromises();

    expect(wrapper.find<HTMLSelectElement>('#payment-rounding-mode').element.value).toBe('nearest_100');
    expect(wrapper.find<HTMLInputElement>('#payment-max-split').element.value).toBe('3');

    await wrapper.find('#payment-rounding-mode').setValue('none');
    await wrapper.find('#payment-method-qris').setValue(false);
    await wrapper.find('#payment-method-edc_debit').setValue(true);
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(shiftApi.updatePaymentSettings).toHaveBeenCalledWith({
      cash_rounding_mode: 'none',
      enabled_payment_methods: ['cash', 'bank_transfer', 'edc_debit'],
      require_reference_for_edc: false,
      require_reference_for_transfer: true,
      max_split_payments: 3,
      gateway_enabled: false,
      gateway_provider: null,
      credential_profile_key: null,
      qris_mode: 'manual_static',
      qris_expiry_seconds: 300,
      expected_version: 4,
    });
    expect(wrapper.text()).toContain('Tersimpan.');
  });

  it('configures dynamic gateway fields and shows server validation errors', async () => {
    const wrapper = mount(PaymentSettingsForm, {
      props: { canEdit: true, outletInactive: false },
    });
    await flushPromises();

    await wrapper.find('#payment-gateway-enabled').setValue(true);
    await wrapper.find('#payment-gateway-provider').setValue('midtrans');
    await wrapper.find('#payment-credential-profile-key').setValue('midtrans_default');
    await wrapper.find('#payment-qris-mode').setValue('both');
    await wrapper.find('#payment-qris-expiry-seconds').setValue(600);
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(shiftApi.updatePaymentSettings).toHaveBeenCalledWith({
      cash_rounding_mode: 'nearest_100',
      enabled_payment_methods: ['cash', 'qris', 'bank_transfer'],
      require_reference_for_edc: false,
      require_reference_for_transfer: true,
      max_split_payments: 3,
      gateway_enabled: true,
      gateway_provider: 'midtrans',
      credential_profile_key: 'midtrans_default',
      qris_mode: 'both',
      qris_expiry_seconds: 600,
      expected_version: 4,
    });

    vi.mocked(shiftApi.updatePaymentSettings).mockRejectedValueOnce({
      response: {
        status: 422,
        data: {
          code: 'gateway_disabled',
          errors: { qris_mode: ['Dynamic QRIS mode requires gateway_enabled and qris in enabled_payment_methods.'] },
        },
      },
    });
    await wrapper.find('#payment-qris-mode').setValue('dynamic_gateway');
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(wrapper.text()).toContain('Dynamic QRIS mode requires gateway_enabled');
  });

  it('disables gateway inputs for managers and inactive outlets', async () => {
    const wrapper = mount(PaymentSettingsForm, {
      props: { canEdit: false, outletInactive: false },
    });
    await flushPromises();

    expect(wrapper.find<HTMLInputElement>('#payment-gateway-enabled').element.disabled).toBe(true);
    expect(wrapper.find<HTMLSelectElement>('#payment-qris-mode').element.disabled).toBe(true);
    expect(wrapper.find<HTMLInputElement>('#payment-credential-profile-key').element.disabled).toBe(true);
  });

  it('keeps payment settings read-only for managers', async () => {
    const wrapper = mount(PaymentSettingsForm, {
      props: { canEdit: false, outletInactive: false },
    });
    await flushPromises();

    expect(wrapper.find<HTMLSelectElement>('#payment-rounding-mode').element.disabled).toBe(true);
    expect(wrapper.text()).toContain('Hanya admin dapat mengubah.');
    expect(wrapper.text()).not.toContain('Simpan Pengaturan');
  });

  it('loads and saves dining settings with expected_version', async () => {
    const wrapper = mount(DiningSettingsForm, {
      props: { canEdit: true, outletInactive: false },
    });
    await flushPromises();

    expect(wrapper.find<HTMLInputElement>('#dining-enforce-stock-soft-check').element.checked).toBe(true);
    await wrapper.find('#dining-enforce-stock-soft-check').setValue(false);
    await wrapper.find('#dining-require-pin-reprint').setValue(true);
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    expect(diningApi.updateSettings).toHaveBeenCalledWith({
      enforce_stock_soft_check: false,
      require_pin_for_reprint: true,
      allow_hold_without_table: true,
      expected_version: 5,
    });
    expect(wrapper.text()).toContain('Tersimpan.');
  });

  it('keeps dining settings read-only for inactive outlets', async () => {
    const wrapper = mount(DiningSettingsForm, {
      props: { canEdit: true, outletInactive: true },
    });
    await flushPromises();

    expect(wrapper.find<HTMLInputElement>('#dining-enforce-stock-soft-check').element.disabled).toBe(true);
    expect(wrapper.text()).toContain('Outlet nonaktif');
    expect(wrapper.text()).not.toContain('Simpan Pengaturan');
  });
});
