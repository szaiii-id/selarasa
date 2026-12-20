<script setup lang="ts">
import type { RecipeSummaryCounts, RecipeSummaryKey } from '../types/recipe';

const props = defineProps<{
  counts: RecipeSummaryCounts;
  isLoading: boolean;
  errorMessage: string | null;
  /** Summary keys currently applied as filters. */
  activeKeys: RecipeSummaryKey[];
}>();

const emit = defineEmits<{
  (e: 'filter', key: RecipeSummaryKey): void;
  (e: 'retry'): void;
}>();

interface SummaryCard {
  key: RecipeSummaryKey;
  label: string;
  caption: string;
  iconPath: string;
  tone: 'neutral' | 'warning' | 'error';
}

const cards: SummaryCard[] = [
  {
    key: 'missing_recipe',
    label: 'Belum punya resep',
    caption: 'Varian tanpa satu baris resep',
    iconPath: 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
    tone: 'neutral',
  },
  {
    key: 'incomplete_hpp',
    label: 'HPP belum lengkap',
    caption: 'Ada bahan yang belum punya HPP',
    iconPath: 'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
    tone: 'warning',
  },
  {
    key: 'over_target',
    label: 'Melebihi target',
    caption: 'Food cost di atas target outlet',
    iconPath: 'M13 17h8m0 0V9m0 8l-8-8-4 4-6-6',
    tone: 'warning',
  },
  {
    key: 'negative_margin',
    label: 'Margin negatif',
    caption: 'HPP melebihi harga jual',
    iconPath: 'M13 17h8m0 0V9m0 8l-8-8-4 4-6-6M3 3v18',
    tone: 'error',
  },
];

const iconToneClasses: Record<SummaryCard['tone'], string> = {
  neutral: 'bg-text-secondary/10 text-text-secondary',
  warning: 'bg-warning/10 text-warning',
  error: 'bg-error/10 text-error',
};

const countLabel = (key: RecipeSummaryKey): string => {
  const count = props.counts[key];
  if (count === null) return '–';
  return new Intl.NumberFormat('id-ID').format(count);
};

const accessibleName = (card: SummaryCard): string => {
  const count = props.counts[card.key];
  const suffix = props.activeKeys.includes(card.key)
    ? 'Hapus filter.'
    : 'Terapkan sebagai filter.';
  return `${card.label}: ${count === null ? 'jumlah belum tersedia' : `${count} varian`}. ${suffix}`;
};

const isActive = (key: RecipeSummaryKey): boolean => props.activeKeys.includes(key);
</script>

<template>
  <section aria-labelledby="recipe-summary-heading" :aria-busy="isLoading">
    <h2 id="recipe-summary-heading" class="sr-only">Ringkasan kondisi resep</h2>

    <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
      <button
        v-for="card in cards"
        :key="card.key"
        type="button"
        :aria-pressed="isActive(card.key)"
        :aria-label="accessibleName(card)"
        @click="emit('filter', card.key)"
        class="group text-left rounded-2xl backdrop-blur-xl border p-4 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        :class="
          isActive(card.key)
            ? 'bg-surface border-primary/40 ring-2 ring-primary/20'
            : 'bg-surface/40 border-white/60 hover:border-primary/30 hover:bg-surface/70'
        "
      >
        <div class="flex items-start justify-between gap-2">
          <span class="w-8 h-8 rounded-xl flex items-center justify-center shrink-0" :class="iconToneClasses[card.tone]">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" :d="card.iconPath" />
            </svg>
          </span>
          <span class="text-2xl font-extrabold tabular-nums leading-none" :class="card.tone === 'error' && counts[card.key] ? 'text-error' : ''">
            {{ countLabel(card.key) }}
          </span>
        </div>

        <p class="text-xs font-bold mt-3">{{ card.label }}</p>
        <p class="text-[10px] text-text-secondary mt-0.5 leading-snug">{{ card.caption }}</p>
      </button>
    </div>

    <div v-if="errorMessage" role="alert" class="mt-2 flex items-center gap-2 text-[11px] text-error">
      <span>{{ errorMessage }}</span>
      <button
        type="button"
        @click="emit('retry')"
        class="font-bold underline underline-offset-2 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/40"
      >
        Coba lagi
      </button>
    </div>
  </section>
</template>
