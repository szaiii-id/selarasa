<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, RouterView } from 'vue-router';
import BrandLogo from '@/shared/components/common/BrandLogo.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useKdsStore } from '@/features/kds/stores/kdsStore';
import { ROLE_LABELS } from '@/features/kds/utils/kdsFormat';

const authStore = useAuthStore();
const kdsStore = useKdsStore();

const now = ref(new Date());
let clockTimer: ReturnType<typeof setInterval> | null = null;

const clockText = computed(() =>
  now.value.toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  }),
);

const dateText = computed(() =>
  now.value.toLocaleDateString('id-ID', {
    weekday: 'short',
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  }),
);

const isKitchen = computed(() => authStore.user?.role === 'kitchen');

const outletLabel = computed(() => {
  const outlet = kdsStore.activeOutlet;
  if (outlet) return `${outlet.code} — ${outlet.name}`;
  return 'Outlet Aktif';
});

const roleLabel = computed(() => {
  const role = authStore.user?.role ?? '';
  return ROLE_LABELS[role] ?? role;
});

const handleLogout = async (): Promise<void> => {
  await authStore.logout();
};

onMounted(async () => {
  if (authStore.accessibleOutlets.length === 0) {
    await authStore.fetchUser();
  }
  clockTimer = setInterval(() => {
    now.value = new Date();
  }, 1000);
});

onBeforeUnmount(() => {
  if (clockTimer !== null) {
    clearInterval(clockTimer);
    clockTimer = null;
  }
});
</script>

<template>
  <div class="min-h-screen flex flex-col bg-slate-950 text-slate-50">
    <header
      data-testid="kds-layout-header"
      class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-800 bg-slate-900/95 px-4 py-3 backdrop-blur lg:px-6"
    >
      <div class="flex min-w-0 items-center gap-3">
        <div class="rounded-2xl bg-white px-2 py-1.5">
          <BrandLogo class="h-9 w-auto" />
        </div>
        <div class="min-w-0">
          <p class="text-[10px] font-bold uppercase tracking-[0.2em] text-amber-400">
            Kitchen Display System
          </p>
          <p class="truncate text-sm font-bold" data-testid="kds-outlet-label">
            {{ outletLabel }}
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 text-right">
        <div class="hidden sm:block">
          <p class="font-mono text-xl font-bold tabular-nums" data-testid="kds-clock">
            {{ clockText }}
          </p>
          <p class="text-[10px] uppercase tracking-wider text-slate-400">{{ dateText }}</p>
        </div>
        <div class="rounded-xl border border-slate-700 bg-slate-800/70 px-3 py-1.5 text-left">
          <p class="text-xs font-bold text-slate-100">{{ authStore.user?.name ?? 'Pengguna' }}</p>
          <p class="text-[10px] font-semibold uppercase tracking-wider text-amber-400">
            {{ roleLabel }}
            <span v-if="kdsStore.isReadOnly" class="text-slate-400"> · Hanya Lihat</span>
          </p>
        </div>
        <RouterLink
          v-if="!isKitchen"
          to="/home"
          data-testid="kds-back-to-pos"
          class="rounded-xl border border-slate-700 px-3 py-2 text-xs font-bold text-slate-200 hover:bg-slate-800"
        >
          POS
        </RouterLink>
        <button
          type="button"
          data-testid="kds-logout-btn"
          class="rounded-xl border border-red-500/40 bg-red-500/10 px-3 py-2 text-xs font-bold text-red-300 hover:bg-red-500/20"
          @click="handleLogout"
        >
          Keluar
        </button>
      </div>
    </header>

    <main class="flex-1 min-h-0">
      <RouterView />
    </main>
  </div>
</template>
