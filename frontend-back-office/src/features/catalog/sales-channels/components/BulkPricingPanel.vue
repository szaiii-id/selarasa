<script setup lang="ts">
import type { BulkPricingPayload, BulkPricingPreview } from '../types/salesChannel';

defineProps<{
  draft: BulkPricingPayload;
  preview: BulkPricingPreview | null;
  isSimulating: boolean;
  isExecuting: boolean;
  errorMessage: string | null;
}>();

const emit = defineEmits<{
  (e: 'update-draft', patch: Partial<BulkPricingPayload>): void;
  (e: 'simulate'): void;
  (e: 'execute'): void;
}>();

const previewLimit = 8;

const scopeLabel = (scope: string): string =>
  ({ variants: 'Variants', modifier_options: 'Modifier options', all: 'Variants + modifier options' })[scope] ??
  scope;
</script>

<template>
  <section class="rounded-2xl bg-surface p-5 shadow-sm" aria-labelledby="bulk-title">
    <h2 id="bulk-title" class="text-sm font-bold">Bulk copy &amp; markup</h2>
    <p class="text-[11px] text-text-secondary mt-1">
      Simulate first: the execution is audited and re-uses the same key on retry.
    </p>

    <p
      v-if="errorMessage"
      role="alert"
      class="mt-3 rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] text-error"
    >
      {{ errorMessage }}
    </p>

    <fieldset class="mt-4 grid grid-cols-2 gap-3 md:grid-cols-3" :disabled="isExecuting">
      <div>
        <label for="bulk-scope" class="text-[11px] font-semibold">Scope</label>
        <select
          id="bulk-scope"
          :value="draft.scope"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
          @change="emit('update-draft', { scope: ($event.target as HTMLSelectElement).value as BulkPricingPayload['scope'] })"
        >
          <option value="variants">Variants</option>
          <option value="modifier_options">Modifier options</option>
          <option value="all">Variants + modifier options</option>
        </select>
      </div>

      <div>
        <label for="bulk-source" class="text-[11px] font-semibold">Source</label>
        <input
          id="bulk-source"
          :value="draft.source_ref"
          type="text"
          placeholder="base or channel code"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
          @input="emit('update-draft', { source_ref: ($event.target as HTMLInputElement).value })"
        />
      </div>

      <div>
        <label for="bulk-markup-type" class="text-[11px] font-semibold">Markup</label>
        <select
          id="bulk-markup-type"
          :value="draft.markup_type"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
          @change="emit('update-draft', { markup_type: ($event.target as HTMLSelectElement).value as BulkPricingPayload['markup_type'] })"
        >
          <option value="percent">Percent</option>
          <option value="nominal">Nominal</option>
        </select>
      </div>

      <div>
        <label for="bulk-markup-value" class="text-[11px] font-semibold">Markup value</label>
        <input
          id="bulk-markup-value"
          :value="draft.markup_value"
          type="text"
          inputmode="decimal"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs tabular-nums"
          @input="emit('update-draft', { markup_value: ($event.target as HTMLInputElement).value })"
        />
      </div>

      <div>
        <label for="bulk-step" class="text-[11px] font-semibold">Rounding step</label>
        <input
          id="bulk-step"
          :value="draft.rounding_step"
          type="number"
          min="0"
          max="100000"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs tabular-nums"
          @input="emit('update-draft', { rounding_step: Number(($event.target as HTMLInputElement).value) })"
        />
      </div>

      <div class="md:col-span-3">
        <label for="bulk-reason" class="text-[11px] font-semibold">Reason (audit log)</label>
        <input
          id="bulk-reason"
          :value="draft.reason ?? ''"
          type="text"
          placeholder="Why these prices change"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
          @input="emit('update-draft', { reason: ($event.target as HTMLInputElement).value })"
        />
      </div>

      <div>
        <label for="bulk-mode" class="text-[11px] font-semibold">Rounding</label>
        <select
          id="bulk-mode"
          :value="draft.rounding_mode"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
          @change="emit('update-draft', { rounding_mode: ($event.target as HTMLSelectElement).value as BulkPricingPayload['rounding_mode'] })"
        >
          <option value="nearest">Nearest</option>
          <option value="up">Up</option>
          <option value="down">Down</option>
        </select>
      </div>
    </fieldset>

    <div class="mt-4 flex flex-wrap gap-2">
      <button
        type="button"
        class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
        :disabled="isSimulating || isExecuting"
        @click="emit('simulate')"
      >
        {{ isSimulating ? 'Simulating...' : 'Simulate' }}
      </button>
      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-semibold text-surface disabled:opacity-40"
        :disabled="preview === null || isExecuting"
        :title="preview === null ? 'Simulate first' : undefined"
        @click="emit('execute')"
      >
        {{ isExecuting ? 'Executing...' : 'Execute' }}
      </button>
    </div>

    <div v-if="preview" class="mt-5 space-y-3">
      <div class="grid grid-cols-2 gap-2 text-[11px] md:grid-cols-4">
        <div v-for="(counts, key) in preview.summary" :key="key" class="rounded-xl bg-black/5 p-3">
          <p class="font-bold uppercase tracking-wide text-text-secondary text-[10px]">
            {{ key === 'variants' ? 'Variants' : 'Modifier options' }}
          </p>
          <p class="tabular-nums mt-1">
            {{ counts.created }} created · {{ counts.updated }} updated ·
            {{ counts.unchanged }} unchanged · {{ counts.skipped }} skipped
          </p>
        </div>
      </div>

      <div class="max-h-56 overflow-y-auto rounded-xl border border-white/60">
        <table class="w-full text-left text-[11px]">
          <caption class="sr-only">Bulk pricing preview items</caption>
          <thead class="text-[10px] uppercase tracking-widest text-text-secondary">
            <tr>
              <th scope="col" class="px-3 py-2 font-bold">Type</th>
              <th scope="col" class="px-3 py-2 font-bold">Item</th>
              <th scope="col" class="px-3 py-2 font-bold">Status</th>
              <th scope="col" class="px-3 py-2 font-bold text-right">New price</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in preview.items.slice(0, previewLimit)" :key="`${item.type}-${item.item_id}`" class="border-t border-white/40">
              <td class="px-3 py-1.5">{{ item.type === 'variant' ? 'Variant' : 'Modifier' }}</td>
              <td class="px-3 py-1.5 font-mono">#{{ item.item_id }}</td>
              <td class="px-3 py-1.5">{{ item.status }}{{ item.reason ? ` (${item.reason})` : '' }}</td>
              <td class="px-3 py-1.5 text-right tabular-nums">{{ item.price ?? '—' }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <p v-if="preview.items.length > previewLimit" class="text-[10px] text-text-secondary">
        Showing {{ previewLimit }} of {{ preview.items.length }} items.
      </p>

      <p class="text-[10px] text-text-secondary">Scope: {{ scopeLabel(draft.scope) }} · Source: {{ draft.source_ref }}</p>
    </div>
  </section>
</template>
