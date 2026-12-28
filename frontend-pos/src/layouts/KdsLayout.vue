<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, RouterView } from 'vue-router';
import BrandLogo from '@/shared/components/common/BrandLogo.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useKdsStore } from '@/features/kds/stores/kdsStore';
import { useKdsUiStore } from '@/features/kds/stores/kdsUiStore';
import { ROLE_LABELS } from '@/features/kds/utils/kdsFormat';
import '@/features/kds/styles/kds-tokens.css';

const authStore = useAuthStore();
const kdsStore = useKdsStore();
const ui = useKdsUiStore();

const now = ref(new Date());
const settingsOpen = ref(false);
const settingsButton = ref<HTMLButtonElement | null>(null);
const settingsPanel = ref<HTMLElement | null>(null);
let clockTimer: ReturnType<typeof setInterval> | null = null;

const clockText = computed(() =>
  now.value.toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  }),
);

const isKitchen = computed(() => authStore.user?.role === 'kitchen');

const outletLabel = computed(() => {
  const outlet = kdsStore.activeOutlet;
  if (outlet) return `${outlet.code} · ${outlet.name}`;
  return 'Outlet Aktif';
});

const roleLabel = computed(() => {
  const role = authStore.user?.role ?? '';
  return ROLE_LABELS[role] ?? role;
});

const syncText = computed(() => {
  if (kdsStore.isDisconnected) return 'Terputus — Coba Lagi';
  if (kdsStore.isSyncing) return 'Menyinkronkan...';
  if (!kdsStore.lastSyncedAt) return 'Sinkron —';
  const date = new Date(kdsStore.lastSyncedAt);
  if (Number.isNaN(date.getTime())) return 'Sinkron —';
  const time = date.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
  return `Sinkron ${time}`;
});

const syncDotClass = computed(() => {
  if (kdsStore.isDisconnected) return 'bg-[var(--kds-sla-late-text)]';
  if (kdsStore.isSyncing) return 'bg-[var(--kds-sla-warn-text)] animate-pulse';
  return 'bg-[var(--kds-sla-ok-text)]';
});

const handleLogout = async (): Promise<void> => {
  await authStore.logout();
};

const toggleSettings = (): void => {
  settingsOpen.value = !settingsOpen.value;
};

const closeSettings = (): void => {
  settingsOpen.value = false;
};

const onDocumentPointerDown = (event: PointerEvent): void => {
  if (!settingsOpen.value) return;
  const target = event.target as Node | null;
  if (
    target !== null &&
    (settingsButton.value?.contains(target) || settingsPanel.value?.contains(target))
  ) {
    return;
  }
  settingsOpen.value = false;
};

const onDocumentKeydown = (event: KeyboardEvent): void => {
  if (event.key === 'Escape' && settingsOpen.value) {
    settingsOpen.value = false;
    settingsButton.value?.focus();
  }
};

const handleFirstGesture = (): void => {
  window.removeEventListener('pointerdown', handleFirstGesture);
  window.removeEventListener('keydown', handleFirstGesture);
  if (ui.soundEnabled) {
    ui.onUserGesture();
  }
};

const handleVisibilityChange = (): void => {
  void ui.onVisibilityChange();
};

const handleResize = (): void => {
  ui.updateViewportWidth();
};

const toggleSound = async (): Promise<void> => {
  const next = !ui.soundEnabled;
  ui.setSoundEnabled(next);
  if (next) {
    await ui.unlockAudio();
  }
};

const toggleWakeLock = async (): Promise<void> => {
  await ui.setWakeLockEnabled(!ui.wakeLockEnabled);
};

onMounted(async () => {
  if (authStore.accessibleOutlets.length === 0) {
    await authStore.fetchUser();
  }

  ui.updateViewportWidth();
  void ui.requestWakeLock();

  clockTimer = setInterval(() => {
    now.value = new Date();
  }, 1000);

  document.addEventListener('pointerdown', onDocumentPointerDown);
  document.addEventListener('keydown', onDocumentKeydown);
  document.addEventListener('visibilitychange', handleVisibilityChange);
  window.addEventListener('resize', handleResize);
  window.addEventListener('pointerdown', handleFirstGesture, { once: true, passive: true });
  window.addEventListener('keydown', handleFirstGesture, { once: true });
});

onBeforeUnmount(() => {
  if (clockTimer !== null) {
    clearInterval(clockTimer);
    clockTimer = null;
  }
  document.removeEventListener('pointerdown', onDocumentPointerDown);
  document.removeEventListener('keydown', onDocumentKeydown);
  document.removeEventListener('visibilitychange', handleVisibilityChange);
  window.removeEventListener('resize', handleResize);
  window.removeEventListener('pointerdown', handleFirstGesture);
  window.removeEventListener('keydown', handleFirstGesture);
  void ui.releaseWakeLock();
});
</script>

<template>
  <div
    class="kds-root min-h-screen flex flex-col bg-[var(--kds-bg)] text-[var(--kds-text-primary)]"
    data-testid="kds-layout"
    :data-kds-theme="ui.theme"
    :data-kds-density="ui.density"
  >
    <header
      data-testid="kds-layout-header"
      class="sticky top-0 z-30 flex h-16 shrink-0 flex-nowrap items-center justify-between gap-2 overflow-visible border-b border-[var(--kds-border)] bg-[var(--kds-surface)] px-3 lg:px-4"
    >
      <div class="flex min-w-0 items-center gap-2.5">
        <BrandLogo class="kds-brand" />
        <div class="min-w-0 leading-tight">
          <p class="truncate text-sm font-bold text-[var(--kds-text-primary)]">
            KDS
            <span class="text-[var(--kds-text-secondary)]"> · </span>
            <span data-testid="kds-outlet-label">{{ outletLabel }}</span>
          </p>
          <p class="truncate text-sm text-[var(--kds-text-secondary)]">
            {{ authStore.user?.name ?? 'Pengguna' }} · {{ roleLabel }}
            <span v-if="kdsStore.isReadOnly"> · Hanya Lihat</span>
          </p>
        </div>
      </div>

      <div class="flex shrink-0 items-center gap-2">
        <span
          data-testid="kds-sync-status"
          class="inline-flex h-9 items-center gap-1.5 whitespace-nowrap rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-2.5 text-sm font-semibold text-[var(--kds-text-secondary)]"
          aria-live="polite"
        >
          <span class="inline-block h-2 w-2 rounded-full" :class="syncDotClass"></span>
          {{ syncText }}
        </span>

        <p
          data-testid="kds-clock"
          class="whitespace-nowrap text-lg font-bold tabular-nums text-[var(--kds-text-primary)]"
        >
          {{ clockText }}
        </p>

        <div class="relative">
          <button
            ref="settingsButton"
            type="button"
            data-testid="kds-settings-btn"
            class="kds-focusable inline-flex h-9 items-center rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-3 text-sm font-bold text-[var(--kds-text-primary)] hover:bg-[var(--kds-card-elevated)]"
            :aria-expanded="settingsOpen"
            aria-haspopup="dialog"
            aria-controls="kds-settings-panel"
            @click="toggleSettings"
          >
            Pengaturan
          </button>

          <div
            v-if="settingsOpen"
            id="kds-settings-panel"
            ref="settingsPanel"
            role="dialog"
            aria-label="Pengaturan KDS"
            data-kds-popover-open="true"
            class="absolute right-0 top-full z-40 mt-2 w-80 rounded-xl border border-[var(--kds-border)] bg-[var(--kds-surface)] p-4 text-sm shadow-xl"
          >
            <div class="mb-3 flex items-center justify-between gap-2">
              <h2 class="text-sm font-bold text-[var(--kds-text-primary)]">Pengaturan</h2>
              <button
                type="button"
                class="kds-focusable rounded-lg border border-[var(--kds-border)] px-2 py-1 text-sm font-semibold text-[var(--kds-text-secondary)] hover:bg-[var(--kds-card-elevated)]"
                @click="closeSettings"
              >
                Tutup
              </button>
            </div>

            <div class="space-y-3">
              <div>
                <p class="mb-1.5 text-sm font-semibold text-[var(--kds-text-secondary)]">Suara</p>
                <button
                  type="button"
                  data-testid="kds-sound-toggle"
                  class="kds-focusable flex h-10 w-full items-center justify-between rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-3 text-sm font-semibold text-[var(--kds-text-primary)] hover:bg-[var(--kds-card-elevated)]"
                  :aria-pressed="ui.soundEnabled"
                  @click="toggleSound"
                >
                  <span>{{ ui.soundEnabled ? 'Suara Aktif' : 'Suara Mati' }}</span>
                  <span class="text-[var(--kds-text-secondary)]">
                    {{ ui.soundEnabled ? 'Matikan' : 'Aktifkan' }}
                  </span>
                </button>
              </div>

              <div>
                <p class="mb-1.5 text-sm font-semibold text-[var(--kds-text-secondary)]">
                  Layar
                </p>
                <button
                  type="button"
                  data-testid="kds-wakelock-toggle"
                  class="kds-focusable flex h-10 w-full items-center justify-between rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-3 text-sm font-semibold text-[var(--kds-text-primary)] hover:bg-[var(--kds-card-elevated)] disabled:cursor-not-allowed disabled:opacity-60"
                  :aria-pressed="ui.wakeLockEnabled"
                  :disabled="!ui.wakeLockSupported"
                  @click="toggleWakeLock"
                >
                  <span>{{ ui.wakeLockEnabled ? 'Layar Tetap Menyala' : 'Layar Normal' }}</span>
                  <span class="text-[var(--kds-text-secondary)]">
                    {{ ui.wakeLockSupported ? (ui.wakeLockActive ? 'Aktif' : 'Siap') : 'Tidak didukung' }}
                  </span>
                </button>
              </div>

              <div>
                <p class="mb-1.5 text-sm font-semibold text-[var(--kds-text-secondary)]">Tema</p>
                <div class="grid grid-cols-2 gap-2">
                  <button
                    type="button"
                    data-testid="kds-theme-graphite"
                    class="kds-focusable h-10 rounded-lg border px-2 text-sm font-semibold"
                    :class="
                      ui.theme === 'graphite'
                        ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
                        : 'border-[var(--kds-border)] bg-[var(--kds-card)] text-[var(--kds-text-secondary)]'
                    "
                    :aria-pressed="ui.theme === 'graphite'"
                    @click="ui.setTheme('graphite')"
                  >
                    Gelap Graphite
                  </button>
                  <button
                    type="button"
                    data-testid="kds-theme-light"
                    class="kds-focusable h-10 rounded-lg border px-2 text-sm font-semibold"
                    :class="
                      ui.theme === 'light'
                        ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
                        : 'border-[var(--kds-border)] bg-[var(--kds-card)] text-[var(--kds-text-secondary)]'
                    "
                    :aria-pressed="ui.theme === 'light'"
                    @click="ui.setTheme('light')"
                  >
                    Terang
                  </button>
                </div>
              </div>

              <div>
                <p class="mb-1.5 text-sm font-semibold text-[var(--kds-text-secondary)]">
                  Kepadatan
                </p>
                <div class="grid grid-cols-3 gap-2">
                  <button
                    v-for="density in (['ringkas', 'standar', 'besar'] as const)"
                    :key="density"
                    type="button"
                    :data-testid="`kds-density-${density}`"
                    class="kds-focusable h-10 rounded-lg border px-2 text-sm font-semibold capitalize"
                    :class="
                      ui.density === density
                        ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
                        : 'border-[var(--kds-border)] bg-[var(--kds-card)] text-[var(--kds-text-secondary)]'
                    "
                    :aria-pressed="ui.density === density"
                    @click="ui.setDensity(density)"
                  >
                    {{ density }}
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <RouterLink
          v-if="!isKitchen"
          to="/home"
          data-testid="kds-back-to-pos"
          class="kds-focusable inline-flex h-9 items-center rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-3 text-sm font-bold text-[var(--kds-text-primary)] hover:bg-[var(--kds-card-elevated)]"
        >
          POS
        </RouterLink>
        <button
          type="button"
          data-testid="kds-logout-btn"
          class="kds-focusable inline-flex h-9 items-center rounded-lg border border-[var(--kds-danger-border)] bg-[var(--kds-danger-bg)] px-3 text-sm font-bold text-[var(--kds-danger-text)] hover:brightness-110"
          @click="handleLogout"
        >
          Keluar
        </button>
      </div>
    </header>

    <main class="flex min-h-0 flex-1 flex-col">
      <RouterView />
    </main>
  </div>
</template>
