<script setup lang="ts">
import type { Unit, UnitDimension } from '../types/unit';
import { UNIT_DIMENSION_OPTIONS } from '../types/unit';

defineProps<{
  units: Unit[];
  isLoading: boolean;
  errorMessage: string | null;
}>();

defineEmits<{
  (e: 'edit', unit: Unit): void;
  (e: 'delete', unit: Unit): void;
  (e: 'retry'): void;
}>();

const dimensionLabel = (dimension: UnitDimension): string =>
  UNIT_DIMENSION_OPTIONS.find((option) => option.value === dimension)?.label ?? dimension;

const dimensionClass = (dimension: UnitDimension): string => {
  switch (dimension) {
    case 'mass':
      return 'bg-info/10 text-info border-info/20';
    case 'volume':
      return 'bg-success/10 text-success border-success/20';
    case 'count':
      return 'bg-warning/10 text-warning border-warning/20';
    case 'packaging':
    default:
      return 'bg-primary/10 text-primary border-primary/20';
  }
};
</script>

<template>
  <!-- LOADING -->
  <div v-if="isLoading && units.length === 0" class="p-12 text-center">
    <div class="inline-block w-8 h-8 rounded-full border-2 border-primary border-t-transparent animate-spin"></div>
    <p class="text-xs text-text-secondary mt-3">Memuat satuan...</p>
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
  <div v-else-if="units.length === 0" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-primary/10 text-primary mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M3 6l3 1m0 0l-3 9a5 5 0 006 0l-3-9m9 0l-3-9m3 9l3 9a5 5 0 006 0l-3-9m-6-1V4m0 2h4m-4 0H7" />
      </svg>
    </div>
    <p class="text-sm font-bold">Tidak ada satuan</p>
    <p class="text-xs text-text-secondary mt-1">Ubah filter pencarian atau tambahkan satuan baru.</p>
  </div>

  <template v-else>
    <!-- ========================================== -->
    <!-- DESKTOP TABLE                              -->
    <!-- ========================================== -->
    <div class="hidden md:block overflow-x-auto">
      <table class="w-full text-sm">
        <caption class="sr-only">Daftar satuan global</caption>
        <thead>
          <tr class="bg-white/40 text-text-secondary text-[10px] uppercase tracking-widest">
            <th scope="col" class="text-left px-6 py-4 font-bold">Kode</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Nama</th>
            <th scope="col" class="text-left px-6 py-4 font-bold">Dimensi</th>
            <th scope="col" class="text-center px-6 py-4 font-bold">Status</th>
            <th scope="col" class="text-right px-6 py-4 font-bold w-44">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-white/60">
          <tr v-for="unit in units" :key="unit.id" class="hover:bg-white/40 transition">
            <td class="px-6 py-4">
              <span class="font-mono font-bold text-sm">{{ unit.code }}</span>
            </td>
            <td class="px-6 py-4 font-medium">{{ unit.name }}</td>
            <td class="px-6 py-4">
              <span
                class="inline-block px-2.5 py-1 rounded-lg border text-[11px] font-semibold"
                :class="dimensionClass(unit.dimension)"
              >
                {{ dimensionLabel(unit.dimension) }}
              </span>
            </td>
            <td class="px-6 py-4 text-center">
              <span
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-semibold"
                :class="unit.is_active ? 'bg-success/10 text-success' : 'bg-gray-200/70 text-text-secondary'"
              >
                <span
                  class="w-1.5 h-1.5 rounded-full"
                  :class="unit.is_active ? 'bg-success' : 'bg-text-secondary'"
                  aria-hidden="true"
                ></span>
                {{ unit.is_active ? 'Aktif' : 'Nonaktif' }}
              </span>
            </td>
            <td class="px-6 py-4">
              <div class="flex items-center justify-end gap-1.5">
                <button
                  type="button"
                  class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                  @click="$emit('edit', unit)"
                >
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                  </svg>
                  Edit
                </button>
                <button
                  type="button"
                  class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-error/10 hover:text-error transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                  @click="$emit('delete', unit)"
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
      <li v-for="unit in units" :key="unit.id" class="p-4 space-y-3">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="font-mono font-bold text-sm">{{ unit.code }}</p>
            <p class="text-xs text-text-secondary truncate">{{ unit.name }}</p>
          </div>
          <span
            class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-semibold"
            :class="unit.is_active ? 'bg-success/10 text-success' : 'bg-gray-200/70 text-text-secondary'"
          >
            {{ unit.is_active ? 'Aktif' : 'Nonaktif' }}
          </span>
        </div>
        <div class="flex items-center justify-between gap-3">
          <span
            class="inline-block px-2.5 py-1 rounded-lg border text-[11px] font-semibold"
            :class="dimensionClass(unit.dimension)"
          >
            {{ dimensionLabel(unit.dimension) }}
          </span>
          <div class="flex items-center gap-1.5">
            <button
              type="button"
              class="px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="$emit('edit', unit)"
            >
              Edit
            </button>
            <button
              type="button"
              class="px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-error/10 hover:text-error transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="$emit('delete', unit)"
            >
              Hapus
            </button>
          </div>
        </div>
      </li>
    </ul>
  </template>
</template>
