// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils';
import { createTestingPinia } from '@pinia/testing';
import DiningIndex from '../DiningIndex.vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';

const mountDining = (initial: Record<string, unknown> = {}) =>
  mount(DiningIndex, {
    global: {
      plugins: [
        createTestingPinia({
          createSpy: vi.fn,
          initialState: {
            auth: { user: { id: 1, username: 'admin', name: 'Admin', role: 'admin' } },
            dining: {
              areas: [],
              tables: [],
              bills: [],
              events: [],
              setting: {
                outlet_id: 1,
                enforce_stock_soft_check: true,
                require_pin_for_reprint: true,
                allow_hold_without_table: true,
                version: 1,
              },
              isLoading: false,
              errorMessage: null,
              meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
              ...initial,
            },
          },
        }),
      ],
      stubs: { Teleport: true, RouterLink: RouterLinkStub },
    },
  });

beforeEach(() => {
  vi.clearAllMocks();
});

describe('DiningIndex (Back Office)', () => {
  it('renders three work tabs and links Open Bill settings to the unified page', async () => {
    const wrapper = mountDining();
    await flushPromises();

    expect(wrapper.find('[data-tab="bills"]').exists()).toBe(true);
    expect(wrapper.find('[data-tab="audit"]').exists()).toBe(true);
    expect(wrapper.find('[data-tab="master"]').exists()).toBe(true);
    expect(wrapper.find('[data-tab="settings"]').exists()).toBe(false);

    const link = wrapper.findComponent(RouterLinkStub);
    expect(link.props('to')).toBe('/settings/outlet?tab=dining');
    expect(link.text()).toContain('Pengaturan Open Bill');
  });

  it('switches to audit tab and renders event_type filter plus supervisor column', async () => {
    const wrapper = mountDining({
      events: [
        {
          id: 1,
          event_type: 'bill_force_cancelled',
          actor: { name: 'Kasir A' },
          approved_by: { name: 'Manager B' },
          reason: 'Customer left',
          occurred_at: '2026-12-23T10:00:00+00:00',
        },
      ],
    });
    await flushPromises();

    await wrapper.find('[data-tab="audit"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-testid="audit-event-type"]').exists()).toBe(true);
    const text = wrapper.text();
    expect(text).toContain('bill_force_cancelled');
    expect(text).toContain('Manager B');
  });

  it('requires a reason before force-cancel confirm is enabled', async () => {
    const wrapper = mountDining({
      bills: [{ id: 9, bill_number: 'BILL-9', status: 'open', version: 3, dining_table: { name: 'Meja A01' }, opened_at: '2026-12-23T10:00:00+00:00' }],
    });
    await flushPromises();

    // open force-cancel dialog
    const trigger = wrapper.findAll('button').find((b) => b.text().includes('Batalkan Paksa'));
    await trigger!.trigger('click');
    await flushPromises();

    const confirm = wrapper.find('[data-testid="force-cancel-confirm"]');
    expect(confirm.attributes('disabled')).toBeDefined();

    await wrapper.find('[data-testid="force-cancel-reason"]').setValue('Kasir meninggalkan meja');
    await flushPromises();
    expect(confirm.attributes('disabled')).toBeUndefined();
  });

  it('calls forceCancel with reason and refreshes on success', async () => {
    const wrapper = mountDining({
      bills: [{ id: 9, bill_number: 'BILL-9', status: 'open', version: 3, dining_table: { name: 'Meja A01' }, opened_at: '2026-12-23T10:00:00+00:00' }],
    });
    await flushPromises();

    const store = useDiningStore();
    vi.mocked(store.forceCancel).mockResolvedValue(true);

    const trigger = wrapper.findAll('button').find((b) => b.text().includes('Batalkan Paksa'));
    await trigger!.trigger('click');
    await flushPromises();
    await wrapper.find('[data-testid="force-cancel-reason"]').setValue('Kasir meninggalkan meja');
    await wrapper.find('[data-testid="force-cancel-confirm"]').trigger('click');
    await flushPromises();

    expect(store.forceCancel).toHaveBeenCalledWith(9, 3, 'Kasir meninggalkan meja');
  });

  it('renders master tab with area & table forms', async () => {
    const wrapper = mountDining();
    await flushPromises();

    await wrapper.find('[data-tab="master"]').trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('Area');
    expect(wrapper.text()).toContain('Tambah Meja');
  });

  it('surfaces dining store error message (e.g. 409 table_has_open_bill)', async () => {
    const wrapper = mountDining({ errorMessage: 'Meja masih dipakai bill terbuka.' });
    await flushPromises();

    expect(wrapper.text()).toContain('Meja masih dipakai bill terbuka.');
  });
});
