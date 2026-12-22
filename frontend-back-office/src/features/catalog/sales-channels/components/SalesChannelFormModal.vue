<script setup lang="ts">
import { reactive, watch } from 'vue';
import type {
  SalesChannel,
  SalesChannelPayload,
  SalesChannelType,
  SalesChannelUpdatePayload,
} from '../types/salesChannel';

const props = defineProps<{
  open: boolean;
  channel: SalesChannel | null;
  saving: boolean;
  validationErrors: Record<string, string[]>;
  errorMessage: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: SalesChannelPayload | SalesChannelUpdatePayload): void;
}>();

const form = reactive({
  code: '',
  name: '',
  channel_type: 'direct' as SalesChannelType,
  sort_order: 0,
  is_active: true,
});

const localError = reactive({ code: '', name: '' });

watch(
  () => [props.open, props.channel],
  () => {
    if (!props.open) return;

    form.code = props.channel?.code ?? '';
    form.name = props.channel?.name ?? '';
    form.channel_type = props.channel?.channel_type ?? 'direct';
    form.sort_order = props.channel?.sort_order ?? 0;
    form.is_active = props.channel?.is_active ?? true;
    localError.code = '';
    localError.name = '';
  },
  { immediate: true },
);

const submit = (): void => {
  localError.code = form.code.trim() === '' ? 'Code is required.' : '';
  localError.name = form.name.trim() === '' ? 'Name is required.' : '';

  if (localError.code !== '' || localError.name !== '') return;

  if (props.channel) {
    const payload: SalesChannelUpdatePayload = {
      name: form.name.trim(),
      sort_order: form.sort_order,
      is_active: form.is_active,
      expected_version: props.channel.version,
    };
    emit('submit', payload);

    return;
  }

  emit('submit', {
    code: form.code.trim(),
    name: form.name.trim(),
    channel_type: form.channel_type,
    sort_order: form.sort_order,
    is_active: form.is_active,
  });
};
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4" @click.self="emit('close')">
    <div class="w-full max-w-lg rounded-2xl bg-surface p-6 shadow-xl" role="dialog" aria-modal="true" aria-labelledby="channel-form-title">
      <h2 id="channel-form-title" class="text-lg font-bold">
        {{ channel ? 'Edit sales channel' : 'New sales channel' }}
      </h2>
      <p class="text-xs text-text-secondary mt-1">
        {{ channel ? 'The code and type are permanent identifiers.' : 'The code is permanent and can never be reused.' }}
      </p>

      <p
        v-if="errorMessage"
        role="alert"
        class="mt-3 rounded-xl border border-error/30 bg-error/5 p-3 text-[11px] text-error"
      >
        {{ errorMessage }}
      </p>

      <form class="mt-5 space-y-4" @submit.prevent="submit">
        <div>
          <label for="channel-code" class="text-xs font-semibold">Code</label>
          <input
            id="channel-code"
            v-model="form.code"
            type="text"
            :disabled="channel !== null"
            placeholder="gofood"
            class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm disabled:opacity-60"
          />
          <p v-if="localError.code || validationErrors.code" class="text-[11px] text-error mt-1">
            {{ localError.code || validationErrors.code?.[0] }}
          </p>
        </div>

        <div>
          <label for="channel-name" class="text-xs font-semibold">Name</label>
          <input
            id="channel-name"
            v-model="form.name"
            type="text"
            placeholder="GoFood"
            class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm"
          />
          <p v-if="localError.name || validationErrors.name" class="text-[11px] text-error mt-1">
            {{ localError.name || validationErrors.name?.[0] }}
          </p>
        </div>

        <div class="grid grid-cols-2 gap-4">
          <div>
            <label for="channel-type" class="text-xs font-semibold">Type</label>
            <select
              id="channel-type"
              v-model="form.channel_type"
              :disabled="channel !== null"
              class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm disabled:opacity-60"
            >
              <option value="direct">Direct</option>
              <option value="aggregator">Aggregator</option>
            </select>
            <p v-if="validationErrors.channel_type" class="text-[11px] text-error mt-1">
              {{ validationErrors.channel_type[0] }}
            </p>
          </div>

          <div>
            <label for="channel-sort" class="text-xs font-semibold">Sort order</label>
            <input
              id="channel-sort"
              v-model.number="form.sort_order"
              type="number"
              min="0"
              class="mt-1 w-full rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-sm"
            />
            <p v-if="validationErrors.sort_order" class="text-[11px] text-error mt-1">
              {{ validationErrors.sort_order[0] }}
            </p>
          </div>
        </div>

        <label class="flex items-center gap-2 text-xs font-semibold">
          <input v-model="form.is_active" type="checkbox" class="rounded border-custom-border" />
          Master channel active
        </label>
        <p v-if="validationErrors.is_active" class="text-[11px] text-error">
          {{ validationErrors.is_active[0] }}
        </p>

        <div class="flex justify-end gap-2 pt-2">
          <button
            type="button"
            class="px-4 py-2 rounded-xl border border-custom-border text-xs font-semibold hover:bg-white/60"
            @click="emit('close')"
          >
            Cancel
          </button>
          <button
            type="submit"
            :disabled="saving"
            class="px-4 py-2 rounded-xl bg-primary text-surface text-xs font-semibold disabled:opacity-50"
          >
            {{ saving ? 'Saving...' : 'Save' }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>
