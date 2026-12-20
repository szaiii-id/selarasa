<script setup lang="ts">
import { computed } from 'vue';
import type { Unit, UnitConversion } from '../types/unit';
import { summarizeConversion } from '../composables/useConversionChain';
import ConversionChainSummary from './ConversionChainSummary.vue';

const props = withDefaults(
  defineProps<{
    conversions: UnitConversion[];
    units: Unit[];
    /** Seluruh konversi yang relevan untuk membangun rantai (termasuk aturan global). */
    pool: UnitConversion[];
    baseUnitId?: number | null;
    isLoading: boolean;
    errorMessage: string | null;
    emptyTitle?: string;
    emptyHint?: string;
  }>(),
  {
    baseUnitId: null,
    emptyTitle: 'Belum ada konversi',
    emptyHint: 'Tambahkan konversi agar satuan lain bisa dipakai untuk bahan ini.',
  }
);

defineEmits<{
  (e: 'edit', conversion: UnitConversion): void;
  (e: 'delete', conversion: UnitConversion): void;
  (e: 'retry'): void;
}>();

const unitById = computed(() => new Map(props.units.map((unit) => [unit.id, unit])));

const codeOf = (unitId: number): string => unitById.value.get(unitId)?.code ?? `#${unitId}`;

const summaryFor = (conversion: UnitConversion) =>
  summarizeConversion(conversion, props.units, props.pool, props.baseUnitId);
</script>

<template>
  <!-- LOADING -->
  <div v-if="isLoading && conversions.length === 0" class="p-12 text-center">
    <div class="inline-block w-8 h-8 rounded-full border-2 border-primary border-t-transparent animate-spin"></div>
    <p class="text-xs text-text-secondary mt-3">Memuat konversi...</p>
  </div>

  <!-- ERROR -->
  <div v-else-if="errorMessage" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-error/10 text-error mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
    </div>
    <p class="text-sm font-semibold text-error">{{ errorMessage }}</p>
    <button
      type="button"
      class="mt-4 px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold hover:opacity-90 transition outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
      @click="$emit('retry')"
    >
      Coba Lagi
    </button>
  </div>

  <!-- EMPTY -->
  <div v-else-if="conversions.length === 0" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-primary/10 text-primary mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
      </svg>
    </div>
    <p class="text-sm font-bold">{{ emptyTitle }}</p>
    <p class="text-xs text-text-secondary mt-1">{{ emptyHint }}</p>
  </div>

  <template v-else>
    <!-- ========================================== -->
    <!-- DESKTOP TABLE                              -->
    <!-- ========================================== -->
    <div class="hidden md:block overflow-x-auto">
      <table class="w-full text-sm">
        <caption class="sr-only">Daftar konversi satuan</caption>
        <thead>
          <tr class="bg-white/40 text-text-secondary text-[10px] uppercase tracking-widest">
            <th scope="col" class="text-left px-6 py-4 font-bold">Dari</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Ke</th>
            <th scope="col" class="text-right px-6 py-4 font-bold">Pengali</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Ringkasan Rantai</th>
            <th scope="col" class="text-center px-6 py-4 font-bold">Status</th>
            <th scope="col" class="text-right px-6 py-4 font-bold w-44">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-white/60">
          <tr v-for="conversion in conversions" :key="conversion.id" class="hover:bg-white/40 transition align-top">
            <td class="px-6 py-4">
              <span class="font-mono font-bold text-sm">{{ codeOf(conversion.from_unit_id) }}</span>
            </td>
            <td class="px-6 py-4">
              <span class="font-mono font-bold text-sm">{{ codeOf(conversion.to_unit_id) }}</span>
            </td>
            <td class="px-6 py-4 text-right font-mono text-xs whitespace-nowrap">
              × {{ Number(conversion.multiplier).toLocaleString('id-ID', { maximumFractionDigits: 4 }) }}
            </td>
            <td class="px-6 py-4">
              <ConversionChainSummary :summary="summaryFor(conversion)" />
            </td>
            <td class="px-6 py-4 text-center">
              <span
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-semibold"
                :class="conversion.is_active ? 'bg-success/10 text-success' : 'bg-gray-200/70 text-text-secondary'"
              >
                <span
                  class="w-1.5 h-1.5 rounded-full"
                  :class="conversion.is_active ? 'bg-success' : 'bg-text-secondary'"
                  aria-hidden="true"
                ></span>
                {{ conversion.is_active ? 'Aktif' : 'Nonaktif' }}
              </span>
            </td>
            <td class="px-6 py-4">
              <div class="flex items-center justify-end gap-1.5">
                <button
                  type="button"
                  class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                  @click="$emit('edit', conversion)"
                >
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                  </svg>
                  Edit
                </button>
                <button
                  type="button"
                  class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-error/10 hover:text-error transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                  @click="$emit('delete', conversion)"
                >
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                  </svg>
                  Hapus
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- ========================================== -->
    <!-- MOBILE CARDS                               -->
    <!-- ========================================== -->
    <ul class="md:hidden divide-y divide-white/60">
      <li v-for="conversion in conversions" :key="conversion.id" class="p-4 space-y-3">
        <div class="flex items-center justify-between gap-3">
          <p class="font-mono text-xs font-bold">
            {{ codeOf(conversion.from_unit_id) }}
            <span class="text-text-secondary font-sans font-medium">→</span>
            {{ codeOf(conversion.to_unit_id) }}
          </p>
          <span
            class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-semibold"
            :class="conversion.is_active ? 'bg-success/10 text-success' : 'bg-gray-200/70 text-text-secondary'"
          >
            {{ conversion.is_active ? 'Aktif' : 'Nonaktif' }}
          </span>
        </div>

        <ConversionChainSummary :summary="summaryFor(conversion)" compact />

        <div class="flex items-center justify-between gap-3">
          <span class="font-mono text-xs text-text-secondary">
            × {{ Number(conversion.multiplier).toLocaleString('id-ID', { maximumFractionDigits: 4 }) }}
          </span>
          <div class="flex items-center gap-1.5">
            <button
              type="button"
              class="px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="$emit('edit', conversion)"
            >
              Edit
            </button>
            <button
              type="button"
              class="px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-error/10 hover:text-error transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="$emit('delete', conversion)"
            >
              Hapus
            </button>
          </div>
        </div>
      </li>
    </ul>
  </template>
</template>
