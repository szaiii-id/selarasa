<script setup lang="ts">
import { onMounted } from 'vue';
import { useSelfOrderStore } from '../stores/selfOrderStore';
import type { GeneratedQr, SelfOrderQrTable } from '../types/selfOrder';

const props = defineProps<{
  canEdit: boolean;
  outletInactive: boolean;
}>();

const emit = defineEmits<{
  'qr-issued': [payload: { tableLabel: string; qr: GeneratedQr }];
}>();

const store = useSelfOrderStore();

const editable = (): boolean => props.canEdit && !props.outletInactive;

const statusLabel = (status: SelfOrderQrTable['qr_status']): string => {
  if (status === 'active') return 'QR Aktif';
  if (status === 'revoked') return 'QR Nonaktif';
  return 'Belum Ada QR';
};

const statusTone = (status: SelfOrderQrTable['qr_status']): string => {
  if (status === 'active') return 'border-success/30 bg-success/10 text-success';
  if (status === 'revoked') return 'border-error/30 bg-error/10 text-error';
  return 'border-custom-border bg-background text-text-secondary';
};

const formatDate = (value: string | null): string => {
  if (!value) return '—';
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString('id-ID');
};

const generate = async (table: SelfOrderQrTable): Promise<void> => {
  if (!editable() || store.actingTableId !== null) return;
  const qr = await store.generateQr(table.table_id);
  if (qr !== null) {
    emit('qr-issued', {
      tableLabel: `${table.code} — ${table.name}`,
      qr,
    });
  }
};

const revoke = async (table: SelfOrderQrTable): Promise<void> => {
  if (!editable() || store.actingTableId !== null) return;
  await store.revokeQr(table.table_id);
};

onMounted(() => {
  store.clearFeedback();
  void store.loadTables();
});
</script>

<template>
  <section class="space-y-4" aria-labelledby="self-order-tables-title" data-testid="self-order-tables-tab">
    <div class="flex flex-wrap items-start justify-between gap-3 rounded-3xl border border-custom-border bg-surface p-5 shadow-sm">
      <div>
        <h2 id="self-order-tables-title" class="text-base font-black text-text-primary">Meja &amp; QR</h2>
        <p class="mt-1 text-xs text-text-secondary">
          Generate QR sekali tampil untuk tiap meja, cetak, atau nonaktifkan bila QR disalahgunakan.
          Regenerate otomatis mencabut QR lama.
        </p>
      </div>
      <span
        v-if="!canEdit || outletInactive"
        class="rounded-full border border-custom-border bg-background px-3 py-1 text-[10px] font-bold uppercase text-text-secondary"
      >
        Mode baca saja
      </span>
    </div>

    <p
      v-if="store.errorMessage"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
      data-testid="self-order-tables-error"
    >
      {{ store.errorMessage }}
    </p>
    <p
      v-if="store.notice"
      role="status"
      class="rounded-2xl border border-success/30 bg-success/10 p-3 text-xs font-semibold text-success"
      data-testid="self-order-tables-notice"
    >
      {{ store.notice }}
    </p>

    <div
      v-if="store.loadingTables && store.tables.length === 0"
      class="rounded-3xl border border-custom-border bg-surface p-8 text-center text-sm text-text-secondary"
    >
      Memuat daftar meja...
    </div>

    <div
      v-else-if="store.tables.length === 0"
      class="rounded-3xl border border-dashed border-custom-border bg-surface p-8 text-center text-sm text-text-secondary"
      data-testid="self-order-tables-empty"
    >
      Belum ada meja di outlet ini. Tambahkan meja di Dining Master terlebih dahulu.
    </div>

    <div v-else class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
      <article
        v-for="table in store.tables"
        :key="table.table_id"
        class="flex flex-col gap-3 rounded-3xl border border-custom-border bg-surface p-4 shadow-sm"
        :data-testid="`self-order-table-${table.table_id}`"
      >
        <div class="flex items-start justify-between gap-2">
          <div>
            <p class="text-base font-black text-text-primary">{{ table.name }}</p>
            <p class="text-xs font-semibold text-text-secondary">{{ table.code }}</p>
          </div>
          <span
            class="rounded-full border px-2.5 py-1 text-[10px] font-bold uppercase"
            :class="statusTone(table.qr_status)"
            :data-testid="`self-order-qr-status-${table.table_id}`"
          >
            {{ statusLabel(table.qr_status) }}
          </span>
        </div>

        <p
          v-if="!table.is_active"
          class="rounded-xl border border-warning/30 bg-warning/10 p-2 text-[11px] font-semibold text-warning"
        >
          Meja nonaktif — QR tidak dapat dipakai.
        </p>

        <dl class="grid grid-cols-2 gap-2 text-[11px] text-text-secondary">
          <div>
            <dt class="font-semibold">Dibuat</dt>
            <dd>{{ formatDate(table.issued_at) }}</dd>
          </div>
          <div>
            <dt class="font-semibold">Terakhir dipindai</dt>
            <dd>{{ formatDate(table.last_scanned_at) }}</dd>
          </div>
        </dl>

        <div v-if="table.qr_status === 'revoked'" class="text-[11px] text-text-secondary">
          Dicabut: {{ formatDate(table.revoked_at) }}
        </div>

        <div v-if="editable()" class="mt-auto flex flex-wrap items-center gap-2 border-t border-custom-border pt-3">
          <button
            type="button"
            class="rounded-xl bg-primary px-3 py-2 text-xs font-bold text-surface disabled:opacity-50"
            :disabled="!table.is_active || store.actingTableId !== null"
            :data-testid="`self-order-generate-qr-${table.table_id}`"
            @click="generate(table)"
          >
            {{
              store.actingTableId === table.table_id
                ? 'Memproses...'
                : table.qr_status === 'active'
                  ? 'Regenerate QR'
                  : 'Generate QR'
            }}
          </button>
          <button
            v-if="table.qr_status === 'active'"
            type="button"
            class="rounded-xl border border-error/30 bg-error/5 px-3 py-2 text-xs font-bold text-error disabled:opacity-50"
            :disabled="store.actingTableId !== null"
            :data-testid="`self-order-revoke-qr-${table.table_id}`"
            @click="revoke(table)"
          >
            Nonaktifkan QR
          </button>
        </div>
      </article>
    </div>
  </section>
</template>
