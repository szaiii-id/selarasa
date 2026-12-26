// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import PrintReceiptPreview from '../PrintReceiptPreview.vue';
import type { PrintPreviewDocument } from '@shared/types/printing';

const preview: PrintPreviewDocument = {
  type: 'receipt',
  chars_per_line: 32,
  title: 'STRUK PEMBAYARAN',
  subtitle: ['BAGIAN 1/2'],
  header: ['Outlet Demo'],
  meta: [{ label: 'No', value: 'ORD-1' }],
  items: [{ name: 'Latte - Large', qty: 2, amount: '70.000', modifiers: ['Less sugar'], notes: ['Panas'] }],
  rows: [{ label: 'Total', value: 'Rp 70.000', emphasis: true, divider: true }],
  payments: [{ label: 'CASH', value: 'Rp 70.000', detail: 'Tunai' }],
  notes: ['Simpan struk ini'],
  footer: ['Terima kasih'],
  is_reprint: true,
  copy_number: 2,
  reprint_reason: 'Struk rusak',
  open_drawer: true,
};

describe('PrintReceiptPreview', () => {
  it('renders reprint banner, meta, items, totals, payments and open drawer marker', () => {
    const wrapper = mount(PrintReceiptPreview, {
      props: { preview, printerName: 'Kasir', status: 'printed' },
    });

    expect(wrapper.find('[data-testid="preview-reprint-banner"]').text()).toContain('CETAK ULANG #2');
    expect(wrapper.text()).toContain('STRUK PEMBAYARAN');
    expect(wrapper.text()).toContain('Latte - Large');
    expect(wrapper.text()).toContain('Less sugar');
    expect(wrapper.text()).toContain('CASH');
    expect(wrapper.text()).toContain('Buka Laci Kas');
    expect(wrapper.text()).toContain('Kasir · 32 kolom');
  });

  it('renders fallback text when preview is null', () => {
    const wrapper = mount(PrintReceiptPreview, { props: { preview: null } });
    expect(wrapper.text()).toContain('Preview tidak tersedia');
  });
});
