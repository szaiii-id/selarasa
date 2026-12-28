<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useSelfOrderStore } from '../stores/selfOrderStore';
import type { SelfOrderSetting } from '../types/selfOrder';

const props = defineProps<{
  canEdit: boolean;
  outletInactive: boolean;
}>();

const store = useSelfOrderStore();
const saved = ref(false);

const form = ref({
  self_order_enabled: false,
  self_order_sales_channel_id: null as number | null,
  max_pending_per_table: 3,
  max_items_per_request: 30,
  request_ttl_minutes: 30,
});

const editable = computed<boolean>(() => props.canEdit && !props.outletInactive);
const effectiveChannels = computed(() => {
  const list = [...store.channels];
  const current = store.setting?.self_order_sales_channel_id ?? null;
  if (current !== null && !list.some((channel) => channel.id === current)) {
    list.unshift({
      id: current,
      code: `CH-${current}`,
      name: `Channel #${current}`,
      channel_type: 'direct',
      is_active: true,
    });
  }
  return list;
});

const syncForm = (setting: SelfOrderSetting | null): void => {
  if (!setting) return;
  form.value = {
    self_order_enabled: setting.self_order_enabled,
    self_order_sales_channel_id: setting.self_order_sales_channel_id,
    max_pending_per_table: setting.max_pending_per_table,
    max_items_per_request: setting.max_items_per_request,
    request_ttl_minutes: setting.request_ttl_minutes,
  };
};

watch(
  () => store.setting,
  (setting) => syncForm(setting),
);

const fieldError = (field: string): string | null => store.errors[field]?.[0] ?? null;

const save = async (): Promise<void> => {
  if (!editable.value || store.savingSettings || !store.setting) return;
  saved.value = false;
  const ok = await store.saveSettings({
    expected_version: store.setting.version,
    self_order_enabled: form.value.self_order_enabled,
    self_order_require_confirmation: true,
    self_order_sales_channel_id:
      form.value.self_order_sales_channel_id === null ||
      form.value.self_order_sales_channel_id === undefined
        ? null
        : Number(form.value.self_order_sales_channel_id),
    max_pending_per_table: Number(form.value.max_pending_per_table),
    max_items_per_request: Number(form.value.max_items_per_request),
    request_ttl_minutes: Number(form.value.request_ttl_minutes),
  });
  if (ok) {
    saved.value = true;
    syncForm(store.setting);
  }
};

onMounted(async () => {
  saved.value = false;
  store.setting = null;
  await store.loadSettings();
  syncForm(store.setting);
});
</script>

<template>
  <section
    class="rounded-3xl border border-custom-border bg-surface p-5 shadow-sm md:p-6"
    aria-labelledby="self-order-settings-title"
    data-testid="self-order-settings-tab"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 id="self-order-settings-title" class="text-base font-black text-text-primary">Pengaturan Self Order</h2>
        <p class="mt-1 text-xs text-text-secondary">
          Aktifkan pemesanan mandiri per meja, pilih channel harga, dan atur batas request tamu.
        </p>
      </div>
      <span class="font-mono text-[10px] text-text-secondary">
        v{{ store.setting?.version ?? 0 }}
      </span>
    </div>

    <p
      v-if="store.errorMessage"
      role="alert"
      class="mt-4 rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
      data-testid="self-order-settings-error"
    >
      {{ store.errorMessage }}
    </p>
    <p
      v-if="store.notice && saved"
      role="status"
      class="mt-4 rounded-2xl border border-success/30 bg-success/10 p-3 text-xs font-semibold text-success"
      data-testid="self-order-settings-notice"
    >
      {{ store.notice }}
    </p>

    <p
      v-if="outletInactive"
      class="mt-4 rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
    >
      Outlet nonaktif. Pengaturan Self Order hanya dapat dibaca.
    </p>

    <div
      v-if="store.loadingSettings && !store.setting"
      class="mt-5 flex items-center gap-2 text-xs text-text-secondary"
      role="status"
    >
      <span class="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent" aria-hidden="true"></span>
      Memuat pengaturan Self Order…
    </div>

    <form v-else-if="store.setting" class="mt-5 space-y-5" @submit.prevent="save">
      <div class="grid gap-4 md:grid-cols-2">
        <div class="space-y-3 rounded-2xl border border-custom-border bg-background/60 p-4 md:col-span-2">
          <label class="flex items-start gap-2 text-xs">
            <input
              v-model="form.self_order_enabled"
              type="checkbox"
              :disabled="!editable"
              data-testid="self-order-enabled"
              class="mt-0.5"
            />
            <span>
              <span class="block font-bold text-text-primary">Aktifkan Self Order di outlet ini</span>
              <span class="text-[11px] text-text-secondary">
                Bila nonaktif, halaman QR menampilkan “Self Order sedang tidak tersedia”.
              </span>
            </span>
          </label>
          <div class="rounded-xl border border-custom-border bg-surface p-3 text-[11px] text-text-secondary">
            <span class="font-bold text-text-primary">Konfirmasi kasir: wajib (MVP)</span>
            <span class="mt-0.5 block">
              Pesanan tamu masuk antrean POS dan baru dikirim ke Open Bill/KDS setelah dikonfirmasi kasir.
            </span>
          </div>
        </div>

        <div>
          <label for="self-order-channel" class="mb-1.5 block text-xs font-bold text-text-primary">
            Channel penjualan
          </label>
          <select
            id="self-order-channel"
            v-model="form.self_order_sales_channel_id"
            :disabled="!editable"
            data-testid="self-order-channel"
            class="w-full rounded-xl border border-custom-border bg-background px-3 py-2.5 text-sm outline-none focus:border-primary"
          >
            <option :value="null">— Pilih channel —</option>
            <option v-for="channel in effectiveChannels" :key="channel.id" :value="channel.id">
              {{ channel.name }} ({{ channel.code }})
            </option>
          </select>
          <p v-if="fieldError('self_order_sales_channel_id')" class="mt-1 text-[11px] font-semibold text-error">
            {{ fieldError('self_order_sales_channel_id') }}
          </p>
          <p class="mt-1 text-[11px] text-text-secondary">
            Hanya channel direct yang aktif di outlet ini yang bisa dipilih. Wajib saat Self Order aktif.
          </p>
        </div>

        <div>
          <label for="self-order-max-pending" class="mb-1.5 block text-xs font-bold text-text-primary">
            Maks. pesanan pending per meja
          </label>
          <input
            id="self-order-max-pending"
            v-model.number="form.max_pending_per_table"
            type="number"
            min="1"
            max="10"
            :disabled="!editable"
            data-testid="self-order-max-pending"
            class="w-full rounded-xl border border-custom-border bg-background px-3 py-2.5 text-sm outline-none focus:border-primary"
          />
          <p v-if="fieldError('max_pending_per_table')" class="mt-1 text-[11px] font-semibold text-error">
            {{ fieldError('max_pending_per_table') }}
          </p>
          <p class="mt-1 text-[11px] text-text-secondary">Rentang 1–10 request menunggu konfirmasi.</p>
        </div>

        <div>
          <label for="self-order-max-items" class="mb-1.5 block text-xs font-bold text-text-primary">
            Maks. baris item per request
          </label>
          <input
            id="self-order-max-items"
            v-model.number="form.max_items_per_request"
            type="number"
            min="1"
            max="100"
            :disabled="!editable"
            data-testid="self-order-max-items"
            class="w-full rounded-xl border border-custom-border bg-background px-3 py-2.5 text-sm outline-none focus:border-primary"
          />
          <p v-if="fieldError('max_items_per_request')" class="mt-1 text-[11px] font-semibold text-error">
            {{ fieldError('max_items_per_request') }}
          </p>
          <p class="mt-1 text-[11px] text-text-secondary">Rentang 1–100 baris item.</p>
        </div>

        <div>
          <label for="self-order-ttl" class="mb-1.5 block text-xs font-bold text-text-primary">
            Masa berlaku request (menit)
          </label>
          <input
            id="self-order-ttl"
            v-model.number="form.request_ttl_minutes"
            type="number"
            min="5"
            max="180"
            :disabled="!editable"
            data-testid="self-order-ttl"
            class="w-full rounded-xl border border-custom-border bg-background px-3 py-2.5 text-sm outline-none focus:border-primary"
          />
          <p v-if="fieldError('request_ttl_minutes')" class="mt-1 text-[11px] font-semibold text-error">
            {{ fieldError('request_ttl_minutes') }}
          </p>
          <p class="mt-1 text-[11px] text-text-secondary">Rentang 5–180 menit sebelum request kedaluwarsa.</p>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-3">
        <button
          v-if="editable"
          type="submit"
          :disabled="store.savingSettings"
          class="rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-50"
          data-testid="self-order-settings-save"
        >
          {{ store.savingSettings ? 'Menyimpan...' : 'Simpan Pengaturan' }}
        </button>
        <span v-if="!canEdit" class="text-[11px] text-text-secondary">Hanya admin dapat mengubah pengaturan.</span>
        <span v-if="saved" role="status" class="text-[11px] font-semibold text-success">Tersimpan.</span>
      </div>
    </form>
  </section>
</template>
