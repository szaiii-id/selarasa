<script setup lang="ts">
import { onMounted, computed, ref } from 'vue';
import { useShiftStore } from '@/features/shifts/stores/shiftStore';
import { useModal } from '@/shared/composables/useModal';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import type { MasterShift, CashierShift, ForceClosePayload } from '@/features/shifts/types/shift';

import MasterShiftTable from '@/features/shifts/components/MasterShiftTable.vue';
import CashierShiftTable from '@/features/shifts/components/CashierShiftTable.vue';
import MasterShiftFormModal from '@/features/shifts/components/MasterShiftFormModal.vue';
import ForceCloseModal from '@/features/shifts/components/ForceCloseModal.vue';
import CashierShiftDetailModal from '@/features/shifts/components/CashierShiftDetailModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';

const shiftStore = useShiftStore();
const outletStore = useActiveOutletStore();

const branchLabel = computed(() => {
  const o = outletStore.activeOutlet;
  if (!o) return '';
  const zone = o.timezone === 'Asia/Makassar' ? 'WITA' : o.timezone === 'Asia/Jakarta' ? 'WIB' : o.timezone === 'Asia/Jayapura' ? 'WIT' : o.timezone;
  return `${o.code} • ${zone}`;
});

const activeTab = ref<'master' | 'cashier'>('master');

const formModal = useModal<MasterShift | null>(null);
const successModal = useModal({ title: '', message: '' });
const confirmModal = useModal({ type: 'delete' as const, shift: null as MasterShift | null });
const forceCloseModal = useModal<CashierShift | null>(null);
const detailModal = useModal<CashierShift | null>(null);

const confirmTitle = computed(() => 'Delete Master Shift?');

const confirmMessage = computed(() => {
  const name = confirmModal.data.value?.shift?.name || 'this shift';
  return `Are you sure you want to PERMANENTLY delete "${name}"? This action cannot be undone.`;
});

const loadMasterShifts = () => {
  shiftStore.fetchMasterShifts();
};

const loadCashierShifts = () => {
  shiftStore.fetchCashierShifts();
};

const switchTab = (tab: 'master' | 'cashier') => {
  activeTab.value = tab;
  if (tab === 'master') {
    loadMasterShifts();
  } else {
    loadCashierShifts();
  }
};

const handleAddShift = () => {
  shiftStore.validationErrors = {};
  shiftStore.errorMessage = null;
  formModal.open(null);
};

const handleEditShift = (shift: MasterShift) => {
  shiftStore.validationErrors = {};
  shiftStore.errorMessage = null;
  formModal.open(shift);
};

const handleModalSubmit = async (payload: Partial<MasterShift>) => {
  const isEditing = !!formModal.data.value;
  let success = false;

  if (isEditing) {
    success = await shiftStore.updateMasterShift(formModal.data.value!.id, payload);
  } else {
    success = await shiftStore.createMasterShift(payload);
  }

  if (success) {
    formModal.close();

    const actionText = isEditing ? 'updated' : 'created';
    successModal.open({
      title: isEditing ? 'Shift Updated' : 'Shift Created',
      message: `The master shift "${payload.name}" has been successfully ${actionText}.`
    });
  }
};

const executeConfirmAction = async () => {
  const { type, shift } = confirmModal.data.value || {};
  if (!shift || type !== 'delete') return;

  const success = await shiftStore.deleteMasterShift(shift.id);

  if (success) {
    confirmModal.close();
    successModal.open({
      title: 'Shift Deleted',
      message: `The master shift "${shift.name}" has been permanently deleted.`
    });
  }
};

const handleForceClose = (shift: CashierShift) => {
  shiftStore.validationErrors = {};
  shiftStore.errorMessage = null;
  forceCloseModal.open(shift);
};

const handleViewShift = (shift: CashierShift) => {
  detailModal.open(shift);
};

const handleForceCloseSubmit = async (payload: ForceClosePayload) => {
  const shift = forceCloseModal.data.value;
  if (!shift) return;

  const success = await shiftStore.forceCloseShift(shift.id, payload);

  if (success) {
    forceCloseModal.close();
    successModal.open({
      title: 'Shift Force Closed',
      message: `The shift for "${shift.user?.name || 'cashier'}" has been forcefully closed.`
    });
    return;
  }

  if (shiftStore.errorCode === 'shift_not_open') {
    forceCloseModal.close();
    successModal.open({
      title: 'Shift Sudah Ditutup',
      message: 'Sesi shift sudah ditutup atau diputus; status shift telah diperbarui.'
    });
    return;
  }

  if (shiftStore.errorCode === 'version_conflict') {
    forceCloseModal.close();
    successModal.open({
      title: 'Data Shift Berubah',
      message: 'Data shift telah berubah. Tinjau ulang shift sebelum memutus sesi.'
    });
  }
};

onMounted(() => {
  loadMasterShifts();
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">

    <!-- ========================================== -->
    <!-- PAGE HEADER                                -->
    <!-- ========================================== -->
    <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 bg-surface p-6 rounded-3xl border border-custom-border shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Shift Management</h1>
        <span v-if="branchLabel" class="ml-3 rounded-full bg-primary/10 px-3 py-1 text-xs font-bold text-primary">{{ branchLabel }}</span>
        <p class="text-sm text-text-secondary mt-1">Manage master shifts and monitor cashier shift sessions.</p>
      </div>
    </div>

    <!-- ========================================== -->
    <!-- TABS NAVIGATION                            -->
    <!-- ========================================== -->
    <div class="bg-surface rounded-2xl shadow-sm border border-custom-border p-1.5 flex gap-1.5">
      <button
        @click="switchTab('master')"
        class="flex-1 px-4 py-3 rounded-xl font-semibold text-sm transition-colors"
        :class="activeTab === 'master'
          ? 'bg-primary text-white shadow-md'
          : 'text-text-secondary hover:bg-white/50 hover:text-text-primary'"
      >
        <div class="flex items-center justify-center gap-2">
          <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
          </svg>
          Master Shifts
        </div>
      </button>

      <button
        @click="switchTab('cashier')"
        class="flex-1 px-4 py-3 rounded-xl font-semibold text-sm transition-colors"
        :class="activeTab === 'cashier'
          ? 'bg-primary text-white shadow-md'
          : 'text-text-secondary hover:bg-white/50 hover:text-text-primary'"
      >
        <div class="flex items-center justify-center gap-2">
          <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" />
          </svg>
          Cashier Shifts
        </div>
      </button>
    </div>

    <!-- ========================================== -->
    <!-- TAB CONTENT: MASTER SHIFTS                 -->
    <!-- ========================================== -->
    <div v-if="activeTab === 'master'" class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">

      <div class="px-6 py-4 border-b border-custom-border flex justify-between items-center bg-surface/60">
        <p class="text-sm font-semibold text-text-secondary">Total: {{ shiftStore.masterShifts.length }} master shifts</p>
        <button
          @click="handleAddShift"
          class="px-5 py-2.5 bg-primary hover:bg-primary/90 text-white font-semibold rounded-xl transition-colors shadow-md shadow-primary/20 flex items-center gap-2"
        >
          <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
          </svg>
          Add New Shift
        </button>
      </div>

      <MasterShiftTable
        :shifts="shiftStore.masterShifts"
        :is-loading="shiftStore.isLoading"
        :error-message="shiftStore.errorMessage"
        @edit="handleEditShift"
        @delete="shift => confirmModal.open({ type: 'delete', shift })"
        @retry="loadMasterShifts"
      />
    </div>

    <!-- ========================================== -->
    <!-- TAB CONTENT: CASHIER SHIFTS                -->
    <!-- ========================================== -->
    <div v-if="activeTab === 'cashier'" class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">

      <CashierShiftTable
        :shifts="shiftStore.shiftHistory"
        :is-loading="shiftStore.isLoading"
        :error-message="shiftStore.errorMessage"
        :pagination="shiftStore.pagination"
        @view="handleViewShift"
        @force-close="handleForceClose"
        @retry="loadCashierShifts"
        @page-change="(page) => shiftStore.fetchCashierShifts({ page })"
        @filter-change="(filters) => shiftStore.fetchCashierShifts(filters)"
      />

      <div class="grid gap-3 border-t border-custom-border p-4 md:grid-cols-2">
        <RouterLink
          to="/settings/outlet?tab=rekonsiliasi"
          class="rounded-2xl border border-custom-border bg-surface/60 p-4 text-left transition-colors hover:border-primary/40 hover:bg-white/70"
        >
          <p class="text-xs font-bold uppercase tracking-wider">Pengaturan Rekonsiliasi Kas</p>
          <p class="mt-1 text-[11px] text-text-secondary">
            Ambang otorisasi supervisor, selisih, blind close, dan guard saldo laci.
          </p>
          <p class="mt-2 text-[11px] font-semibold text-primary">Buka Pengaturan Outlet → Rekonsiliasi</p>
        </RouterLink>
        <RouterLink
          to="/settings/outlet?tab=pembayaran"
          class="rounded-2xl border border-custom-border bg-surface/60 p-4 text-left transition-colors hover:border-primary/40 hover:bg-white/70"
        >
          <p class="text-xs font-bold uppercase tracking-wider">Pengaturan Pembayaran</p>
          <p class="mt-1 text-[11px] text-text-secondary">
            Pembulatan tunai, metode aktif, kewajiban referensi, dan batas split.
          </p>
          <p class="mt-2 text-[11px] font-semibold text-primary">Buka Pengaturan Outlet → Pembayaran</p>
        </RouterLink>
      </div>
    </div>

    <!-- ========================================== -->
    <!-- MODALS                                     -->
    <!-- ========================================== -->
    <MasterShiftFormModal
      :is-open="formModal.isOpen.value"
      :is-loading="shiftStore.isLoading"
      :shift-to-edit="formModal.data.value"
      :errors="shiftStore.validationErrors"
      @close="formModal.close()"
      @submit="handleModalSubmit"
    />

    <ForceCloseModal
      :is-open="forceCloseModal.isOpen.value"
      :is-loading="shiftStore.isLoading"
      :shift="forceCloseModal.data.value"
      :errors="shiftStore.validationErrors"
      @close="forceCloseModal.close()"
      @submit="handleForceCloseSubmit"
    />

    <CashierShiftDetailModal
      :is-open="detailModal.isOpen.value"
      :shift="detailModal.data.value"
      @close="detailModal.close()"
    />

    <ConfirmModal
      :is-open="confirmModal.isOpen.value"
      :title="confirmTitle"
      :message="confirmMessage"
      confirm-text="Yes, Delete"
      theme="danger"
      :is-loading="shiftStore.isLoading"
      @close="confirmModal.close()"
      @confirm="executeConfirmAction"
    />

    <SuccessModal
      :is-open="successModal.isOpen.value"
      :title="successModal.data.value?.title || ''"
      :message="successModal.data.value?.message || ''"
      @close="successModal.close()"
    />

  </div>
</template>