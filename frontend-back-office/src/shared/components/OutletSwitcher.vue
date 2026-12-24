<template>
  <div class="flex items-center gap-2">
    <span v-if="activeOutlet" class="text-xs font-semibold">
      {{ activeOutlet.code }} • {{ timezoneLabel(activeOutlet.timezone) }}
      <span v-if="!activeOutlet.is_active" class="ml-1 rounded bg-error/10 px-1 text-[10px] text-error">Nonaktif</span>
    </span>
    <select
      v-if="outlets.length > 1"
      class="rounded-xl border border-custom-border bg-surface px-2 py-1 text-xs"
      :value="activeOutletId"
      @change="handleChange"
    >
      <option v-for="o in outlets" :key="o.id" :value="o.id">{{ o.code }} — {{ o.name }}</option>
    </select>
  </div>
</template>

<script setup lang="ts">
import { storeToRefs } from 'pinia';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import type { OutletSummary } from '@shared/types/outlet';

const store = useActiveOutletStore();
const { outlets, activeOutletId, activeOutlet } = storeToRefs(store);

const timezoneLabel = (tz: string): string => {
  if (tz === 'Asia/Makassar' || tz === 'Asia/Jayapura') return tz === 'Asia/Makassar' ? 'WITA' : 'WIT';
  if (tz === 'Asia/Jakarta') return 'WIB';
  return tz;
};

const handleChange = (event: Event): void => {
  const target = event.target as HTMLSelectElement;
  store.setActiveOutlet(Number(target.value));
  window.location.reload();
};
</script>
EOF
echo done