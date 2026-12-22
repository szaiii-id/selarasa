<script setup lang="ts">
import { reactive, watch } from 'vue';
import type {
  OutletSalesChannel,
  OutletSalesChannelPayload,
  SalesChannel,
} from '../types/salesChannel';

const props = defineProps<{
  channel: SalesChannel;
  setting: OutletSalesChannel | null;
  canManage: boolean;
  saving: boolean;
  notFound: boolean;
  validationErrors: Record<string, string[]>;
  errorMessage: string | null;
}>();

const emit = defineEmits<{
  (e: 'save', payload: OutletSalesChannelPayload): void;
}>();

const form = reactive({
  is_active: true,
  commission_percent: '0.00',
  tax_rate_percent: '0.00',
  service_charge_rate_percent: '0.00',
  tax_inclusive: false,
  service_charge_taxable: true,
});

watch(
  () => [props.channel.id, props.setting],
  () => {
    // A channel without a row starts open when it is the default one: the
    // backend refuses to deactivate the default channel's configuration.
    form.is_active = props.setting?.is_active ?? props.channel.is_default;
    form.commission_percent = props.setting?.commission_percent ?? '0.00';
    form.tax_rate_percent = props.setting?.tax_rate_percent ?? '0.00';
    form.service_charge_rate_percent = props.setting?.service_charge_rate_percent ?? '0.00';
    form.tax_inclusive = props.setting?.tax_inclusive ?? false;
    form.service_charge_taxable = props.setting?.service_charge_taxable ?? true;
  },
  { immediate: true },
);

const submit = (): void => {
  emit('save', {
    is_active: form.is_active,
    commission_percent: form.commission_percent,
    tax_rate_percent: form.tax_rate_percent,
    service_charge_rate_percent: form.service_charge_rate_percent,
    tax_inclusive: form.tax_inclusive,
    service_charge_taxable: form.service_charge_taxable,
    expected_version: props.setting?.version ?? 0,
  });
};
</script>

<template>
  <section class="rounded-2xl bg-surface p-5 shadow-sm" aria-labelledby="outlet-setting-title">
    <div class="flex items-start justify-between gap-3">
      <div>
        <h2 id="outlet-setting-title" class="text-sm font-bold">Outlet configuration</h2>
        <p class="text-[11px] text-text-secondary">{{ channel.name }} ({{ channel.code }})</p>
      </div>
      <span class="text-[10px] font-mono text-text-secondary">
        v{{ setting?.version ?? 0 }}
      </span>
    </div>

    <p v-if="!canManage" class="mt-3 rounded-xl bg-black/5 p-3 text-[11px] text-text-secondary">
      Only an admin can change the channel rates and flags.
    </p>

    <p v-if="notFound" class="mt-3 rounded-xl bg-warning/10 p-3 text-[11px] text-warning">
      This outlet has no configuration yet. Saving creates it from version 0.
    </p>

    <p
      v-if="errorMessage"
      role="alert"
      class="mt-3 rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] text-error"
    >
      {{ errorMessage }}
    </p>

    <form class="mt-4 space-y-3" @submit.prevent="submit">
      <label class="flex items-center gap-2 text-xs font-semibold">
        <input
          v-model="form.is_active"
          type="checkbox"
          :disabled="!canManage"
          class="rounded border-custom-border"
        />
        Channel open at this outlet
      </label>

      <div class="grid grid-cols-2 gap-3">
        <div>
          <label for="commission" class="text-[11px] font-semibold">Commission %</label>
          <input
            id="commission"
            v-model="form.commission_percent"
            type="text"
            inputmode="decimal"
            :disabled="!canManage"
            class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm disabled:opacity-60"
          />
          <p v-if="validationErrors.commission_percent" class="text-[11px] text-error mt-1">
            {{ validationErrors.commission_percent[0] }}
          </p>
        </div>
        <div>
          <label for="tax-rate" class="text-[11px] font-semibold">Tax %</label>
          <input
            id="tax-rate"
            v-model="form.tax_rate_percent"
            type="text"
            inputmode="decimal"
            :disabled="!canManage"
            class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm disabled:opacity-60"
          />
          <p v-if="validationErrors.tax_rate_percent" class="text-[11px] text-error mt-1">
            {{ validationErrors.tax_rate_percent[0] }}
          </p>
        </div>
      </div>

      <div>
        <label for="service-charge" class="text-[11px] font-semibold">Service charge %</label>
        <input
          id="service-charge"
          v-model="form.service_charge_rate_percent"
          type="text"
          inputmode="decimal"
          :disabled="!canManage"
          class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm disabled:opacity-60"
        />
        <p v-if="validationErrors.service_charge_rate_percent" class="text-[11px] text-error mt-1">
          {{ validationErrors.service_charge_rate_percent[0] }}
        </p>
      </div>

      <label class="flex items-center gap-2 text-xs font-semibold">
        <input
          v-model="form.tax_inclusive"
          type="checkbox"
          :disabled="!canManage"
          class="rounded border-custom-border"
        />
        Prices already include tax
      </label>

      <label class="flex items-center gap-2 text-xs font-semibold">
        <input
          v-model="form.service_charge_taxable"
          type="checkbox"
          :disabled="!canManage"
          class="rounded border-custom-border"
        />
        Service charge is taxable
      </label>

      <button
        v-if="canManage"
        type="submit"
        :disabled="saving"
        class="w-full rounded-xl bg-primary px-4 py-2 text-xs font-semibold text-surface disabled:opacity-50"
      >
        {{ saving ? 'Saving...' : 'Save outlet configuration' }}
      </button>
    </form>
  </section>
</template>
