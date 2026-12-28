// @vitest-environment jsdom
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { mount, flushPromises, VueWrapper, DOMWrapper } from '@vue/test-utils';
import { useAuthStore } from '@/shared/stores/authStore';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { useSessionStore } from '@/shared/stores/sessionStore';
import PosTopbar from '@/layouts/PosTopbar.vue';

const selfOrderStoreMock = vi.hoisted(() => ({
  enabled: false,
  pendingCount: 0,
  fetchQueue: vi.fn(),
}));

vi.mock('@/features/self-order/stores/selfOrderQueueStore', () => ({
  useSelfOrderQueueStore: () => selfOrderStoreMock,
}));

// Mock stores
vi.mock('@/shared/stores/authStore', () => ({
  useAuthStore: vi.fn(),
}));

vi.mock('@/features/shift/stores/shiftStore', () => ({
  useShiftStore: vi.fn(),
}));

vi.mock('@/shared/stores/sessionStore', () => ({
  useSessionStore: vi.fn(),
}));

// Mock composables
vi.mock('@/shared/composables/useIdleTimeout', () => ({
  useIdleTimeout: vi.fn(),
}));

// Mock printing stores/services (topbar hosts bridge status and modals)
vi.mock('@/features/printing/stores/printingStore', () => ({
  usePrintingStore: () => ({
    bridgeStatus: 'unknown',
    recentJobs: [],
    failures: [],
    loadConfig: vi.fn(),
    updateRecentJob: vi.fn(),
    addFailure: vi.fn(),
    removeFailure: vi.fn(),
    removeFailureForJob: vi.fn(),
    setBridgeStatus: vi.fn(),
  }),
}));
vi.mock('@/features/printing/stores/printSettingsStore', () => ({
  usePrintSettingsStore: () => ({
    enabled: true,
    bridgeUrl: 'http://127.0.0.1:9199',
    bridgeToken: '',
    browserFallback: true,
    normalizedBridgeUrl: () => 'http://127.0.0.1:9199',
    save: vi.fn(),
  }),
}));
vi.mock('@/features/printing/services/printService', () => ({
  usePrintService: () => ({
    checkBridge: vi.fn().mockResolvedValue(true),
    retryJob: vi.fn(),
    fallbackJob: vi.fn(),
    reprintJob: vi.fn(),
    openDrawerForJob: vi.fn(),
  }),
}));

// Mock child components
vi.mock('@/features/shift/components/CloseShift.vue', () => ({
  default: {
    name: 'CloseShiftModal',
    template: '<div class="close-shift-modal"><slot /></div>',
    props: ['isOpen'],
    emits: ['close', 'success'],
  },
}));

vi.mock('@/features/shift/components/HandoverShift.vue', () => ({
  default: {
    name: 'HandoverShiftModal',
    template: '<div class="handover-shift-modal"><slot /></div>',
    props: ['isOpen'],
    emits: ['close', 'success'],
  },
}));

vi.mock('@/shared/components/common/LockScreen.vue', () => ({
  default: {
    name: 'LockScreen',
    template: '<div class="lock-screen"><slot /></div>',
    emits: ['trigger-handover'],
  },
}));

vi.mock('@/shared/components/common/BrandLogo.vue', () => ({
  default: {
    name: 'BrandLogo',
    template: '<div class="brand-logo">BrandLogo</div>',
  },
}));

type MockAuthStore = {
  logout: ReturnType<typeof vi.fn>;
};

type MockShiftStore = {
  masterShifts: Array<{ id: number; name: string; start_time: string; end_time: string; is_active: boolean }>;
  shiftStatus: string;
  hasUsedGracePeriod: boolean;
  isFinishingOvertimeTransaction: boolean;
  currentShift: { status: string } | null;
  activeMasterShift: { name: string; start_time: string; end_time: string } | null;
  timeRemainingText: string;
  fetchMasterShifts: ReturnType<typeof vi.fn>;
  fetchCurrentShift: ReturnType<typeof vi.fn>;
};

type MockSessionStore = {
  isLocked: boolean;
  lockScreen: ReturnType<typeof vi.fn>;
  clearRateLimit: ReturnType<typeof vi.fn>;
};

describe('PosTopbar Component', () => {
  let mockAuthStore: MockAuthStore;
  let mockShiftStore: MockShiftStore;
  let mockSessionStore: MockSessionStore;

  beforeEach(() => {
    vi.clearAllMocks();
    selfOrderStoreMock.enabled = false;
    selfOrderStoreMock.pendingCount = 0;
    selfOrderStoreMock.fetchQueue.mockReset();
    selfOrderStoreMock.fetchQueue.mockResolvedValue(undefined);

    mockAuthStore = {
      logout: vi.fn(),
    };

    mockShiftStore = {
      masterShifts: [],
      shiftStatus: 'safe',
      hasUsedGracePeriod: false,
      isFinishingOvertimeTransaction: false,
      currentShift: {
        status: 'open',
      },
      activeMasterShift: {
        name: 'Morning Shift',
        start_time: '08:00:00',
        end_time: '16:00:00',
      },
      timeRemainingText: '6h 30m left',
      fetchMasterShifts: vi.fn(),
      fetchCurrentShift: vi.fn(),
    };

    mockSessionStore = {
      isLocked: false,
      lockScreen: vi.fn(),
      clearRateLimit: vi.fn(),
    };

    vi.mocked(useAuthStore).mockReturnValue(mockAuthStore as unknown as ReturnType<typeof useAuthStore>);
    vi.mocked(useShiftStore).mockReturnValue(mockShiftStore as unknown as ReturnType<typeof useShiftStore>);
    vi.mocked(useSessionStore).mockReturnValue(mockSessionStore as unknown as ReturnType<typeof useSessionStore>);
  });

  let mountedWrappers: VueWrapper[] = [];

  afterEach(() => {
    mountedWrappers.forEach((wrapper) => wrapper.unmount());
    mountedWrappers = [];
    vi.restoreAllMocks();
  });

  const mountPosTopbar = (): VueWrapper => {
    const wrapper = mount(PosTopbar, {
      global: {
        stubs: {
          Teleport: true,
          Transition: false,
        },
      },
    });
    mountedWrappers.push(wrapper);
    return wrapper;
  };

  // Helper untuk mencari button berdasarkan teks
  const findButtonByText = (wrapper: VueWrapper, text: string): DOMWrapper<HTMLButtonElement> | undefined => {
    return wrapper.findAll('button').find((btn: DOMWrapper<HTMLButtonElement>) => 
      btn.text().includes(text)
    );
  };

  // =====================================================================
  // 1. HAPPY & NEGATIVE PATH
  // =====================================================================
  describe('Happy & Negative Path', () => {
    it('[Happy Path] Menampilkan BrandLogo', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('BrandLogo');
    });

    it('[Happy Path] Menampilkan status shift', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('open');
    });

    it('[Happy Path] Menampilkan nama shift', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('Morning Shift');
    });

    it('[Happy Path] Menampilkan waktu shift', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('08:00');
      expect(wrapper.text()).toContain('16:00');
    });

    it('[Happy Path] Menampilkan waktu tersisa', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('6h 30m left');
    });

    it('[Happy Path] Menampilkan tombol Lock Screen', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('Lock Screen');
    });

    it('[Happy Path] Menampilkan tombol Handover', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('Handover');
    });

    it('[Happy Path] Menampilkan tombol End Shift', () => {
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('End Shift');
    });

    it('[Negative Path] Menampilkan "N/A" jika tidak ada shift aktif', () => {
      mockShiftStore.activeMasterShift = null;
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('N/A');
    });
  });

  // =====================================================================
  // 2. ON MOUNTED
  // =====================================================================
  describe('On Mounted', () => {
    it('[Happy Path] Fetch master shifts jika kosong', async () => {
      mockShiftStore.masterShifts = [];
      mountPosTopbar();
      await flushPromises();

      expect(mockShiftStore.fetchMasterShifts).toHaveBeenCalled();
    });

    it('[Happy Path] Tidak fetch master shifts jika sudah ada', async () => {
      mockShiftStore.masterShifts = [{ id: 1, name: 'Morning', start_time: '08:00:00', end_time: '16:00:00', is_active: true }];
      mountPosTopbar();
      await flushPromises();

      expect(mockShiftStore.fetchMasterShifts).not.toHaveBeenCalled();
    });

    it('[Happy Path] Selalu fetch current shift', async () => {
      mountPosTopbar();
      await flushPromises();

      expect(mockShiftStore.fetchCurrentShift).toHaveBeenCalled();
    });
  });

  // =====================================================================
  // 3. LOCK SCREEN
  // =====================================================================
  describe('Lock Screen', () => {
    it('[Happy Path] Memanggil lockScreen saat tombol diklik', async () => {
      const wrapper = mountPosTopbar();

      const lockButton = findButtonByText(wrapper, 'Lock Screen');
      await lockButton!.trigger('click');

      expect(mockSessionStore.lockScreen).toHaveBeenCalled();
    });

    it('[Happy Path] Membuka modal handover saat trigger-handover dari LockScreen', async () => {
      const wrapper = mountPosTopbar();

      const lockScreen = wrapper.findComponent({ name: 'LockScreen' });
      await lockScreen.vm.$emit('trigger-handover');
      await flushPromises();

      const handoverModal = wrapper.findComponent({ name: 'HandoverShiftModal' });
      expect(handoverModal.props('isOpen')).toBe(true);
    });
  });

  // =====================================================================
  // 4. HANDOVER BUTTON
  // =====================================================================
  describe('Handover Button', () => {
    it('[Happy Path] Membuka modal handover saat tombol diklik', async () => {
      const wrapper = mountPosTopbar();

      const handoverButton = findButtonByText(wrapper, 'Handover');
      await handoverButton!.trigger('click');
      await flushPromises();

      const handoverModal = wrapper.findComponent({ name: 'HandoverShiftModal' });
      expect(handoverModal.props('isOpen')).toBe(true);
    });

    it('[Negative Path] Tombol handover disabled saat overtime', () => {
      mockShiftStore.shiftStatus = 'overtime';
      const wrapper = mountPosTopbar();

      const handoverButton = findButtonByText(wrapper, 'Handover');
      expect(handoverButton!.attributes('disabled')).toBeDefined();
    });

    it('[Happy Path] Tombol handover enabled saat tidak overtime', () => {
      const wrapper = mountPosTopbar();

      const handoverButton = findButtonByText(wrapper, 'Handover');
      expect(handoverButton!.attributes('disabled')).toBeUndefined();
    });
  });

  // =====================================================================
  // 5. END SHIFT BUTTON
  // =====================================================================
  describe('End Shift Button', () => {
    it('[Happy Path] Membuka modal close shift saat tombol diklik', async () => {
      const wrapper = mountPosTopbar();

      const endShiftButton = findButtonByText(wrapper, 'End Shift');
      await endShiftButton!.trigger('click');
      await flushPromises();

      const closeModal = wrapper.findComponent({ name: 'CloseShiftModal' });
      expect(closeModal.props('isOpen')).toBe(true);
    });
  });

  // =====================================================================
  // 6. AUTO-TRIGGER END SHIFT
  // =====================================================================
  describe('Auto-Trigger End Shift', () => {
    it('[Happy Path] Membuka modal close shift saat overtime + grace period used', async () => {
      mockShiftStore.shiftStatus = 'overtime';
      mockShiftStore.hasUsedGracePeriod = true;
      mockShiftStore.isFinishingOvertimeTransaction = false;

      const wrapper = mountPosTopbar();
      await flushPromises();

      const closeModal = wrapper.findComponent({ name: 'CloseShiftModal' });
      expect(closeModal.props('isOpen')).toBe(true);
    });

    it('[Negative Path] Tidak membuka modal saat overtime tapi grace period belum digunakan', async () => {
      mockShiftStore.shiftStatus = 'overtime';
      mockShiftStore.hasUsedGracePeriod = false;
      mockShiftStore.isFinishingOvertimeTransaction = false;

      const wrapper = mountPosTopbar();
      await flushPromises();

      const closeModal = wrapper.findComponent({ name: 'CloseShiftModal' });
      expect(closeModal.props('isOpen')).toBe(false);
    });

    it('[Negative Path] Tidak membuka modal saat sedang finishing overtime transaction', async () => {
      mockShiftStore.shiftStatus = 'overtime';
      mockShiftStore.hasUsedGracePeriod = true;
      mockShiftStore.isFinishingOvertimeTransaction = true;

      const wrapper = mountPosTopbar();
      await flushPromises();

      const closeModal = wrapper.findComponent({ name: 'CloseShiftModal' });
      expect(closeModal.props('isOpen')).toBe(false);
    });
  });

  // =====================================================================
  // 7. MODAL SUCCESS HANDLERS
  // =====================================================================
  describe('Modal Success Handlers', () => {
    it('[Happy Path] Logout saat close shift berhasil', async () => {
      const wrapper = mountPosTopbar();

      const closeModal = wrapper.findComponent({ name: 'CloseShiftModal' });
      await closeModal.vm.$emit('success');
      await flushPromises();

      expect(mockAuthStore.logout).toHaveBeenCalled();
    });

    it('[Happy Path] Logout dan clear state saat handover berhasil', async () => {
      const wrapper = mountPosTopbar();

      const handoverModal = wrapper.findComponent({ name: 'HandoverShiftModal' });
      await handoverModal.vm.$emit('success');
      await flushPromises();

      expect(mockSessionStore.clearRateLimit).toHaveBeenCalled();
      expect(mockAuthStore.logout).toHaveBeenCalled();
    });

    it('[Happy Path] Menutup modal handover saat success', async () => {
      const wrapper = mountPosTopbar();

      const handoverModal = wrapper.findComponent({ name: 'HandoverShiftModal' });
      await handoverModal.vm.$emit('success');
      await flushPromises();

      expect(handoverModal.props('isOpen')).toBe(false);
    });
  });

  // =====================================================================
  // 8. ACCESSIBILITY
  // =====================================================================
  describe('Accessibility', () => {
    it('gives action buttons an accessible name and hides decorative icons', () => {
      const wrapper = mountPosTopbar();

      const lockButton = findButtonByText(wrapper, 'Lock Screen');
      const handoverButton = findButtonByText(wrapper, 'Handover');
      const endShiftButton = findButtonByText(wrapper, 'End Shift');

      for (const button of [lockButton, handoverButton, endShiftButton]) {
        expect(button).toBeDefined();
        expect(button!.attributes('aria-label')).toBeTruthy();

        const svgs = button!.findAll('svg');
        expect(svgs.length).toBeGreaterThan(0);
        svgs.forEach((svg) => {
          expect(svg.attributes('aria-hidden')).toBe('true');
        });
      }
    });

    it('shows a visible keyboard focus indicator on action buttons', () => {
      const wrapper = mountPosTopbar();

      const lockButton = findButtonByText(wrapper, 'Lock Screen');
      const handoverButton = findButtonByText(wrapper, 'Handover');
      const endShiftButton = findButtonByText(wrapper, 'End Shift');

      for (const button of [lockButton, handoverButton, endShiftButton]) {
        expect(button).toBeDefined();
        expect(button!.classes().join(' ')).toMatch(/focus-visible:/);
      }
    });
  });

  // =====================================================================
  // 9. EDGE CASES & CORNER CASES
  // =====================================================================
  describe('Edge Cases & Corner Cases', () => {
    it('[Edge Case] shiftStatus overtime menampilkan dot error', () => {
      mockShiftStore.shiftStatus = 'overtime';
      const wrapper = mountPosTopbar();

      const dot = wrapper.find('.pulse-dot');
      expect(dot.classes()).toContain('bg-error');
    });

    it('[Edge Case] shiftStatus safe menampilkan dot success', () => {
      const wrapper = mountPosTopbar();

      const dot = wrapper.find('.pulse-dot');
      expect(dot.classes()).toContain('bg-success');
    });

    it('[Corner Case] currentShift null menampilkan "Active"', () => {
      mockShiftStore.currentShift = null;
      const wrapper = mountPosTopbar();

      expect(wrapper.text()).toContain('Active');
    });

    it('[Corner Case] Menutup modal close shift saat event close', async () => {
      mockShiftStore.shiftStatus = 'overtime';
      mockShiftStore.hasUsedGracePeriod = true;
      const wrapper = mountPosTopbar();
      await flushPromises();

      const closeModal = wrapper.findComponent({ name: 'CloseShiftModal' });
      await closeModal.vm.$emit('close');
      await flushPromises();

      expect(closeModal.props('isOpen')).toBe(false);
    });
  });

  describe('Self Order polling', () => {
    it('does not keep polling when Self Order is disabled for the outlet', async () => {
      vi.useFakeTimers();
      selfOrderStoreMock.enabled = false;

      try {
        mountPosTopbar();
        await flushPromises();

        expect(selfOrderStoreMock.fetchQueue).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(45000);
        expect(selfOrderStoreMock.fetchQueue).toHaveBeenCalledTimes(1);
      } finally {
        vi.useRealTimers();
      }
    });

    it('pauses the 15s interval while hidden and resumes when visible', async () => {
      vi.useFakeTimers();
      selfOrderStoreMock.enabled = true;

      try {
        mountPosTopbar();
        await flushPromises();

        expect(selfOrderStoreMock.fetchQueue).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(15000);
        expect(selfOrderStoreMock.fetchQueue).toHaveBeenCalledTimes(2);

        Object.defineProperty(document, 'hidden', { configurable: true, value: true });
        document.dispatchEvent(new Event('visibilitychange'));
        selfOrderStoreMock.fetchQueue.mockClear();
        await vi.advanceTimersByTimeAsync(45000);
        expect(selfOrderStoreMock.fetchQueue).not.toHaveBeenCalled();

        Object.defineProperty(document, 'hidden', { configurable: true, value: false });
        document.dispatchEvent(new Event('visibilitychange'));
        await flushPromises();
        expect(selfOrderStoreMock.fetchQueue).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(15000);
        expect(selfOrderStoreMock.fetchQueue).toHaveBeenCalledTimes(2);
      } finally {
        Object.defineProperty(document, 'hidden', { configurable: true, value: false });
        vi.useRealTimers();
      }
    });
  });
});
