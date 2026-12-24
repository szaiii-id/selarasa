import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { nextTick } from 'vue';
import { mount } from '@vue/test-utils';
import SuccessModal from '../SuccessModal.vue';

const createWrapper = (props = {}) => {
  return mount(SuccessModal, {
    props: {
      isOpen: false,
      title: '',
      message: '',
      ...props
    },
    global: {
      stubs: {
        Transition: true
      }
    }
  });
};

describe('SuccessModal Component', () => {
  // =========================================================================
  // 1. HAPPY & NEGATIVE PATH
  // =========================================================================
  describe('Happy & Negative Path', () => {
    it('[Happy Path] Modal tidak dirender saat isOpen=false', () => {
      const wrapper = createWrapper({ isOpen: false });
      
      expect(wrapper.find('.fixed').exists()).toBe(false);
    });

    it('[Happy Path] Modal dirender saat isOpen=true', () => {
      const wrapper = createWrapper({ isOpen: true });
      
      expect(wrapper.find('.fixed').exists()).toBe(true);
    });

    it('[Happy Path] Menampilkan title dan message yang diberikan', () => {
      const wrapper = createWrapper({
        isOpen: true,
        title: 'Shift Created',
        message: 'The master shift "Morning Shift" has been successfully created.'
      });
      
      expect(wrapper.text()).toContain('Shift Created');
      expect(wrapper.text()).toContain('The master shift "Morning Shift" has been successfully created.');
    });

    it('[Happy Path] Emit "close" saat tombol "Got it, thanks!" diklik', async () => {
      const wrapper = createWrapper({ isOpen: true });
      
      const button = wrapper.find('button');
      await button.trigger('click');
      
      expect(wrapper.emitted('close')).toBeTruthy();
      expect(wrapper.emitted('close')?.length).toBe(1);
    });

    it('[Negative Path] Tidak emit "close" saat modal belum dirender (isOpen=false)', () => {
      const wrapper = createWrapper({ isOpen: false });
      
      expect(wrapper.emitted('close')).toBeFalsy();
    });
  });

  // =========================================================================
  // 2. EQUIVALENCE PARTITIONING
  // =========================================================================
  describe('Equivalence Partitioning', () => {
    it('[Partisi 1 - Title Kosong] Menampilkan title kosong jika tidak diberikan', () => {
      const wrapper = createWrapper({ isOpen: true, title: '' });
      
      const h3 = wrapper.find('h3');
      expect(h3.text()).toBe('');
    });

    it('[Partisi 2 - Message Kosong] Menampilkan message kosong jika tidak diberikan', () => {
      const wrapper = createWrapper({ isOpen: true, message: '' });
      
      const p = wrapper.find('p');
      expect(p.text()).toBe('');
    });

    it('[Partisi 3 - Title Panjang] Menampilkan title panjang dengan benar', () => {
      const longTitle = 'This is a very long title for testing purposes that exceeds normal length';
      const wrapper = createWrapper({ isOpen: true, title: longTitle });
      
      expect(wrapper.text()).toContain(longTitle);
    });

    it('[Partisi 4 - Message Panjang] Menampilkan message panjang dengan benar', () => {
      const longMessage = 'This is a very long message for testing purposes. It contains a lot of text to ensure that the modal can display long messages properly without any issues or truncation.';
      const wrapper = createWrapper({ isOpen: true, message: longMessage });
      
      expect(wrapper.text()).toContain(longMessage);
    });

    it('[Partisi 5 - Title dengan Karakter Khusus] Menampilkan title dengan karakter khusus', () => {
      const specialTitle = 'Shift "Updated" & Saved!';
      const wrapper = createWrapper({ isOpen: true, title: specialTitle });
      
      expect(wrapper.text()).toContain(specialTitle);
    });
  });

  // =========================================================================
  // 3. BOUNDARY VALUE ANALYSIS (BVA)
  // =========================================================================
  describe('Boundary Value Analysis (BVA)', () => {
    it('[BVA - Batas Bawah] Title string kosong', () => {
      const wrapper = createWrapper({ isOpen: true, title: '' });
      
      const h3 = wrapper.find('h3');
      expect(h3.text()).toBe('');
    });

    it('[BVA - Batas Bawah] Message string kosong', () => {
      const wrapper = createWrapper({ isOpen: true, message: '' });
      
      const p = wrapper.find('p');
      expect(p.text()).toBe('');
    });

    it('[BVA - Batas Atas] Title sangat panjang (1000 karakter)', () => {
      const longTitle = 'A'.repeat(1000);
      const wrapper = createWrapper({ isOpen: true, title: longTitle });
      
      expect(wrapper.text()).toContain(longTitle);
    });

    it('[BVA - Batas Atas] Message sangat panjang (1000 karakter)', () => {
      const longMessage = 'B'.repeat(1000);
      const wrapper = createWrapper({ isOpen: true, message: longMessage });
      
      expect(wrapper.text()).toContain(longMessage);
    });

    it('[BVA - Satu Karakter] Title dengan 1 karakter', () => {
      const wrapper = createWrapper({ isOpen: true, title: 'A' });
      
      expect(wrapper.text()).toContain('A');
    });

    it('[BVA - Satu Karakter] Message dengan 1 karakter', () => {
      const wrapper = createWrapper({ isOpen: true, message: 'B' });
      
      expect(wrapper.text()).toContain('B');
    });
  });

  // =========================================================================
  // 4. EDGE CASES & CORNER CASES
  // =========================================================================
  describe('Edge Cases & Corner Cases', () => {
    it('[Edge Case] Mousedown pada backdrop emit "close"', async () => {
      const wrapper = createWrapper({ isOpen: true });
      
      await wrapper.find('.fixed').trigger('mousedown.self');
      
      expect(wrapper.emitted('close')).toBeTruthy();
    });

    it('[Edge Case] Mousedown pada modal content TIDAK emit "close"', async () => {
      const wrapper = createWrapper({ isOpen: true });
      
      const modalContent = wrapper.find('.bg-surface');
      await modalContent.trigger('mousedown');
      
      expect(wrapper.emitted('close')).toBeFalsy();
    });

    it('[Corner Case] Memiliki success icon', () => {
      const wrapper = createWrapper({ isOpen: true });
      
      const svg = wrapper.find('svg');
      expect(svg.exists()).toBe(true);
    });

    it('[Corner Case] Button memiliki text "Got it, thanks!"', () => {
      const wrapper = createWrapper({ isOpen: true });
      
      const button = wrapper.find('button');
      expect(button.text()).toBe('Got it, thanks!');
    });

    it('[Edge Case] Title dirender dalam h3', () => {
      const wrapper = createWrapper({ isOpen: true, title: 'Test Title' });
      
      const h3 = wrapper.find('h3');
      expect(h3.text()).toBe('Test Title');
    });

    it('[Edge Case] Message dirender dalam p tag', () => {
      const wrapper = createWrapper({ isOpen: true, message: 'Test Message' });
      
      const p = wrapper.find('p');
      expect(p.text()).toBe('Test Message');
    });

    it('[Corner Case] Modal memiliki z-index 60', () => {
      const wrapper = createWrapper({ isOpen: true });
      
      const fixedDiv = wrapper.find('.fixed');
      expect(fixedDiv.classes()).toContain('z-[60]');
    });

    it('[Edge Case] Konsisten untuk props yang sama', () => {
      const props = {
        isOpen: true,
        title: 'Test',
        message: 'Test message'
      };
      
      const wrapper1 = createWrapper(props);
      const wrapper2 = createWrapper(props);
      
      expect(wrapper1.text()).toBe(wrapper2.text());
    });

    it('[Edge Case] Modal dirender ulang saat isOpen berubah dari false ke true', async () => {
      const wrapper = createWrapper({ isOpen: false });
      
      expect(wrapper.find('.fixed').exists()).toBe(false);
      
      await wrapper.setProps({ isOpen: true });
      
      expect(wrapper.find('.fixed').exists()).toBe(true);
    });

    it('[Edge Case] Modal disembunyikan saat isOpen berubah dari true ke false', async () => {
      const wrapper = createWrapper({ isOpen: true });
      
      expect(wrapper.find('.fixed').exists()).toBe(true);
      
      await wrapper.setProps({ isOpen: false });
      
      expect(wrapper.find('.fixed').exists()).toBe(false);
    });
  });

  // =========================================================================
  // 5. ACCESSIBILITY
  // =========================================================================
  describe('Accessibility', () => {
    let wrapper: ReturnType<typeof mount> | null = null;

    afterEach(() => {
      wrapper?.unmount();
      wrapper = null;
      document.body.innerHTML = '';
    });

    it('exposes dialog semantics, focuses the action button, and closes on Escape', async () => {
      const trigger = document.createElement('button');
      trigger.textContent = 'Open';
      document.body.appendChild(trigger);
      trigger.focus();

      wrapper = mount(SuccessModal, {
        attachTo: document.body,
        props: { isOpen: true, title: 'Saved', message: 'Done.' },
      });
      await nextTick();

      const dialog = document.querySelector('[role="dialog"]');
      expect(dialog?.getAttribute('aria-modal')).toBe('true');
      expect(dialog?.getAttribute('aria-labelledby')).toBeTruthy();
      const title = dialog?.querySelector('h2, h3');
      expect(title?.id).toBe(dialog?.getAttribute('aria-labelledby'));
      expect(dialog?.contains(document.activeElement)).toBe(true);

      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      await nextTick();
      expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('restores focus to the trigger when closed', async () => {
      const trigger = document.createElement('button');
      trigger.textContent = 'Open';
      document.body.appendChild(trigger);
      trigger.focus();

      wrapper = mount(SuccessModal, {
        attachTo: document.body,
        props: { isOpen: true, title: 'Saved', message: 'Done.' },
      });
      await nextTick();
      await wrapper.setProps({ isOpen: false });
      await nextTick();
      expect(document.activeElement).toBe(trigger);
    });

    it('traps Tab focus within the dialog', async () => {
      wrapper = mount(SuccessModal, {
        attachTo: document.body,
        props: { isOpen: true, title: 'Saved', message: 'Done.' },
      });
      await nextTick();

      const dialog = document.querySelector('[role="dialog"]') as HTMLElement;
      const buttons = Array.from(dialog.querySelectorAll('button')) as HTMLButtonElement[];
      expect(buttons.length).toBeGreaterThan(0);
      const first = buttons[0]!;
      const last = buttons[buttons.length - 1]!;
      last.focus();
      last.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
      await nextTick();
      expect(document.activeElement).toBe(first);
    });

  describe('PIN lock behavior', () => {
    it('does not emit close on Escape when pinCode is present', async () => {
      const wrapper = mount(SuccessModal, {
        attachTo: document.body,
        props: { isOpen: true, title: 'Saved', message: 'Done.', pinCode: '123456', username: 'john' },
        global: { stubs: { Transition: true } },
      });
      try {
        await nextTick();

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        await nextTick();

        expect(wrapper.emitted('close')).toBeFalsy();
      } finally {
        wrapper.unmount();
        document.body.innerHTML = '';
      }
    });

    it('does not emit close on backdrop click when pinCode is present', async () => {
      const wrapper = createWrapper({ isOpen: true, pinCode: '123456', username: 'john' });
      try {
        await wrapper.find('.fixed').trigger('mousedown');

        expect(wrapper.emitted('close')).toBeFalsy();
      } finally {
        wrapper.unmount();
      }
    });

    it('still emits close via Done button when pinCode is present', async () => {
      const wrapper = createWrapper({ isOpen: true, pinCode: '123456', username: 'john', closeText: 'Done' });
      try {
        const doneButton = wrapper.findAll('button').find((b) => b.text().includes('Done'));
        expect(doneButton).toBeDefined();
        await doneButton!.trigger('click');

        expect(wrapper.emitted('close')).toHaveLength(1);
      } finally {
        wrapper.unmount();
      }
    });
  });

  // =========================================================================
  // 6. PIN / CREDENTIALS (merged from users SuccessModal spec)
  // =========================================================================
  describe('PIN / Credentials (UI, Clipboard API & Timers)', () => {
    beforeEach(() => {
      vi.clearAllMocks();

      Object.assign(navigator, {
        clipboard: { writeText: vi.fn().mockResolvedValue(undefined) }
      });
      Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true, writable: true });
      document.execCommand = vi.fn().mockReturnValue(true);
    });

    afterEach(() => {
      vi.useRealTimers();
      vi.restoreAllMocks();
    });

    const mountModal = async (propsData: Record<string, unknown> = {}) => {
      const wrapper = mount(SuccessModal, {
        props: { isOpen: false, ...propsData },
        global: { stubs: { Teleport: true, Transition: true } }
      });
      await wrapper.setProps({ isOpen: true });
      return wrapper;
    };

    it('[UI] Menampilkan teks bawaan (default) jika title dan message tidak dikirim', async () => {
      const wrapper = await mountModal();

      expect(wrapper.text()).toContain('Success!');
      expect(wrapper.text()).toContain('Action completed successfully.');
      expect(wrapper.text()).not.toContain('Generated PIN');
    });

    it('[UI] Menampilkan kotak kredensial PIN dan Username jika props pinCode dikirim', async () => {
      const wrapper = await mountModal({
        title: 'Akun Dibuat',
        message: 'User berhasil dibuat.',
        pinCode: '123456',
        username: 'johndoe',
        closeText: 'Done',
      });

      expect(wrapper.text()).toContain('Akun Dibuat');
      expect(wrapper.text()).toContain('123456');
      expect(wrapper.text()).toContain('@johndoe');
      expect(wrapper.findAll('button').some(b => b.text().includes('Copy PIN Code'))).toBe(true);
    });

    it('[Event] Memancarkan event "close" saat tombol Done diklik', async () => {
      const wrapper = await mountModal({ closeText: 'Done' });

      const doneBtn = wrapper.findAll('button').find(b => b.text() === 'Done')!;
      await doneBtn.trigger('click');

      expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('[Clipboard] Menggunakan Modern API (navigator.clipboard) di lingkungan HTTPS (Secure Context)', async () => {
      const wrapper = await mountModal({ pinCode: '999999', username: 'u' });

      const copyBtn = wrapper.findAll('button').find(b => b.text().includes('Copy PIN Code'))!;
      await copyBtn.trigger('click');

      expect(navigator.clipboard.writeText).toHaveBeenCalledWith('999999');
      expect(wrapper.text()).toContain('Copied to Clipboard!');
    });

    it('[Clipboard] Menggunakan Fallback (document.execCommand) jika navigator.clipboard tidak tersedia (HTTP Biasa)', async () => {
      Object.defineProperty(window, 'isSecureContext', { value: false, configurable: true, writable: true });

      const wrapper = await mountModal({ pinCode: '555555', username: 'u' });
      const copyBtn = wrapper.findAll('button').find(b => b.text().includes('Copy PIN Code'))!;

      await copyBtn.trigger('click');

      expect(navigator.clipboard.writeText).not.toHaveBeenCalled();
      expect(document.execCommand).toHaveBeenCalledWith('copy');
      expect(wrapper.text()).toContain('Copied to Clipboard!');
    });

    it('[Timer & Watcher] Status "Copied" hilang setelah 2 detik, dan reset saat modal dibuka ulang', async () => {
      vi.useFakeTimers();
      const wrapper = await mountModal({ pinCode: '111111', username: 'u' });

      const copyBtn = wrapper.findAll('button').find(b => b.text().includes('Copy PIN Code'))!;

      await copyBtn.trigger('click');
      expect(wrapper.text()).toContain('Copied to Clipboard!');

      vi.advanceTimersByTime(2000);
      await wrapper.vm.$nextTick();

      expect(wrapper.text()).toContain('Copy PIN Code');
      expect(wrapper.text()).not.toContain('Copied to Clipboard!');

      await copyBtn.trigger('click');

      await wrapper.setProps({ isOpen: false });
      await wrapper.setProps({ isOpen: true });

      expect(wrapper.text()).toContain('Copy PIN Code');
    });
  });
  });

});
