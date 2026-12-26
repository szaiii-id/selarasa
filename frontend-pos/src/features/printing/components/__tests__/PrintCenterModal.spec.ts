// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import PrintCenterModal from '../PrintCenterModal.vue';
import { usePrintingStore } from '../../stores/printingStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { usePrintService } from '../../services/printService';
import type { PrintJob } from '@shared/types/printing';

vi.mock('../../services/printService', () => ({
  usePrintService: vi.fn(),
}));

const job: PrintJob = {
  id: 7,
  batch_id: 'batch-1',
  outlet_id: 1,
  printer_id: 1,
  printer_name: 'Kasir',
  printer: {
    id: 1,
    name: 'Kasir',
    connection_type: 'network',
    host: '192.168.1.50',
    port: 9100,
    usb_path: null,
    chars_per_line: 32,
    supports_cash_drawer: true,
    is_active: true,
  },
  station_key: 'cashier',
  station_name: 'Kasir',
  document_type: 'receipt',
  reference_type: 'order',
  reference_id: 9,
  reference_number: 'ORD-1',
  source_job_id: null,
  is_reprint: false,
  copy_number: 1,
  reprint_reason: null,
  requested_by: 'u1',
  approved_by: null,
  status: 'printed',
  chars_per_line: 32,
  preview: {
    type: 'receipt',
    chars_per_line: 32,
    title: 'STRUK PEMBAYARAN',
    subtitle: [],
    header: [],
    meta: [{ label: 'No', value: 'ORD-1' }],
    items: [],
    rows: [{ label: 'Total', value: 'Rp 10.000', emphasis: true }],
    payments: [],
    notes: [],
    footer: [],
    is_reprint: false,
    copy_number: 1,
    reprint_reason: null,
    open_drawer: true,
  },
  content_sha256: 'abc',
  byte_length: 100,
  attempts: 1,
  error_code: null,
  error_message: null,
  printed_at: '2026-12-26T10:00:00+00:00',
  created_at: '2026-12-26T10:00:00+00:00',
  updated_at: '2026-12-26T10:00:00+00:00',
};

const reprintJob = vi.fn();
const openDrawerForJob = vi.fn();

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(usePrintService).mockReturnValue({
    reprintJob,
    openDrawerForJob,
  } as unknown as ReturnType<typeof usePrintService>);
});

const mountModal = async (role: 'cashier' | 'admin') => {
  const pinia = createPinia();
  setActivePinia(pinia);
  const store = usePrintingStore(pinia);
  store.recentJobs = [job];
  store.config = {
    outlet_id: 1,
    printers: [],
    routes: [],
    require_pin_for_reprint: true,
    blind_close_enabled: true,
    max_bytes: 262144,
  };
  const auth = useAuthStore(pinia);
  auth.user = { id: 'u1', name: 'User', username: 'user', role } as never;
  const wrapper = mount(PrintCenterModal, {
    props: { isOpen: true },
    global: { plugins: [pinia], stubs: { Teleport: true } },
  });
  await flushPromises();
  return { wrapper, store };
};

describe('PrintCenterModal', () => {
  it('shows job preview and requires reason + supervisor PIN for cashier reprint', async () => {
    reprintJob.mockResolvedValue({ ...job, id: 8, is_reprint: true });
    const { wrapper } = await mountModal('cashier');

    expect(wrapper.find('[data-testid="print-receipt-preview"]').text()).toContain('STRUK PEMBAYARAN');
    await wrapper.find('[data-testid="print-action-reprint"]').trigger('click');
    expect(wrapper.find('[data-testid="print-action-submit"]').attributes('disabled')).toBeDefined();
    await wrapper.find('[data-testid="print-action-reason"]').setValue('Struk rusak');
    await wrapper.find('[data-testid="print-action-username"]').setValue('supervisor');
    await wrapper.find('[data-testid="print-action-pin"]').setValue('123456');
    expect(wrapper.find('[data-testid="print-action-submit"]').attributes('disabled')).toBeUndefined();

    await wrapper.find('[data-testid="print-action-form"]').trigger('submit');
    await flushPromises();

    expect(reprintJob).toHaveBeenCalledWith(7, {
      reason: 'Struk rusak',
      approval_username: 'supervisor',
      approval_pin: '123456',
    });
  });

  it('lets admin open the drawer with reason only', async () => {
    openDrawerForJob.mockResolvedValue({ ...job, id: 9, document_type: 'open_drawer' });
    const { wrapper } = await mountModal('admin');

    await wrapper.find('[data-testid="print-action-open-drawer"]').trigger('click');
    await wrapper.find('[data-testid="print-action-reason"]').setValue('Buka laci kas');
    await wrapper.find('[data-testid="print-action-form"]').trigger('submit');
    await flushPromises();

    expect(openDrawerForJob).toHaveBeenCalledWith(7, {
      reason: 'Buka laci kas',
      approval_username: null,
      approval_pin: null,
    });
  });
});
