<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useSalesChannelStore } from '@/features/catalog/sales-channels/stores/salesChannelStore';
import type {
  SalesChannel,
  SalesChannelPayload,
  SalesChannelUpdatePayload,
} from '@/features/catalog/sales-channels/types/salesChannel';
import SalesChannelTable from '@/features/catalog/sales-channels/components/SalesChannelTable.vue';
import SalesChannelFormModal from '@/features/catalog/sales-channels/components/SalesChannelFormModal.vue';
import OutletChannelSettingsForm from '@/features/catalog/sales-channels/components/OutletChannelSettingsForm.vue';
import type { OutletSalesChannelPayload } from '@/features/catalog/sales-channels/types/salesChannel';

const authStore = useAuthStore();
const router = useRouter();
const store = useSalesChannelStore();

const canManageMaster = computed(() => authStore.user?.role === 'admin');

const modalOpen = ref(false);
const editing = ref<SalesChannel | null>(null);
const selected = ref<SalesChannel | null>(null);
const saving = ref(false);
// Kept outside the store because the recovery refetch clears store errors.
const modalConflict = ref<string | null>(null);
const outletConflict = ref<string | null>(null);

onMounted(() => store.fetchChannels());

const openCreate = (): void => {
  store.clearErrors();
  modalConflict.value = null;
  editing.value = null;
  modalOpen.value = true;
};

const openEdit = (channel: SalesChannel): void => {
  store.clearErrors();
  modalConflict.value = null;
  editing.value = channel;
  modalOpen.value = true;
};

const submit = async (payload: SalesChannelPayload | SalesChannelUpdatePayload): Promise<void> => {
  saving.value = true;

  try {
    const ok = editing.value
      ? (await store.updateChannel(editing.value.id, payload as SalesChannelUpdatePayload)) !== null
      : await store.createChannel(payload as SalesChannelPayload);

    if (ok) {
      modalOpen.value = false;
      await store.fetchChannels();
      return;
    }

    // A stale version would conflict on every retry: keep the message,
    // reload the freshest version and re-seed the form.
    if (store.errorStatus === 409) {
      modalConflict.value = store.errorMessage;
      await store.fetchChannels();
      editing.value = editing.value
        ? store.channels.find((channel) => channel.id === editing.value?.id) ?? null
        : null;
    }
  } finally {
    saving.value = false;
  }
};

const remove = async (channel: SalesChannel): Promise<void> => {
  if (!window.confirm(`Delete sales channel "${channel.name}"?`)) return;

  if (await store.deleteChannel(channel.id)) {
    if (selected.value?.id === channel.id) selected.value = null;
  }
};

const openPrices = (channel: SalesChannel): void => {
  void router.push({ name: 'ChannelPriceMatrix', params: { channelId: channel.id } });
};

const select = async (channel: SalesChannel): Promise<void> => {
  store.clearErrors();
  outletConflict.value = null;
  selected.value = channel;
  await store.fetchOutletSetting(channel.id);
};

const saveOutlet = async (payload: OutletSalesChannelPayload): Promise<void> => {
  if (selected.value === null) return;

  saving.value = true;

  try {
    const updated = await store.updateOutletSetting(selected.value.id, payload);

    if (updated !== null) {
      await store.fetchChannels();
      return;
    }

    if (store.errorStatus === 409) {
      outletConflict.value = store.errorMessage;
      await store.fetchOutletSetting(selected.value.id);
    }
  } finally {
    saving.value = false;
  }
};

const changePage = (page: number): void => {
  void store.fetchChannels({ page });
};
</script>

<template>
  <div class="p-6 space-y-5">
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold">Sales Channels</h1>
        <p class="text-xs text-text-secondary mt-1">
          Manage channel master data and the rates of this outlet.
        </p>
      </div>
      <button
        v-if="canManageMaster"
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-semibold text-surface"
        @click="openCreate"
      >
        New channel
      </button>
    </header>

    <div
      v-if="store.errorMessage"
      role="alert"
      class="rounded-xl border border-error/30 bg-error/5 p-3 text-xs text-error"
    >
      {{ store.errorMessage }}
    </div>

    <div class="grid gap-5" :class="selected ? 'lg:grid-cols-[1.6fr_1fr]' : ''">
      <div class="rounded-2xl bg-surface p-5 shadow-sm">
        <SalesChannelTable
          :channels="store.channels"
          :is-loading="store.isLoading"
          :error-message="null"
          :can-manage-master="canManageMaster"
          @retry="store.fetchChannels()"
          @select="select"
          @prices="openPrices"
          @edit="openEdit"
          @delete="remove"
        />

        <nav v-if="store.pagination.last_page > 1" class="mt-4 flex items-center justify-between text-xs" aria-label="Pagination">
          <span class="text-text-secondary">
            Page {{ store.pagination.current_page }} of {{ store.pagination.last_page }}
            ({{ store.pagination.total }} channels)
          </span>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
              :disabled="store.pagination.current_page <= 1"
              @click="changePage(store.pagination.current_page - 1)"
            >
              Previous
            </button>
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
              :disabled="store.pagination.current_page >= store.pagination.last_page"
              @click="changePage(store.pagination.current_page + 1)"
            >
              Next
            </button>
          </div>
        </nav>
      </div>

      <OutletChannelSettingsForm
        v-if="selected"
        :channel="selected"
        :setting="store.outletSetting"
        :can-manage="canManageMaster"
        :saving="saving"
        :not-found="store.errorStatus === 404"
        :validation-errors="store.validationErrors"
        :error-message="outletConflict"
        @save="saveOutlet"
      />
    </div>

    <SalesChannelFormModal
      :open="modalOpen"
      :channel="editing"
      :saving="saving"
      :validation-errors="store.validationErrors"
      :error-message="modalConflict"
      @close="modalOpen = false"
      @submit="submit"
    />
  </div>
</template>
