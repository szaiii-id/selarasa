<script setup lang="ts">
import { reactive } from 'vue';
import type { BackOfficeOrderFilters, OrderStatus } from '@shared/types/order';

defineProps<{ isLoading: boolean }>();

const emit = defineEmits<{
  (e: 'filter-change', filters: BackOfficeOrderFilters): void;
}>();

const form = reactive({
  search: '',
  status: '' as OrderStatus | '',
  date_from: '',
  date_to: '',
  per_page: 15,
});

const apply = (): void => {
  emit('filter-change', {
    search: form.search.trim() || undefined,
    status: form.status || undefined,
    date_from: form.date_from || undefined,
    date_to: form.date_to || undefined,
    per_page: form.per_page,
  });
};

const reset = (): void => {
  form.search = '';
  form.status = '';
  form.date_from = '';
  form.date_to = '';
  form.per_page = 15;
  apply();
};
</script>

<template>
  <form
    class="flex flex-wrap items-end gap-3 rounded-2xl border border-custom-border bg-surface/60 p-4"
    @submit.prevent="apply"
  >
    <label class="flex-1 min-w-48">
      <span class="text-[11px] font-semibold text-text-secondary">Cari</span>
      <input
        v-model="form.search"
        type="search"
        placeholder="Nomor order atau referensi"
        class="mt-1 w-full rounded-xl border border-custom-border bg-background px-3 py-2 text-xs outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
      />
    </label>

    <label>
      <span class="text-[11px] font-semibold text-text-secondary">Status</span>
      <select
        v-model="form.status"
        class="mt-1 rounded-xl border border-custom-border bg-background px-3 py-2 text-xs"
      >
        <option value="">Semua</option>
        <option value="completed">Selesai</option>
        <option value="voided">Dibatalkan</option>
      </select>
    </label>

    <label>
      <span class="text-[11px] font-semibold text-text-secondary">Dari tanggal</span>
      <input
        v-model="form.date_from"
        type="date"
        class="mt-1 rounded-xl border border-custom-border bg-background px-3 py-2 text-xs"
      />
    </label>

    <label>
      <span class="text-[11px] font-semibold text-text-secondary">Sampai tanggal</span>
      <input
        v-model="form.date_to"
        type="date"
        class="mt-1 rounded-xl border border-custom-border bg-background px-3 py-2 text-xs"
      />
    </label>

    <label>
      <span class="text-[11px] font-semibold text-text-secondary">Per halaman</span>
      <select
        v-model.number="form.per_page"
        class="mt-1 rounded-xl border border-custom-border bg-background px-3 py-2 text-xs"
      >
        <option :value="10">10</option>
        <option :value="15">15</option>
        <option :value="25">25</option>
        <option :value="50">50</option>
      </select>
    </label>

    <div class="flex gap-2">
      <button
        type="submit"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
        :disabled="isLoading"
      >
        Terapkan
      </button>
      <button
        type="button"
        class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
        @click="reset"
      >
        Atur ulang
      </button>
    </div>
  </form>
</template>
