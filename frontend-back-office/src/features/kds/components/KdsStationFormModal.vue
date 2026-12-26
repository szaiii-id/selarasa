<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { useKdsStore } from '../stores/kdsStore';
import type { KdsStation, KdsStationPayload, KdsStationRole } from '@shared/types/kds';
import type { OutletPrinter } from '@shared/types/printing';

const props = defineProps<{
  isOpen: boolean;
  station: KdsStation | null;
  printers: OutletPrinter[];
  canEdit: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'saved'): void;
}>();

const store = useKdsStore();

const ROLE_LABELS: Record<KdsStationRole, string> = {
  kitchen: 'Kitchen (Dapur)',
  bar: 'Bar',
  checker: 'Checker (Expo)',
};

const DEFAULT_SLA: Record<KdsStationRole, { warning: number; overdue: number }> = {
  kitchen: { warning: 10, overdue: 15 },
  bar: { warning: 3, overdue: 5 },
  checker: { warning: 10, overdue: 15 },
};

const form = reactive({
  code: '',
  name: '',
  role: 'kitchen' as KdsStationRole,
  linked_printer_id: null as number | null,
  warning_minutes: 10,
  overdue_minutes: 15,
  recall_window_minutes: 120,
  sound_enabled: true,
  is_default_for_role: false,
  is_active: true,
});

const title = computed(() => (props.station ? 'Ubah Stasiun KDS' : 'Tambah Stasiun KDS'));
const activePrinters = computed(() => props.printers.filter((printer) => printer.is_active));
const firstError = (field: string): string => store.validationErrors[field]?.[0] ?? '';

watch(
  () => [props.isOpen, props.station] as const,
  ([isOpen, station]) => {
    if (!isOpen) return;
    store.resetFeedback();
    const role = station?.role ?? 'kitchen';
    const sla = DEFAULT_SLA[role];
    form.code = station?.code ?? '';
    form.name = station?.name ?? '';
    form.role = role;
    form.linked_printer_id = station?.linked_printer_id ?? null;
    form.warning_minutes = station?.warning_minutes ?? sla.warning;
    form.overdue_minutes = station?.overdue_minutes ?? sla.overdue;
    form.recall_window_minutes = station?.recall_window_minutes ?? 120;
    form.sound_enabled = station?.sound_enabled ?? true;
    form.is_default_for_role = station?.is_default_for_role ?? false;
    form.is_active = station?.is_active ?? true;
  },
  { immediate: true },
);

const onRoleChange = (): void => {
  if (form.role === 'checker') {
    form.linked_printer_id = null;
  }
  if (!props.station) {
    const sla = DEFAULT_SLA[form.role];
    form.warning_minutes = sla.warning;
    form.overdue_minutes = sla.overdue;
  }
};

const close = (): void => {
  if (store.isSaving) return;
  emit('close');
};

const submit = async (): Promise<void> => {
  if (!props.canEdit || store.isSaving) return;

  const payload: KdsStationPayload = {
    code: form.code.trim(),
    name: form.name.trim(),
    role: form.role,
    linked_printer_id: form.role === 'checker' ? null : form.linked_printer_id,
    warning_minutes: Number(form.warning_minutes),
    overdue_minutes: Number(form.overdue_minutes),
    recall_window_minutes: Number(form.recall_window_minutes),
    sound_enabled: form.sound_enabled,
    is_default_for_role: form.is_default_for_role,
    is_active: form.is_active,
  };

  const ok = props.station
    ? await store.updateStation(props.station.id, {
        ...payload,
        expected_version: props.station.version,
      })
    : await store.createStation(payload);

  if (ok) emit('saved');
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
        data-testid="kds-station-form-modal"
        class="max-h-full w-full max-w-xl overflow-y-auto rounded-3xl border border-custom-border bg-surface p-6 shadow-2xl"
        @submit.prevent="submit"
      >
        <div class="mb-4 flex items-center justify-between gap-3">
          <h2 class="text-lg font-bold text-text-primary">{{ title }}</h2>
          <button type="button" class="text-sm text-text-secondary" @click="close">Tutup</button>
        </div>

        <p
          v-if="store.errorMessage"
          role="alert"
          data-testid="kds-station-form-error"
          class="mb-4 rounded-xl border border-error/30 bg-error/10 p-3 text-xs text-error"
        >
          {{ store.errorMessage }}
        </p>

        <div class="space-y-4 text-sm">
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Kode Stasiun</span>
              <input
                v-model="form.code"
                data-testid="kds-station-code-input"
                maxlength="40"
                placeholder="kitchen"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 font-mono"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('code')" class="mt-1 text-xs text-error">{{ firstError('code') }}</p>
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Nama Stasiun</span>
              <input
                v-model="form.name"
                data-testid="kds-station-name-input"
                maxlength="100"
                placeholder="Dapur Utama"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('name')" class="mt-1 text-xs text-error">{{ firstError('name') }}</p>
            </label>
          </div>

          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Role</span>
              <select
                v-model="form.role"
                data-testid="kds-station-role-select"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
                @change="onRoleChange"
              >
                <option v-for="(label, role) in ROLE_LABELS" :key="role" :value="role">
                  {{ label }}
                </option>
              </select>
              <p v-if="firstError('role')" class="mt-1 text-xs text-error">{{ firstError('role') }}</p>
              <p class="mt-1 text-[10px] text-text-secondary">
                Checker hanya untuk Expo dan tidak dapat menjadi target routing.
              </p>
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">
                Printer Thermal Terhubung
              </span>
              <select
                v-model="form.linked_printer_id"
                data-testid="kds-station-printer-select"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving || form.role === 'checker'"
              >
                <option :value="null">Tanpa printer</option>
                <option v-for="printer in activePrinters" :key="printer.id" :value="printer.id">
                  {{ printer.name }}
                </option>
              </select>
              <p v-if="form.role === 'checker'" class="mt-1 text-[10px] text-text-secondary">
                Checker tidak boleh terhubung ke printer.
              </p>
              <p v-else class="mt-1 text-[10px] text-text-secondary">
                Routing printer KOT aktif dapat diwariskan ke stasiun ini.
              </p>
              <p v-if="firstError('linked_printer_id')" class="mt-1 text-xs text-error">
                {{ firstError('linked_printer_id') }}
              </p>
            </label>
          </div>

          <div class="grid gap-4 sm:grid-cols-3">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Warning (menit)</span>
              <input
                v-model.number="form.warning_minutes"
                data-testid="kds-station-warning-input"
                type="number"
                min="1"
                max="120"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('warning_minutes')" class="mt-1 text-xs text-error">
                {{ firstError('warning_minutes') }}
              </p>
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Overdue (menit)</span>
              <input
                v-model.number="form.overdue_minutes"
                data-testid="kds-station-overdue-input"
                type="number"
                min="2"
                max="240"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('overdue_minutes')" class="mt-1 text-xs text-error">
                {{ firstError('overdue_minutes') }}
              </p>
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Recall (menit)</span>
              <input
                v-model.number="form.recall_window_minutes"
                data-testid="kds-station-recall-input"
                type="number"
                min="5"
                max="720"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('recall_window_minutes')" class="mt-1 text-xs text-error">
                {{ firstError('recall_window_minutes') }}
              </p>
            </label>
          </div>

          <div class="flex flex-wrap gap-6">
            <label class="flex items-center gap-2 text-xs font-semibold">
              <input
                v-model="form.sound_enabled"
                data-testid="kds-station-sound-checkbox"
                type="checkbox"
                :disabled="!canEdit || store.isSaving"
              />
              Suara notifikasi aktif
            </label>
            <label class="flex items-center gap-2 text-xs font-semibold">
              <input
                v-model="form.is_default_for_role"
                data-testid="kds-station-default-checkbox"
                type="checkbox"
                :disabled="!canEdit || store.isSaving || !form.is_active"
              />
              Default untuk role ini
            </label>
            <label class="flex items-center gap-2 text-xs font-semibold">
              <input
                v-model="form.is_active"
                data-testid="kds-station-active-checkbox"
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
            data-testid="kds-station-submit"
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
