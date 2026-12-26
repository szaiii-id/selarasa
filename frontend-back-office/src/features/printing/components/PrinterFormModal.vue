<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { usePrintingStore } from '../stores/printingStore';
import type { OutletPrinter, OutletPrinterPayload, PrinterCharsPerLine } from '@shared/types/printing';

const props = defineProps<{
  isOpen: boolean;
  printer: OutletPrinter | null;
  canEdit: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'saved'): void;
}>();

const store = usePrintingStore();

const form = reactive({
  name: '',
  connection_type: 'network' as 'network' | 'usb',
  host: '',
  port: 9100,
  usb_path: '',
  chars_per_line: 32 as PrinterCharsPerLine,
  supports_cash_drawer: false,
  is_active: true,
});

const title = computed(() => (props.printer ? 'Ubah Printer' : 'Tambah Printer'));
const firstError = (field: string): string => store.validationErrors[field]?.[0] ?? '';

watch(
  () => [props.isOpen, props.printer] as const,
  ([isOpen, printer]) => {
    if (!isOpen) return;
    store.resetFeedback();
    form.name = printer?.name ?? '';
    form.connection_type = printer?.connection_type ?? 'network';
    form.host = printer?.host ?? '';
    form.port = printer?.port ?? 9100;
    form.usb_path = printer?.usb_path ?? '';
    form.chars_per_line = printer?.chars_per_line ?? 32;
    form.supports_cash_drawer = printer?.supports_cash_drawer ?? false;
    form.is_active = printer?.is_active ?? true;
  },
  { immediate: true },
);

const close = (): void => {
  if (store.isSaving) return;
  emit('close');
};

const submit = async (): Promise<void> => {
  if (!props.canEdit || store.isSaving) return;

  const payload: OutletPrinterPayload = {
    name: form.name.trim(),
    connection_type: form.connection_type,
    host: form.connection_type === 'network' ? form.host.trim() : null,
    port: form.connection_type === 'network' ? Number(form.port) : null,
    usb_path: form.connection_type === 'usb' ? form.usb_path.trim() : null,
    chars_per_line: Number(form.chars_per_line) as PrinterCharsPerLine,
    supports_cash_drawer: form.supports_cash_drawer,
    is_active: form.is_active,
  };

  const ok = props.printer
    ? await store.updatePrinter(props.printer.id, {
        ...payload,
        expected_version: props.printer.version,
      })
    : await store.createPrinter(payload);

  if (ok) {
    emit('saved');
  }
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-50 flex items-center justify-center bg-background/80 p-4 backdrop-blur-sm"
      @click.self="close"
    >
      <form
        data-testid="printer-form-modal"
        class="max-h-full w-full max-w-lg overflow-y-auto rounded-3xl border border-custom-border bg-surface p-6 shadow-2xl"
        @submit.prevent="submit"
      >
        <div class="mb-4 flex items-center justify-between gap-3">
          <h2 class="text-lg font-bold text-text-primary">{{ title }}</h2>
          <button type="button" class="text-sm text-text-secondary" @click="close">Tutup</button>
        </div>

        <p
          v-if="store.errorMessage"
          role="alert"
          data-testid="printer-form-error"
          class="mb-4 rounded-xl border border-error/30 bg-error/10 p-3 text-xs text-error"
        >
          {{ store.errorMessage }}
        </p>

        <div class="space-y-4 text-sm">
          <label class="block">
            <span class="mb-1 block text-xs font-semibold text-text-secondary">Nama Printer</span>
            <input
              v-model="form.name"
              data-testid="printer-name-input"
              maxlength="80"
              class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
              :disabled="!canEdit || store.isSaving"
            />
            <p v-if="firstError('name')" class="mt-1 text-xs text-error">{{ firstError('name') }}</p>
          </label>

          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Tipe Koneksi</span>
              <select
                v-model="form.connection_type"
                data-testid="printer-connection-select"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              >
                <option value="network">Jaringan (TCP 9100)</option>
                <option value="usb">USB / Device Path</option>
              </select>
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Kolom (Chars/Line)</span>
              <select
                v-model.number="form.chars_per_line"
                data-testid="printer-chars-select"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              >
                <option :value="32">32 (58mm)</option>
                <option :value="42">42 (80mm)</option>
                <option :value="48">48 (80mm wide)</option>
              </select>
            </label>
          </div>

          <div v-if="form.connection_type === 'network'" class="grid gap-4 sm:grid-cols-3">
            <label class="block sm:col-span-2">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Host / IP</span>
              <input
                v-model="form.host"
                data-testid="printer-host-input"
                maxlength="255"
                placeholder="192.168.1.50"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('host')" class="mt-1 text-xs text-error">{{ firstError('host') }}</p>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Port</span>
              <input
                v-model.number="form.port"
                data-testid="printer-port-input"
                type="number"
                min="1"
                max="65535"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('port')" class="mt-1 text-xs text-error">{{ firstError('port') }}</p>
            </label>
          </div>

          <label v-else class="block">
            <span class="mb-1 block text-xs font-semibold text-text-secondary">Path Perangkat USB</span>
            <input
              v-model="form.usb_path"
              data-testid="printer-usb-input"
              maxlength="255"
              placeholder="/dev/usb/lp0"
              class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
              :disabled="!canEdit || store.isSaving"
            />
            <p v-if="firstError('usb_path')" class="mt-1 text-xs text-error">{{ firstError('usb_path') }}</p>
          </label>

          <div class="flex flex-wrap gap-6">
            <label class="flex items-center gap-2 text-xs font-semibold">
              <input
                v-model="form.supports_cash_drawer"
                data-testid="printer-drawer-checkbox"
                type="checkbox"
                :disabled="!canEdit || store.isSaving"
              />
              Mendukung laci kas
            </label>
            <label class="flex items-center gap-2 text-xs font-semibold">
              <input
                v-model="form.is_active"
                data-testid="printer-active-checkbox"
                type="checkbox"
                :disabled="!canEdit || store.isSaving"
              />
              Aktif
            </label>
          </div>
        </div>

        <div class="mt-6 flex justify-end gap-2">
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-sm font-semibold"
            :disabled="store.isSaving"
            @click="close"
          >
            Batal
          </button>
          <button
            type="submit"
            data-testid="printer-submit"
            class="rounded-xl bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
            :disabled="!canEdit || store.isSaving"
          >
            {{ store.isSaving ? 'Menyimpan...' : 'Simpan' }}
          </button>
        </div>
      </form>
    </div>
  </Teleport>
</template>
