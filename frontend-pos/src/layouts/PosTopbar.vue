<script setup lang="ts">
import { ref, onMounted, onBeforeUnmount, watch, computed } from 'vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { useSessionStore } from '@/shared/stores/sessionStore';
import { useIdleTimeout } from '@/shared/composables/useIdleTimeout';
import CloseShiftModal from '@/features/shift/components/CloseShift.vue';
import HandoverShiftModal from '@/features/shift/components/HandoverShift.vue';
import LockScreen from '@/shared/components/common/LockScreen.vue';
import BrandLogo from '@/shared/components/common/BrandLogo.vue';
import PrintBridgeSettingsModal from '@/features/printing/components/PrintBridgeSettingsModal.vue';
import PrintCenterModal from '@/features/printing/components/PrintCenterModal.vue';
import PrintFailureToast from '@/features/printing/components/PrintFailureToast.vue';
import { usePrintingStore } from '@/features/printing/stores/printingStore';
import { usePrintService } from '@/features/printing/services/printService';
import OfflineStatusWidget from '@/features/offline/components/OfflineStatusWidget.vue';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import SelfOrderQueueModal from '@/features/self-order/components/SelfOrderQueueModal.vue';
import { useSelfOrderQueueStore } from '@/features/self-order/stores/selfOrderQueueStore';

const authStore = useAuthStore();
const shiftStore = useShiftStore();
const sessionStore = useSessionStore();
const printingStore = usePrintingStore();
const printService = usePrintService();
const offlineStore = (() => {
  try {
    return useOfflineStore();
  } catch {
    return null;
  }
})();
const selfOrderStore = (() => {
  try {
    return useSelfOrderQueueStore();
  } catch {
    return null;
  }
})();
let selfOrderPollTimer: ReturnType<typeof setInterval> | null = null;
let selfOrderOutletId: number | null | undefined = shiftStore.currentShift?.outlet_id;
let selfOrderQueueLoaded = false;

const isDocumentHidden = (): boolean =>
  typeof document !== 'undefined' && document.hidden;

const stopSelfOrderPolling = (): void => {
  if (selfOrderPollTimer !== null) {
    clearInterval(selfOrderPollTimer);
    selfOrderPollTimer = null;
  }
};

const canPollSelfOrder = (): boolean =>
  selfOrderStore !== null &&
  selfOrderStore.enabled &&
  !isDocumentHidden() &&
  (offlineStore === null || offlineStore.isOnline);

const startSelfOrderPolling = (): void => {
  stopSelfOrderPolling();
  if (
    selfOrderStore === null ||
    !selfOrderStore.enabled ||
    isDocumentHidden()
  ) {
    return;
  }

  selfOrderPollTimer = setInterval(() => {
    if (canPollSelfOrder()) {
      void selfOrderStore.fetchQueue();
    }
  }, 15000);
};

const refreshSelfOrderQueue = async (): Promise<void> => {
  if (selfOrderStore === null) return;
  selfOrderQueueLoaded = true;
  await selfOrderStore.fetchQueue();
  startSelfOrderPolling();
};

const handleSelfOrderVisibilityChange = (): void => {
  if (isDocumentHidden()) {
    stopSelfOrderPolling();
    return;
  }

  if (selfOrderStore !== null && selfOrderStore.enabled) {
    if (offlineStore === null || offlineStore.isOnline) {
      void selfOrderStore.fetchQueue();
    }
    startSelfOrderPolling();
  }
};

const guardOutbox = (action: string): boolean => {
  if (offlineStore !== null && offlineStore.hasUnsyncedOutbox) {
    offlineStore.openGuard(action);
    return false;
  }

  return true;
};

const openCloseShift = (): void => {
  if (!guardOutbox('Tutup Shift')) return;
  isCloseShiftModalOpen.value = true;
};

const openHandover = (): void => {
  if (!guardOutbox('Handover / Ganti Outlet')) return;
  isHandoverModalOpen.value = true;
};

const branchLabel = computed(() => {
  const shift = shiftStore.currentShift;
  if (!shift?.outlet_id) return null;
  const outlet = authStore.accessibleOutlets.find((o) => o.id === shift.outlet_id);
  const code = outlet?.code ?? `OUTLET-${shift.outlet_id}`;
  const tz = outlet?.timezone ?? '';
  const zone = tz === 'Asia/Makassar' ? 'WITA' : tz === 'Asia/Jakarta' ? 'WIB' : tz === 'Asia/Jayapura' ? 'WIT' : tz;
  return zone ? `${code} • ${zone}` : code;
});

// Modal State
const isCloseShiftModalOpen = ref<boolean>(false);
const isHandoverModalOpen = ref<boolean>(false);
const isPrintSettingsOpen = ref<boolean>(false);
const isPrintCenterOpen = ref<boolean>(false);
const isSelfOrderModalOpen = ref<boolean>(false);
const selfOrderPendingCount = computed<number>(() => selfOrderStore?.pendingCount ?? 0);

// Auto-lock if idle for 3 minutes
useIdleTimeout(3, () => {
  sessionStore.lockScreen();
});

onMounted(async () => {
  if (shiftStore.masterShifts.length === 0) {
    await shiftStore.fetchMasterShifts();
  }
  await shiftStore.fetchCurrentShift();
  void printingStore.loadConfig();
  void printService.checkBridge();

  if (
    offlineStore !== null &&
    offlineStore.isOnline &&
    authStore.user !== null &&
    shiftStore.currentShift !== null
  ) {
    void offlineStore.registerAndBootstrap({
      user: authStore.user,
      accessibleOutlets: authStore.accessibleOutlets,
      defaultOutletId: authStore.defaultOutletId,
      shift: shiftStore.currentShift,
    });
  }

  if (selfOrderStore !== null) {
    const outletId = shiftStore.currentShift?.outlet_id ?? null;

    if (!selfOrderQueueLoaded || outletId !== (selfOrderOutletId ?? null)) {
      selfOrderOutletId = outletId;
      void refreshSelfOrderQueue();
    }

    if (typeof document !== 'undefined') {
      document.addEventListener('visibilitychange', handleSelfOrderVisibilityChange);
    }
  }
});

onBeforeUnmount(() => {
  if (typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', handleSelfOrderVisibilityChange);
  }
  stopSelfOrderPolling();
});

watch(
  () => selfOrderStore?.enabled,
  (enabled) => {
    if (enabled) {
      startSelfOrderPolling();
    } else {
      stopSelfOrderPolling();
    }
  },
);

watch(
  () => shiftStore.currentShift?.outlet_id,
  (outletId) => {
    const nextOutletId = outletId ?? null;
    if (nextOutletId === (selfOrderOutletId ?? null) || selfOrderStore === null) return;
    selfOrderOutletId = nextOutletId;
    stopSelfOrderPolling();
    void refreshSelfOrderQueue();
  },
);

// ==========================================
// AUTO-TRIGGER END SHIFT MODAL
// ==========================================
// Automatically monitor if shift time is over and the grace period transaction has been used.
watch(
  () => [shiftStore.shiftStatus, shiftStore.hasUsedGracePeriod, shiftStore.isFinishingOvertimeTransaction],
  ([status, usedGrace, isFinishing]) => {
    // If overtime, grace period is used, and not currently finishing the last transaction
    if (status === 'overtime' && usedGrace && !isFinishing && shiftStore.currentShift) {
      if (offlineStore !== null && offlineStore.hasUnsyncedOutbox) {
        offlineStore.openGuard('Tutup Shift');
        return;
      }
      isCloseShiftModalOpen.value = true; // FORCE OPEN MODAL!
    }
  },
  { immediate: true } // immediate: true ensures this is checked on page refresh as well
);

// Actions after modal success
const handleShiftClosedSuccessfully = async () => {
  await authStore.logout();
};

const handleHandoverSuccessfully = async () => {
  isHandoverModalOpen.value = false;
  sessionStore.clearRateLimit();
  sessionStore.isLocked = false;
  await authStore.logout();
};

const handleHandoverFromLockScreen = (): void => {
  if (!guardOutbox('Handover / Ganti Outlet')) return;
  isHandoverModalOpen.value = true;
};
</script>

<template>
  <!-- Topbar wrapper with Glassmorphism effect -->
  <header class="w-full h-full min-h-[80px] bg-surface/40 backdrop-blur-xl border border-white/60 shadow-[0_8px_30px_rgb(0,0,0,0.04)] rounded-3xl flex items-center justify-between px-4 lg:px-6 gap-3">

    <!-- ============================================ -->
    <!-- LEFT: BrandLogo + Shift Info                 -->
    <!-- ============================================ -->
    <div class="flex min-w-0 flex-1 items-center gap-3 overflow-hidden lg:gap-5">

      <!-- BrandLogo - Implementation like in StartShift -->
      <div class="flex items-center shrink-0">
        <BrandLogo class="h-12 w-auto lg:h-14" />
      </div>

      <!-- Branch badge (read-only during active shift) -->
      <div v-if="branchLabel" class="hidden sm:flex items-center gap-1.5 px-3 py-2 rounded-full border bg-primary/5 backdrop-blur-sm shadow-sm">
        <span class="text-xs font-bold text-primary">{{ branchLabel }}</span>
      </div>

      <!-- Shift Info (Like in Dashboard) -->
      <div class="hidden md:flex items-center gap-2 lg:gap-3 shrink-0">

        <!-- Shift Status -->
        <div class="flex items-center gap-2 px-3 lg:px-4 py-2 rounded-full border bg-white/50 backdrop-blur-sm shadow-sm">
          <span
            class="w-2.5 h-2.5 rounded-full pulse-dot"
            :class="shiftStore.shiftStatus === 'overtime' ? 'bg-error' : 'bg-success'"
          ></span>
          <span
            class="text-xs lg:text-sm font-bold tracking-wider uppercase"
            :class="shiftStore.shiftStatus === 'overtime' ? 'text-error' : 'text-success'"
          >
            {{ shiftStore.currentShift?.status || 'Active' }}
          </span>
        </div>

        <!-- Shift Schedule (Shift Name + Start - End Time) -->
        <div class="hidden xl:flex items-center gap-2 px-4 py-2 rounded-full border bg-white/50 backdrop-blur-sm shadow-sm">
          <svg class="w-4 h-4 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
          </svg>
          <span class="text-sm font-bold text-text-primary">
            {{ shiftStore.activeMasterShift?.name || 'N/A' }}
          </span>
          <span class="text-xs font-semibold text-text-secondary">
            {{ shiftStore.activeMasterShift?.start_time?.substring(0, 5) }} - {{ shiftStore.activeMasterShift?.end_time?.substring(0, 5) }}
          </span>
        </div>

        <!-- Time Remaining (Remaining Shift Time) -->
        <div class="hidden 2xl:flex items-center gap-2 px-4 py-2 rounded-full border bg-white/50 backdrop-blur-sm shadow-sm">
          <svg class="w-4 h-4 text-warning" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
          <span
            class="text-sm font-bold"
            :class="{
              'text-success': shiftStore.shiftStatus === 'safe',
              'text-warning animate-pulse': shiftStore.shiftStatus === 'warning' || shiftStore.shiftStatus === 'grace_period',
              'text-error': shiftStore.shiftStatus === 'overtime'
            }"
          >
            {{ shiftStore.timeRemainingText }}
          </span>
          <span class="text-xs font-semibold text-text-secondary">
            Ends at {{ shiftStore.activeMasterShift?.end_time?.substring(0, 5) }}
          </span>
        </div>
      </div>
    </div>

    <!-- ============================================ -->
    <!-- RIGHT: Action Buttons                        -->
    <!-- ============================================ -->
    <div class="relative z-10 flex shrink-0 items-center gap-2 lg:gap-3">

      <!-- Offline outbox connection status -->
      <OfflineStatusWidget />

      <!-- Self Order queue trigger -->
      <button
        type="button"
        data-testid="self-order-queue-trigger"
        class="relative flex items-center gap-1.5 rounded-2xl border border-primary/30 bg-primary/5 px-3 py-2.5 text-xs font-bold text-primary hover:bg-primary hover:text-white transition-colors"
        title="Antrean Self Order"
        @click="isSelfOrderModalOpen = true"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <rect x="3" y="3" width="7" height="7" rx="1" />
          <rect x="14" y="3" width="7" height="7" rx="1" />
          <rect x="3" y="14" width="7" height="7" rx="1" />
          <path d="M14 14h3v3h-3zM20 14v3M14 20h6" />
        </svg>
        <span class="hidden xl:inline">Self Order</span>
        <span
          v-if="selfOrderPendingCount > 0"
          class="absolute -right-1.5 -top-1.5 inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-error px-1 text-[10px] font-black text-white"
          data-testid="self-order-queue-badge"
        >
          {{ selfOrderPendingCount }}
        </span>
      </button>

      <!-- Local Print Bridge status -->
      <div class="flex items-center gap-1 rounded-2xl border border-custom-border bg-white/60 p-1 shadow-sm">
        <button
          type="button"
          data-testid="print-center-trigger"
          class="flex items-center gap-1.5 rounded-xl px-2.5 py-2 text-xs font-bold text-text-secondary hover:bg-white"
          title="Riwayat cetak & pratinjau"
          @click="isPrintCenterOpen = true"
        >
          <span
            data-testid="print-bridge-status"
            class="h-2 w-2 rounded-full"
            :class="{
              'bg-success': printingStore.bridgeStatus === 'online',
              'bg-error': printingStore.bridgeStatus === 'offline',
              'bg-warning': printingStore.bridgeStatus === 'unknown',
            }"
          ></span>
          <span class="hidden xl:inline">Printer</span>
        </button>
        <button
          type="button"
          data-testid="print-settings-trigger"
          aria-label="Pengaturan printer lokal"
          class="rounded-xl px-2 py-2 text-text-secondary hover:bg-white"
          title="Pengaturan printer lokal"
          @click="isPrintSettingsOpen = true"
        >
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317a1.724 1.724 0 013.35 0l.263.836a1.724 1.724 0 002.605.88l.71-.464 1.42 1.42-.464.71a1.724 1.724 0 00.88 2.605l.836.263a1.724 1.724 0 010 3.35l-.836.263a1.724 1.724 0 00-.88 2.605l.464.71-1.42 1.42-.71-.464a1.724 1.724 0 00-2.605.88l-.263.836a1.724 1.724 0 01-3.35 0l-.263-.836a1.724 1.724 0 00-2.605-.88l-.71.464-1.42-1.42.464-.71a1.724 1.724 0 00-.88-2.605l-.836-.263a1.724 1.724 0 010-3.35l.836-.263a1.724 1.724 0 00.88-2.605l-.464-.71 1.42-1.42.71.464a1.724 1.724 0 002.605-.88l.263-.836z" />
            <circle cx="12" cy="12" r="3" />
          </svg>
        </button>
      </div>

      <!-- Lock Screen Button -->
      <button
        @click="sessionStore.lockScreen()"
        aria-label="Lock screen"
        class="flex items-center gap-2 px-3 lg:px-4 py-3 rounded-2xl bg-white/60 backdrop-blur-md border border-white/80 hover:bg-white text-text-secondary hover:text-primary transition-colors cursor-pointer shadow-sm outline-none focus-visible:ring-2 focus-visible:ring-primary"
        title="Lock Screen"
      >
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
        </svg>
        <span class="hidden sm:inline text-sm font-bold">Lock Screen</span>
      </button>

      <!-- Handover Button -->
      <button
        @click="openHandover"
        :disabled="shiftStore.shiftStatus === 'overtime'"
        aria-label="Handover shift"
        class="flex items-center gap-2 px-3 lg:px-4 py-3 rounded-2xl bg-info/10 border border-info/20 text-info hover:bg-info hover:text-white transition-colors cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed shadow-sm outline-none focus-visible:ring-2 focus-visible:ring-primary"
        title="Handover Shift"
      >
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
        </svg>
        <span class="hidden sm:inline text-sm font-bold">Handover</span>
      </button>

      <!-- Logout Button -->
      <button
        type="button"
        data-testid="pos-logout-btn"
        aria-label="Logout"
        class="flex items-center gap-2 rounded-2xl border border-error/30 bg-error/10 px-3 py-3 text-error shadow-sm transition-colors hover:bg-error hover:text-white"
        title="Logout"
        @click="authStore.logout()"
      >
        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
        </svg>
        <span class="hidden xl:inline text-sm font-bold">Logout</span>
      </button>

      <!-- End Shift Button -->
      <button
        @click="openCloseShift"
        aria-label="End shift"
        class="px-4 lg:px-5 py-3 bg-warning/80 border border-warning backdrop-blur-md text-surface font-semibold shadow-sm hover:bg-warning transition-colors flex items-center gap-2 cursor-pointer rounded-2xl outline-none focus-visible:ring-2 focus-visible:ring-primary"
      >
        <svg class="w-5 h-5 text-surface" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
        </svg>
        <span class="hidden sm:inline text-sm font-bold">End Shift</span>
      </button>

    </div>

    <!-- ============================================ -->
    <!-- GLOBAL MODALS                               -->
    <!-- ============================================ -->
    <CloseShiftModal
      :is-open="isCloseShiftModalOpen"
      @close="isCloseShiftModalOpen = false"
      @success="handleShiftClosedSuccessfully"
    />

    <HandoverShiftModal
      :is-open="isHandoverModalOpen"
      @close="isHandoverModalOpen = false"
      @success="handleHandoverSuccessfully"
    />

    <LockScreen @trigger-handover="handleHandoverFromLockScreen" />
    <PrintBridgeSettingsModal :is-open="isPrintSettingsOpen" @close="isPrintSettingsOpen = false" />
    <PrintCenterModal :is-open="isPrintCenterOpen" @close="isPrintCenterOpen = false" />
    <SelfOrderQueueModal
      v-if="isSelfOrderModalOpen"
      :open="isSelfOrderModalOpen"
      @close="isSelfOrderModalOpen = false"
    />
    <PrintFailureToast />

  </header>
</template>

<style scoped>
@keyframes pulse-dot {
  0%, 100% { opacity: 1; transform: scale(1); }
  50% { opacity: 0.5; transform: scale(1.2); }
}
.pulse-dot {
  animation: pulse-dot 2s infinite ease-in-out;
}
</style>