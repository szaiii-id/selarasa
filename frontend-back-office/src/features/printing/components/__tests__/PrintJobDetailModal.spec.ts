// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import PrintJobDetailModal from '../PrintJobDetailModal.vue';
import { printingApi } from '../../api/printingApi';
import type { PrintJob } from '@shared/types/printing';

vi.mock('../../api/printingApi', () => ({
  printingApi: {
    reprint: vi.fn(),
    openDrawer: vi.fn(),
  },
}));

const baseJob: PrintJob = {
  id: 12,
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
    meta: [],
    items: [],
    rows: [],
    payments: [],
    notes: [],
    footer: [],
    is_reprint: false,
    copy_number: 1,
    reprint_reason: null,
    open_drawer: false,
  },
  content_sha256: 'abc',
  byte_length: 100,
  attempts: 1,
  error_code: null,
  error_message: null,
  printed_at: null,
  created_at: '2026-12-26T10:00:00+00:00',
  updated_at: '2026-12-26T10:00:00+00:00',
};

const mountModal = (job: PrintJob) => {
  const pinia = createPinia();
  setActivePinia(pinia);
  return mount(PrintJobDetailModal, {
    props: { job, canEdit: true },
    global: { plugins: [pinia], stubs: { Teleport: true } },
  });
};

beforeEach(() => {
  vi.clearAllMocks();
});

describe('PrintJobDetailModal', () => {
  it('submits a reprint with reason for reprintable document types', async () => {
    vi.mocked(printingApi.reprint).mockResolvedValue({
      data: { data: { ...baseJob, id: 13, is_reprint: true, copy_number: 2 } },
    } as never);
    const wrapper = mountModal(baseJob);

    await wrapper.find('[data-testid="job-reprint-btn"]').trigger('click');
    await wrapper.find('[data-testid="job-action-reason"]').setValue('Struk rusak');
    await wrapper.find('[data-testid="job-action-form"]').trigger('submit');
    await flushPromises();

    expect(printingApi.reprint).toHaveBeenCalledWith(12, { reason: 'Struk rusak' });
    expect(wrapper.emitted('changed')).toBeTruthy();
  });

  it('hides reprint for test_print jobs and lets admin open the drawer with a reason', async () => {
    vi.mocked(printingApi.openDrawer).mockResolvedValue({
      data: { data: { ...baseJob, id: 14, document_type: 'open_drawer' } },
    } as never);
    const wrapper = mountModal({ ...baseJob, document_type: 'test_print' });

    expect(wrapper.find('[data-testid="job-reprint-btn"]').exists()).toBe(false);
    await wrapper.find('[data-testid="job-open-drawer-btn"]').trigger('click');
    await wrapper.find('[data-testid="job-action-reason"]').setValue('Tes buka laci kas');
    await wrapper.find('[data-testid="job-action-form"]').trigger('submit');
    await flushPromises();

    expect(printingApi.openDrawer).toHaveBeenCalledWith(12, { reason: 'Tes buka laci kas' });
    expect(wrapper.emitted('changed')).toBeTruthy();
  });
});
