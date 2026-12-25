<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useModifierStore } from '@/features/catalog/modifiers/stores/modifierStore';
import { useModifierSimulationStore } from '@/features/catalog/modifiers/stores/modifierSimulationStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { useModal } from '@/shared/composables/useModal';
import { useCurrencyFormat } from '@/shared/composables/useCurrencyFormat';
import type {
  ModifierGroup,
  ModifierGroupPayload,
  ModifierOption,
  ModifierOptionPayload,
  OutletModifierSettingPayload,
} from '@/features/catalog/modifiers/types/modifier';

import ModifierGroupFormModal from '@/features/catalog/modifiers/components/ModifierGroupFormModal.vue';
import ModifierOptionFormModal from '@/features/catalog/modifiers/components/ModifierOptionFormModal.vue';
import ModifierOutletSettingModal from '@/features/catalog/modifiers/components/ModifierOutletSettingModal.vue';
import ModifierRuleEditor from '@/features/catalog/modifiers/components/ModifierRuleEditor.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

const route = useRoute();
const modifierStore = useModifierStore();
const simulationStore = useModifierSimulationStore();
const authStore = useAuthStore();
const { formatCurrency } = useCurrencyFormat();

const { currentGroup, rules, isLoading, errorMessage, affectedProducts, validationErrors } =
  storeToRefs(modifierStore);
const { materials, units, isLoadingLookups, lookupError } = storeToRefs(simulationStore);

const groupId = computed(() => Number(route.params.groupId));
const canWrite = computed(() => ['admin', 'manager'].includes(authStore.user?.role ?? ''));

const successModal = useModal({ title: '', message: '' });
const confirmModal = useModal<{ option: ModifierOption } | null>(null);
const conflictMessage = ref<string | null>(null);

const groupModal = useModal<ModifierGroup | null>(null);
const optionModal = useModal<ModifierOption | null>(null);
const outletModal = useModal<ModifierOption | null>(null);
const ruleModal = useModal<ModifierOption | null>(null);

const groupError = ref<string | null>(null);
const optionError = ref<string | null>(null);
const outletError = ref<string | null>(null);
const ruleError = ref<string | null>(null);

const options = computed(() => currentGroup.value?.options ?? []);

const money = (value: string | null | undefined): string =>
  value === null || value === undefined ? '–' : formatCurrency(Number(value));

const loadGroup = async () => {
  await modifierStore.fetchGroup(groupId.value);
};

const openGroupEdit = () => {
  if (!currentGroup.value) return;
  modifierStore.clearErrors();
  groupError.value = null;
  groupModal.open(currentGroup.value);
};

const submitGroup = async (payload: ModifierGroupPayload) => {
  const group = groupModal.data.value;
  if (!group) return;

  groupError.value = null;

  const updated = await modifierStore.updateGroup(group.id, {
    ...payload,
    expected_version: group.version,
  });

  if (updated) {
    groupModal.close();
    successModal.open({ title: 'Group updated', message: `Group "${payload.name}" has been updated.` });
    await loadGroup();
    return;
  }

  if (modifierStore.errorStatus !== 422) groupError.value = modifierStore.errorMessage;
};

const openCreateOption = () => {
  modifierStore.clearErrors();
  optionError.value = null;
  optionModal.open(null);
};

const openEditOption = (option: ModifierOption) => {
  modifierStore.clearErrors();
  optionError.value = null;
  optionModal.open(option);
};

const submitOption = async (payload: ModifierOptionPayload) => {
  const editing = optionModal.data.value;
  optionError.value = null;

  const result = editing
    ? await modifierStore.updateOption(editing.id, {
        ...payload,
        expected_version: editing.version,
      })
    : await modifierStore.createOption(groupId.value, payload);

  if (result) {
    optionModal.close();
    successModal.open({
      title: editing ? 'Option updated' : 'Option created',
      message: `Option "${payload.name}" has been ${editing ? 'updated' : 'created'}.`,
    });
    await loadGroup();
    return;
  }

  if (modifierStore.errorStatus !== 422) optionError.value = modifierStore.errorMessage;
};

const openOutletSetting = (option: ModifierOption) => {
  modifierStore.clearErrors();
  outletError.value = null;
  outletModal.open(option);
};

const submitOutletSetting = async (payload: OutletModifierSettingPayload) => {
  const option = outletModal.data.value;
  if (!option) return;

  outletError.value = null;
  const setting = await modifierStore.updateOutletSetting(option.id, payload);

  if (setting) {
    outletModal.close();
    successModal.open({
      title: 'Outlet setting saved',
      message: `The outlet price delta for "${option.name}" has been saved.`,
    });
    await loadGroup();
    return;
  }

  if (modifierStore.errorStatus !== 422) outletError.value = modifierStore.errorMessage;
};

const openRules = async (option: ModifierOption) => {
  modifierStore.clearErrors();
  ruleError.value = null;
  rules.value = null;
  ruleModal.open(option);

  await Promise.all([
    modifierStore.fetchRules(option.id),
    simulationStore.fetchLookups(),
  ]);
};

const retryRuleLookups = async () => {
  await simulationStore.fetchLookups(true);
};

const saveRules = async (payload: { expectedVersion: number; rules: Parameters<typeof modifierStore.saveRules>[2] }) => {
  const option = ruleModal.data.value;
  if (!option) return;

  ruleError.value = null;
  const saved = await modifierStore.saveRules(option.id, payload.expectedVersion, payload.rules);

  if (saved) {
    ruleModal.close();
    successModal.open({
      title: 'Rules saved',
      message: `Recipe rules for "${option.name}" have been saved.`,
    });
    await loadGroup();
    return;
  }

  if (modifierStore.errorStatus !== 422) ruleError.value = modifierStore.errorMessage;
};

const askDeleteOption = (option: ModifierOption) => {
  conflictMessage.value = null;
  confirmModal.open({ option });
};

const executeDeleteOption = async () => {
  const option = confirmModal.data.value?.option;
  if (!option) return;

  const success = await modifierStore.deleteOption(option.id);
  confirmModal.close();

  if (success) {
    successModal.open({
      title: 'Option deleted',
      message: `Option "${option.name}" has been deleted.`,
    });
    await loadGroup();
    return;
  }

  if (modifierStore.errorStatus === 409) conflictMessage.value = modifierStore.errorMessage;
};

onMounted(loadGroup);
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <div>
      <RouterLink
        to="/catalog/modifiers"
        class="text-xs font-semibold text-text-secondary hover:text-primary inline-flex items-center gap-1"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
        </svg>
        Back to modifiers
      </RouterLink>
    </div>

    <!-- Header -->
    <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-5">
      <div v-if="!currentGroup" class="text-sm text-text-secondary py-6 text-center">
        {{ isLoading ? 'Loading modifier group...' : errorMessage || 'Modifier group not found.' }}
      </div>

      <div v-else class="flex flex-wrap items-start justify-between gap-4">
        <div class="space-y-2">
          <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-bold">{{ currentGroup.name }}</h1>
            <span
              class="px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wide"
              :class="currentGroup.is_active ? 'bg-success/10 text-success' : 'bg-black/5 text-text-secondary'"
            >
              {{ currentGroup.is_active ? 'Active' : 'Inactive' }}
            </span>
          </div>
          <p class="text-xs text-text-secondary">
            {{ currentGroup.selection_type === 'single' ? 'Single choice' : 'Multiple choice' }}
            &middot; min {{ currentGroup.min_select }} / max {{ currentGroup.max_select }}
            &middot; {{ currentGroup.options_count ?? options.length }} options
            &middot; {{ currentGroup.products_count ?? 0 }} products
            &middot; version {{ currentGroup.version }}
          </p>
        </div>

        <div class="flex gap-2">
          <button
            v-if="canWrite"
            type="button"
            class="px-4 py-2 rounded-xl border border-custom-border text-xs font-semibold hover:bg-white/60"
            @click="openGroupEdit"
          >
            Edit group
          </button>
          <button
            v-if="canWrite"
            type="button"
            class="px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold shadow hover:opacity-90"
            @click="openCreateOption"
          >
            Add option
          </button>
        </div>
      </div>
    </div>

    <!-- Conflict -->
    <div
      v-if="conflictMessage"
      role="alert"
      class="p-4 rounded-2xl bg-error/10 border border-error/20 text-xs text-error flex items-start gap-3"
    >
      <div class="flex-1">
        <strong class="block mb-0.5">Cannot remove this option.</strong>
        {{ conflictMessage }}
        <ul v-if="affectedProducts.length > 0" class="mt-2 space-y-0.5">
          <li v-for="product in affectedProducts" :key="product.product_id">
            &bull; {{ product.product_name }}
            <span v-if="product.stock_mode">({{ product.stock_mode }})</span>
          </li>
        </ul>
      </div>
      <button type="button" aria-label="Dismiss conflict message" class="p-1 rounded-lg hover:bg-error/10" @click="conflictMessage = null">
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- Options -->
    <section class="space-y-3">
      <h2 class="text-sm font-bold uppercase tracking-widest text-text-secondary">Options</h2>

      <p v-if="options.length === 0" class="bg-surface/40 border border-white/60 rounded-3xl p-8 text-center text-sm text-text-secondary">
        No options yet. Add the first option to this group.
      </p>

      <ul v-else class="grid gap-3 md:grid-cols-2">
        <li
          v-for="option in options"
          :key="option.id"
          class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-4 space-y-3"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="text-sm font-bold flex items-center gap-2">
                {{ option.name }}
                <span
                  v-if="!option.is_active"
                  class="px-2 py-0.5 rounded-full bg-black/5 text-[10px] font-bold uppercase text-text-secondary"
                >
                  Inactive
                </span>
              </p>
              <p class="text-[10px] text-text-secondary mt-0.5">
                {{ option.rules_count ?? 0 }} rules &middot; version {{ option.version }}
              </p>
            </div>
            <div class="text-right">
              <p class="text-xs font-bold tabular-nums">{{ money(option.default_price_delta) }}</p>
              <p class="text-[10px] text-text-secondary">template delta</p>
            </div>
          </div>

          <div class="flex flex-wrap gap-2 text-[10px]">
            <span
              v-if="option.outlet_settings?.[0]"
              class="px-2 py-1 rounded-lg"
              :class="option.outlet_settings[0].is_available ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'"
            >
              Outlet: {{ money(option.outlet_settings[0].price_delta) }}
              {{ option.outlet_settings[0].is_available ? '' : '· unavailable' }}
            </span>
            <span v-else class="px-2 py-1 rounded-lg bg-warning/10 text-warning">
              No outlet setting
            </span>
          </div>

          <div class="flex flex-wrap gap-2 pt-1">
            <button
              type="button"
              class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
              @click="openRules(option)"
            >
              Rules
            </button>
            <template v-if="canWrite">
              <button
                type="button"
                class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
                @click="openOutletSetting(option)"
              >
                Outlet setting
              </button>
              <button
                type="button"
                class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
                @click="openEditOption(option)"
              >
                Edit
              </button>
              <button
                type="button"
                class="px-3 py-1.5 rounded-lg border border-error/30 text-xs font-semibold text-error hover:bg-error/5"
                @click="askDeleteOption(option)"
              >
                Delete
              </button>
            </template>
          </div>
        </li>
      </ul>
    </section>

    <!-- Modals -->
    <ModifierGroupFormModal
      :is-open="groupModal.isOpen.value"
      :is-loading="isLoading"
      :group-to-edit="groupModal.data.value"
      :errors="validationErrors"
      :general-error="groupError"
      @close="groupModal.close()"
      @submit="submitGroup"
    />

    <ModifierOptionFormModal
      :is-open="optionModal.isOpen.value"
      :is-loading="isLoading"
      :option-to-edit="optionModal.data.value"
      :errors="validationErrors"
      :general-error="optionError"
      @close="optionModal.close()"
      @submit="submitOption"
    />

    <ModifierOutletSettingModal
      :is-open="outletModal.isOpen.value"
      :is-loading="isLoading"
      :option="outletModal.data.value"
      :setting="outletModal.data.value?.outlet_settings?.[0] ?? null"
      :errors="validationErrors"
      :general-error="outletError"
      @close="outletModal.close()"
      @submit="submitOutletSetting"
    />

    <ModifierRuleEditor
      :is-open="ruleModal.isOpen.value"
      :is-loading="isLoading"
      :option="ruleModal.data.value"
      :rules-response="rules"
      :materials="materials"
      :units="units"
      :errors="validationErrors"
      :general-error="ruleError"
      :readonly="!canWrite"
      :is-loading-lookups="isLoadingLookups"
      :lookup-error="lookupError"
      @close="ruleModal.close()"
      @save="saveRules"
      @retry-lookups="retryRuleLookups"
    />

    <ConfirmModal
      :is-open="confirmModal.isOpen.value"
      title="Delete Modifier Option?"
      :message="`Delete &quot;${confirmModal.data.value?.option?.name ?? 'this option'}&quot;? Products that still require it cannot lose it.`"
      confirm-text="Yes, delete"
      theme="danger"
      :is-loading="isLoading"
      @close="confirmModal.close()"
      @confirm="executeDeleteOption"
    />

    <SuccessModal
      :is-open="successModal.isOpen.value"
      :title="successModal.data.value?.title || ''"
      :message="successModal.data.value?.message || ''"
      @close="successModal.close()"
    />
  </div>
</template>
