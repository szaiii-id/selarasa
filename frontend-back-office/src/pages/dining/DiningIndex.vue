<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { useDateFormat } from '@/shared/composables/useDateFormat';

type Tab = 'bills' | 'audit' | 'master' | 'settings';

const diningStore = useDiningStore();
const authStore = useAuthStore();
const { formatDateTime } = useDateFormat();

const activeTab = ref<Tab>('bills');

const eventType = ref('');
const forceCancelBillId = ref<number | null>(null);
const forceCancelReason = ref('');

const areaName = ref('');
const tableForm = ref({ dining_area_id: '', code: '', name: '', capacity: 4 });

const settingForm = ref({
  enforce_stock_soft_check: true,
  require_pin_for_reprint: false,
  allow_hold_without_table: true,
});

const isAdmin = (): boolean => authStore.user?.role === 'admin';

const loadTab = async (): Promise<void> => {
  if (activeTab.value === 'bills') await diningStore.loadBills();
  else if (activeTab.value === 'audit') await diningStore.loadEvents({ event_type: eventType.value || undefined });
  else if (activeTab.value === 'master') await diningStore.loadMaster();
  else {
    await diningStore.loadSettings();
    if (diningStore.setting) {
      settingForm.value = {
        enforce_stock_soft_check: diningStore.setting.enforce_stock_soft_check,
        require_pin_for_reprint: diningStore.setting.require_pin_for_reprint,
        allow_hold_without_table: diningStore.setting.allow_hold_without_table,
      };
    }
  }
};

onMounted(loadTab);
watch(activeTab, loadTab);

const submitForceCancel = async (): Promise<void> => {
  if (forceCancelBillId.value === null || forceCancelReason.value.trim().length < 5) return;

  const bill = diningStore.bills.find((row) => Number(row.id) === forceCancelBillId.value);

  if (await diningStore.forceCancel(
    forceCancelBillId.value,
    Number(bill?.version ?? 0),
    forceCancelReason.value.trim(),
  )) {
    forceCancelBillId.value = null;
    forceCancelReason.value = '';
  }
};

const createArea = async (): Promise<void> => {
  if (areaName.value.trim() === '') return;

  if (await diningStore.createArea(areaName.value.trim())) {
    areaName.value = '';
  }
};

const createTable = async (): Promise<void> => {
  if (await diningStore.createTable({
    dining_area_id: Number(tableForm.value.dining_area_id),
    code: tableForm.value.code.trim(),
    name: tableForm.value.name.trim(),
    capacity: Number(tableForm.value.capacity),
  })) {
    tableForm.value = { dining_area_id: '', code: '', name: '', capacity: 4 };
  }
};

const saveSettings = async (): Promise<void> => {
  await diningStore.updateSettings(settingForm.value);
};

const eventTypes = [
  'ITEM_VOIDED', 'BILL_CANCELLED', 'BILL_FORCE_CANCELLED', 'BILL_MERGED_OUT',
  'BILL_MERGED_IN', 'PROFORMA_PRINTED', 'PROFORMA_REPRINTED', 'ROUND_FIRED',
  'TABLE_MOVED', 'BILL_SETTLED', 'BILL_OPENED',
];
</script>

<template>
  <div class="space-y-5">
    <header>
      <h1 class="text-2xl font-black tracking-tight">Meja &amp; Tagihan Terbuka</h1>
      <p class="mt-1 text-xs text-text-secondary">Monitoring open bill, audit pembatalan/reprint, master meja, dan pengaturan.</p>
    </header>

    <nav class="flex flex-wrap gap-2">
      <button
        v-for="tab in ([['bills', 'Tagihan Aktif'], ['audit', 'Audit Pembatalan & Reprint'], ['master', 'Master Area & Meja'], ['settings', 'Pengaturan Open Bill']] as Array<[Tab, string]>)"
        :key="tab[0]"
        type="button"
        :data-tab="tab[0]"
        class="rounded-xl border px-4 py-2 text-xs font-semibold transition"
        :class="activeTab === tab[0] ? 'border-primary bg-primary/10 text-primary' : 'border-custom-border text-text-secondary hover:bg-white/60'"
        @click="activeTab = tab[0]"
      >
        {{ tab[1] }}
      </button>
    </nav>

    <p v-if="diningStore.errorMessage" class="rounded-2xl border border-error/30 bg-error/5 p-4 text-sm font-semibold text-error">
      {{ diningStore.errorMessage }}
    </p>

    <p v-if="diningStore.isLoading" class="py-8 text-center text-sm text-text-secondary">Memuat data...</p>

    <!-- ========================================== -->
    <!-- ACTIVE BILLS                                -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'bills'">
      <div class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
        <table class="w-full min-w-[800px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Bill</th>
              <th class="px-4 py-2">Meja</th>
              <th class="px-4 py-2">Tamu</th>
              <th class="px-4 py-2">Status</th>
              <th class="px-4 py-2">Dibuka</th>
              <th class="px-4 py-2 text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="bill in diningStore.bills" :key="String(bill.id)" class="border-b border-custom-border/40 last:border-0">
              <td class="px-4 py-2 font-semibold">{{ bill.bill_number }}</td>
              <td class="px-4 py-2">{{ (bill.dining_table as { name?: string } | null)?.name ?? 'Hold' }}</td>
              <td class="px-4 py-2">{{ bill.guest_label ?? '-' }}</td>
              <td class="px-4 py-2 uppercase">{{ bill.status }}</td>
              <td class="px-4 py-2">{{ formatDateTime(String(bill.opened_at)) }}</td>
              <td class="px-4 py-2 text-right">
                <button type="button" class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error" @click="forceCancelBillId = Number(bill.id)">
                  Batalkan Paksa
                </button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="diningStore.bills.length === 0" class="p-8 text-center text-xs text-text-secondary">Tidak ada tagihan terbuka.</p>
      </div>

      <div v-if="forceCancelBillId !== null" class="rounded-2xl border border-error/30 bg-error/5 p-4 space-y-2">
        <p class="text-xs font-bold text-error">Batalkan tagihan #{{ forceCancelBillId }} (meja &amp; reservasi dilepas).</p>
        <input v-model="forceCancelReason" data-testid="force-cancel-reason" placeholder="Alasan (5–255 karakter)" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
        <div class="flex gap-2">
          <button type="button" data-testid="force-cancel-confirm" class="rounded-xl bg-error px-4 py-2 text-xs font-bold text-white disabled:opacity-40" :disabled="forceCancelReason.trim().length < 5" @click="submitForceCancel">
            Konfirmasi
          </button>
          <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold" @click="forceCancelBillId = null">Batal</button>
        </div>
      </div>
    </template>

    <!-- ========================================== -->
    <!-- AUDIT                                       -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'audit'">
      <div class="flex flex-wrap items-center gap-2">
        <select v-model="eventType" data-testid="audit-event-type" class="rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" @change="loadTab">
          <option value="">Semua event</option>
          <option v-for="type in eventTypes" :key="type" :value="type">{{ type }}</option>
        </select>
        <button type="button" class="rounded-xl border border-custom-border px-3 py-2 text-xs font-semibold" @click="loadTab">Muat Ulang</button>
      </div>

      <div class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
        <table class="w-full min-w-[900px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-4 py-2">Waktu</th>
              <th class="px-4 py-2">Bill</th>
              <th class="px-4 py-2">Event</th>
              <th class="px-4 py-2">Pelaku</th>
              <th class="px-4 py-2">Approver</th>
              <th class="px-4 py-2">Alasan</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="event in diningStore.events" :key="String(event.id)" class="border-b border-custom-border/40 last:border-0">
              <td class="px-4 py-2">{{ formatDateTime(String(event.occurred_at)) }}</td>
              <td class="px-4 py-2">{{ (event.open_bill as { bill_number?: string } | null)?.bill_number ?? '-' }}</td>
              <td class="px-4 py-2 font-semibold">{{ event.event_type }}</td>
              <td class="px-4 py-2">{{ (event.actor as { name?: string } | null)?.name ?? '-' }}</td>
              <td class="px-4 py-2">{{ (event.approved_by as { name?: string } | null)?.name ?? '-' }}</td>
              <td class="px-4 py-2 text-text-secondary">{{ event.reason ?? '-' }}</td>
            </tr>
          </tbody>
        </table>
        <p v-if="diningStore.events.length === 0" class="p-8 text-center text-xs text-text-secondary">Belum ada event.</p>
      </div>
    </template>

    <!-- ========================================== -->
    <!-- MASTER                                      -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'master'">
      <div class="grid gap-4 xl:grid-cols-2">
        <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
          <h2 class="mb-3 text-sm font-bold">Area</h2>
          <div class="mb-3 flex gap-2">
            <input v-model="areaName" placeholder="Nama area" class="flex-1 rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
            <button type="button" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface" @click="createArea">Tambah</button>
          </div>
          <ul class="space-y-2 text-xs">
            <li v-for="area in diningStore.areas" :key="area.id" class="flex items-center justify-between rounded-xl bg-background/60 px-3 py-2">
              <span class="font-semibold">{{ area.name }}</span>
              <button type="button" class="text-[10px] font-semibold" :class="area.is_active ? 'text-error' : 'text-success'" @click="diningStore.updateArea(area, { is_active: !area.is_active })">
                {{ area.is_active ? 'Nonaktifkan' : 'Aktifkan' }}
              </button>
            </li>
          </ul>
        </section>

        <section class="rounded-2xl border border-white/60 bg-white/40 p-5">
          <h2 class="mb-3 text-sm font-bold">Meja</h2>
          <div class="mb-3 grid gap-2 md:grid-cols-2">
            <select v-model="tableForm.dining_area_id" class="rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs">
              <option value="">-- Area --</option>
              <option v-for="area in diningStore.areas" :key="area.id" :value="area.id">{{ area.name }}</option>
            </select>
            <input v-model="tableForm.code" placeholder="Kode (A01)" class="rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
            <input v-model="tableForm.name" placeholder="Nama meja" class="rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
            <input v-model.number="tableForm.capacity" type="number" min="1" placeholder="Kapasitas" class="rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
          </div>
          <button type="button" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface" @click="createTable">Tambah Meja</button>

          <ul class="mt-3 space-y-2 text-xs">
            <li v-for="table in diningStore.tables" :key="table.id" class="flex items-center justify-between rounded-xl bg-background/60 px-3 py-2">
              <span class="font-semibold">{{ table.code }} · {{ table.name }} ({{ table.capacity }})</span>
              <button type="button" class="text-[10px] font-semibold" :class="table.is_active ? 'text-error' : 'text-success'" @click="diningStore.updateTable(table, { is_active: !table.is_active })">
                {{ table.is_active ? 'Nonaktifkan' : 'Aktifkan' }}
              </button>
            </li>
          </ul>
        </section>
      </div>
    </template>

    <!-- ========================================== -->
    <!-- SETTINGS                                    -->
    <!-- ========================================== -->
    <template v-else-if="activeTab === 'settings' && diningStore.setting">
      <section class="max-w-xl space-y-3 rounded-2xl border border-white/60 bg-white/40 p-5">
        <h2 class="text-sm font-bold">Pengaturan Open Bill</h2>

        <label class="flex items-center gap-2 text-xs">
          <input v-model="settingForm.enforce_stock_soft_check" type="checkbox" :disabled="!isAdmin()" />
          <span class="font-semibold">Soft-check stok saat fire</span>
        </label>
        <label class="flex items-center gap-2 text-xs">
          <input v-model="settingForm.require_pin_for_reprint" type="checkbox" :disabled="!isAdmin()" />
          <span class="font-semibold">Wajib PIN supervisor saat reprint bill</span>
        </label>
        <label class="flex items-center gap-2 text-xs">
          <input v-model="settingForm.allow_hold_without_table" type="checkbox" :disabled="!isAdmin()" />
          <span class="font-semibold">Izinkan Hold Order tanpa meja</span>
        </label>

        <div class="flex items-center gap-3">
          <button type="button" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40" :disabled="!isAdmin() || diningStore.isLoading" @click="saveSettings">
            Simpan Pengaturan
          </button>
          <span v-if="!isAdmin()" class="text-[11px] text-text-secondary">Hanya admin dapat mengubah.</span>
          <span class="text-[11px] text-text-secondary">Versi: {{ diningStore.setting.version }}</span>
        </div>
      </section>
    </template>
  </div>
</template>
