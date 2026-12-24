<template>
  <div class="flex items-center gap-2">
    <template v-if="outlets.length === 0 && !isAdmin">
      <span class="text-xs text-error">Belum ditugaskan ke cabang. Hubungi administrator.</span>
    </template>
    <template v-else>
      <span v-if="activeOutlet" class="text-xs font-semibold">
        {{ activeOutlet.code }} • {{ timezoneLabel(activeOutlet.timezone) }}
        <span v-if="!activeOutlet.is_active" class="ml-1 rounded bg-error/10 px-1 text-[10px] text-error">Nonaktif</span>
      </span>
      <select
        v-if="outlets.length > 1"
        aria-label="Pilih outlet"
        class="rounded-xl border border-custom-border bg-surface px-2 py-1 text-xs"
        :value="activeOutletId"
        @change="handleChange"
      >
        <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.code }} — {{ o.name }}</option>
      </select>
      <div v-if="staleBanner" class="ml-2 rounded bg-warning/10 px-2 py-1 text-[10px] text-warning">
        Outlet aktif berubah di tab lain — muat ulang halaman
      </div>
    </template>
  </div>
</template>

<script setup lang="ts">
import { ref, onMounted, onBeforeUnmount, computed } from 'vue';
import { storeToRefs } from 'pinia';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useAuthStore } from '@/shared/stores/authStore';

const STORAGE_KEY = 'selarasa.activeOutletId';

const store = useActiveOutletStore();
const authStore = useAuthStore();
const { outlets, activeOutletId, activeOutlet } = storeToRefs(store);

const isAdmin = computed(() => authStore.user?.role === 'admin');

const staleBanner = ref(false);

const timezoneLabel = (tz: string): string => {
  if (tz === 'Asia/Makassar') return 'WITA';
  if (tz === 'Asia/Jakarta') return 'WIB';
  if (tz === 'Asia/Jayapura') return 'WIT';
  return tz;
};

const handleChange = (event: Event): void => {
  const target = event.target as HTMLSelectElement;
  const id = Number(target.value);
  if (!Number.isNaN(id)) {
    store.setActiveOutlet(id);
    // persist even if not in current list
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(STORAGE_KEY, String(id));
    }
    window.location.reload();
  }
};

const onStorage = (event: StorageEvent): void => {
  if (event.key === 'selarasa.activeOutletId' && event.newValue && event.newValue !== String(activeOutletId.value)) {
    staleBanner.value = true;
  }
};

onMounted(() => {
  window.addEventListener('storage', onStorage);
});

onBeforeUnmount(() => {
  window.removeEventListener('storage', onStorage);
});
</script>
