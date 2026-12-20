<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';

const route = useRoute();
const variantId = computed(() => String(route.params.variantId ?? ''));
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <RouterLink
      to="/catalog/recipes"
      class="inline-flex items-center gap-1.5 text-xs font-semibold text-text-secondary hover:text-primary transition-colors w-fit rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
    >
      <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
      </svg>
      Kembali ke Resep &amp; HPP
    </RouterLink>

    <section class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-8 max-w-2xl">
      <div class="w-12 h-12 rounded-2xl bg-primary/10 text-primary flex items-center justify-center mb-4">
        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
          />
        </svg>
      </div>

      <h1 class="text-xl font-extrabold tracking-tight">Resep varian #{{ variantId }}</h1>
      <p class="text-sm text-text-secondary mt-1">
        Pembangun resep - komposisi bahan, HPP, dan riwayat revisi - akan tersedia di
        pembaruan berikutnya.
      </p>
    </section>
  </div>
</template>
