import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import QRCode from 'qrcode';
import QrTokenModal from '../QrTokenModal.vue';

vi.mock('qrcode', () => ({
  default: {
    toDataURL: vi.fn(),
  },
}));

describe('QrTokenModal', () => {
  afterEach(() => {
    vi.useRealTimers();
    document.querySelectorAll('iframe').forEach((frame) => frame.remove());
  });

  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(QRCode.toDataURL).mockResolvedValue('data:image/png;base64,qr');
  });

  it('renders the client-side QR preview once and emits close without storing the token', async () => {
    const wrapper = mount(QrTokenModal, {
      global: { stubs: { Teleport: true } },
      props: {
        open: true,
        tableLabel: 'A01 — Meja A01',
        publicUrl: 'https://pos.example.test/order/token-123',
        issuedAt: '2026-12-28T11:40:00+00:00',
      },
    });

    await flushPromises();

    expect(QRCode.toDataURL).toHaveBeenCalledWith(
      'https://pos.example.test/order/token-123',
      expect.objectContaining({ width: 360 }),
    );
    expect(wrapper.find('[data-testid="qr-token-preview"] img').attributes('src')).toBe(
      'data:image/png;base64,qr',
    );
    expect(wrapper.find('[data-testid="qr-token-url"]').text()).toBe(
      'https://pos.example.test/order/token-123',
    );
    expect(wrapper.text()).toContain('hanya ditampilkan sekali');

    await wrapper.find('[data-testid="qr-token-close"]').trigger('click');
    expect(wrapper.emitted('close')).toHaveLength(1);
  });

  it('does not render when closed', () => {
    const wrapper = mount(QrTokenModal, {
      global: { stubs: { Teleport: true } },
      props: {
        open: false,
        tableLabel: 'A01',
        publicUrl: '',
        issuedAt: null,
      },
    });

    expect(wrapper.find('[data-testid="qr-token-modal"]').exists()).toBe(false);
    expect(QRCode.toDataURL).not.toHaveBeenCalled();
  });

  it('escapes print HTML and cleans up the hidden iframe after print', async () => {
    vi.useFakeTimers();
    const payload = '<img src=x onerror="window.__xss=1">';
    const wrapper = mount(QrTokenModal, {
      global: { stubs: { Teleport: true } },
      props: {
        open: true,
        tableLabel: payload,
        publicUrl: 'https://pos.example.test/order/token-123?x="><script>window.__xss=1</script>',
        issuedAt: '2026-12-28T11:40:00+00:00',
      },
    });

    await flushPromises();
    await wrapper.find('[data-testid="qr-token-print"]').trigger('click');

    const frame = document.querySelector('iframe');
    expect(frame).not.toBeNull();
    const doc = frame?.contentDocument;
    expect(doc).not.toBeNull();
    expect(doc?.querySelectorAll('script')).toHaveLength(0);
    expect(doc?.querySelectorAll('img')).toHaveLength(1);
    expect(doc?.querySelectorAll('img')[0]?.getAttribute('src')).toBe('data:image/png;base64,qr');
    expect(doc?.body.textContent).toContain(payload);
    expect(doc?.querySelectorAll('[onerror]')).toHaveLength(0);

    vi.advanceTimersByTime(5000);
    expect(document.querySelector('iframe')).toBeNull();
  });

  it('cleans up the hidden iframe on afterprint', async () => {
    const wrapper = mount(QrTokenModal, {
      global: { stubs: { Teleport: true } },
      props: {
        open: true,
        tableLabel: 'Meja A01',
        publicUrl: 'https://pos.example.test/order/token-123',
        issuedAt: null,
      },
    });

    await flushPromises();
    await wrapper.find('[data-testid="qr-token-print"]').trigger('click');

    const frame = document.querySelector('iframe');
    expect(frame).not.toBeNull();
    frame?.contentWindow?.dispatchEvent(new Event('afterprint'));
    expect(document.querySelector('iframe')).toBeNull();
  });
});
