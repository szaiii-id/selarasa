<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { isTerminalIntentStatus, usePublicPayStore } from '@/features/public-pay/stores/publicPayStore';
import type { PublicPayChannelOption, RemotePaymentMethod } from '@shared/types/payment';

defineOptions({ name: 'PublicPayLinkPage' });

const route = useRoute();
const store = usePublicPayStore();

const token = computed<string>(() => {
  const value = route.params.token;
  return Array.isArray(value) ? value[0] ?? '' : value ?? '';
});

const selectedProviders = ref<Partial<Record<RemotePaymentMethod, string>>>({});
const copiedField = ref<string | null>(null);
const nowMs = ref(Date.now());

let clockTimer: ReturnType<typeof setInterval> | null = null;
let pollTimer: ReturnType<typeof setInterval> | null = null;

const METHOD_LABELS: Record<RemotePaymentMethod, string> = {
  va: 'Transfer Virtual Account',
  ewallet: 'E-Wallet',
  card_3ds: 'Kartu Kredit / Debit',
};

const PROVIDER_LABELS: Record<string, string> = {
  bca: 'BCA',
  bni: 'BNI',
  bri: 'BRI',
  permata: 'Permata',
  mandiri: 'Mandiri',
  gopay: 'GoPay',
  shopeepay: 'ShopeePay',
};

const methodLabel = (method: RemotePaymentMethod): string => METHOD_LABELS[method] ?? method;

const providerLabel = (code: string): string => PROVIDER_LABELS[code] ?? code.toUpperCase();

const formatMoney = (value: string | null): string => {
  if (!value) return '—';
  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return value;
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 2,
  }).format(numeric);
};

const formatDateTime = (value: string | null): string => {
  if (!value) return '—';
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleString('id-ID');
};

const payloadString = (key: string): string | null => {
  const payload = store.activeIntent?.instruction_payload;
  if (!payload || typeof payload !== 'object') return null;
  const value = payload[key];
  return typeof value === 'string' && value.trim() !== '' ? value : null;
};

const payloadUrl = (key: string): string | null => {
  const value = payloadString(key);
  if (!value) return null;
  try {
    const parsed = new URL(value);
    return ['http:', 'https:'].includes(parsed.protocol) ? value : null;
  } catch {
    return null;
  }
};

const vaNumber = computed(() => payloadString('va_number'));
const billerCode = computed(() => payloadString('biller_code'));
const billKey = computed(() => payloadString('bill_key'));
const bankCode = computed(() => payloadString('bank') ?? store.activeIntent?.channel_provider ?? '');
const deeplinkUrl = computed(() => payloadUrl('deeplink_url'));
const qrUrl = computed(() => payloadUrl('qr_url'));
const redirectUrl = computed(() => payloadUrl('redirect_url'));

const linkStatus = computed(() => store.link?.status ?? null);
const intentStatus = computed(() => store.activeIntent?.status ?? null);

const isPending = computed(() =>
  intentStatus.value !== null && ['pending', 'pending_review'].includes(intentStatus.value),
);

const isExpiredLink = computed(() => linkStatus.value === 'expired');
const isCancelledLink = computed(() => linkStatus.value === 'cancelled');
const isPaidLink = computed(() => linkStatus.value === 'paid');

const canPickChannel = computed(
  () =>
    linkStatus.value === 'active'
    && (!store.activeIntent || (intentStatus.value !== null && isTerminalIntentStatus(intentStatus.value))),
);

const expiryIso = computed(
  () => store.activeIntent?.provider_expires_at
    ?? store.activeIntent?.expires_at
    ?? store.link?.expires_at
    ?? null,
);

const countdownLabel = computed(() => {
  if (!expiryIso.value) return '—';
  const target = new Date(expiryIso.value).getTime();
  if (Number.isNaN(target)) return '—';
  const remainingSeconds = Math.max(0, Math.floor((target - nowMs.value) / 1000));
  const minutes = Math.floor(remainingSeconds / 60);
  const seconds = remainingSeconds % 60;
  return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
});

const statusLabel = computed(() => {
  const status = intentStatus.value;
  if (status === 'pending') return 'Menunggu pembayaran';
  if (status === 'pending_review') return 'Sedang ditinjau';
  if (status === 'captured' || status === 'settled') return 'Pembayaran berhasil';
  if (status === 'failed') return 'Pembayaran gagal';
  if (status === 'expired') return 'Sesi kedaluwarsa';
  if (status === 'cancelled') return 'Sesi dibatalkan';
  return 'Pilih metode pembayaran';
});

const statusTone = computed(() => {
  const status = intentStatus.value;
  if (status === 'pending_review') return 'bg-warning/10 text-warning border-warning/30';
  if (status === 'failed' || status === 'expired' || status === 'cancelled') {
    return 'bg-error/10 text-error border-error/30';
  }
  if (status === 'captured' || status === 'settled') {
    return 'bg-success/10 text-success border-success/30';
  }
  return 'bg-primary/10 text-primary border-primary/30';
});

const selectedProviderFor = (channel: PublicPayChannelOption): string | null => {
  const chosen = selectedProviders.value[channel.method];
  if (chosen) return chosen;
  return channel.providers[0]?.code ?? null;
};

const syncProviderDefaults = (): void => {
  const channels = store.link?.channels ?? [];
  const next: Partial<Record<RemotePaymentMethod, string>> = { ...selectedProviders.value };
  for (const channel of channels) {
    if (channel.providers.length > 0 && !next[channel.method]) {
      next[channel.method] = channel.providers[0]?.code;
    }
  }
  selectedProviders.value = next;
};

const syncPolling = (): void => {
  const shouldPoll = store.link?.status === 'active' && isPending.value;
  if (shouldPoll && pollTimer === null) {
    pollTimer = setInterval(() => {
      void store.refreshActiveIntent(token.value);
    }, 3000);
    return;
  }
  if (!shouldPoll && pollTimer !== null) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
};

const startChannel = async (channel: PublicPayChannelOption): Promise<void> => {
  if (!canPickChannel.value || store.isSubmitting) return;
  copiedField.value = null;
  await store.startChannel(
    token.value,
    channel.method,
    selectedProviderFor(channel),
  );
  syncPolling();
};

const refreshStatus = async (): Promise<void> => {
  if (store.activeIntent) {
    await store.refreshActiveIntent(token.value);
  } else {
    await store.loadLink(token.value);
  }
  syncPolling();
};

const cancelIntent = async (): Promise<void> => {
  if (store.isSubmitting) return;
  await store.cancelActiveIntent(token.value);
  syncPolling();
};

const chooseAnotherChannel = async (): Promise<void> => {
  await store.clearActiveIntent(token.value);
  syncPolling();
};

const copyValue = async (field: string, value: string | null): Promise<void> => {
  if (!value || typeof navigator === 'undefined' || !navigator.clipboard) return;
  try {
    await navigator.clipboard.writeText(value);
    copiedField.value = field;
    window.setTimeout(() => {
      if (copiedField.value === field) copiedField.value = null;
    }, 1800);
  } catch {
    copiedField.value = null;
  }
};

const load = async (): Promise<void> => {
  if (!token.value) return;
  store.reset();
  const ok = await store.loadLink(token.value);
  if (ok) {
    syncProviderDefaults();
    nowMs.value = Date.now();
  }
  syncPolling();
};

watch(
  () => store.link,
  () => {
    syncProviderDefaults();
    syncPolling();
  },
);

watch(
  () => store.activeIntent?.status,
  () => {
    syncPolling();
  },
);

watch(token, () => {
  void load();
});

onMounted(() => {
  nowMs.value = Date.now();
  clockTimer = setInterval(() => {
    nowMs.value = Date.now();
  }, 1000);
  void load();
});

onBeforeUnmount(() => {
  if (clockTimer !== null) clearInterval(clockTimer);
  if (pollTimer !== null) clearInterval(pollTimer);
  clockTimer = null;
  pollTimer = null;
  store.reset();
});
</script>

<template>
  <div
    data-testid="public-pay-page"
    class="min-h-screen bg-background px-4 py-6 sm:py-10 text-text-primary"
  >
    <div class="mx-auto flex w-full max-w-xl flex-col gap-5">
      <header class="flex items-center justify-between gap-3">
        <div class="flex items-center gap-2.5">
          <span class="inline-flex h-10 w-10 items-center justify-center rounded-2xl bg-primary text-surface shadow-sm">
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M18 8h1a4 4 0 010 8h-1" />
              <path d="M2 8h16v9a4 4 0 01-4 4H6a4 4 0 01-4-4V8z" />
              <path d="M6 1v3M10 1v3M14 1v3" />
            </svg>
          </span>
          <div>
            <p class="text-[10px] font-bold uppercase tracking-[0.2em] text-text-secondary">SelaRasa</p>
            <p class="text-sm font-bold">Halaman Pembayaran</p>
          </div>
        </div>
        <span
          v-if="store.link"
          class="rounded-full border px-3 py-1 text-[10px] font-bold uppercase tracking-wide"
          :class="{
            'border-success/30 bg-success/10 text-success': linkStatus === 'paid',
            'border-warning/30 bg-warning/10 text-warning': linkStatus === 'active',
            'border-error/30 bg-error/10 text-error': linkStatus === 'expired' || linkStatus === 'cancelled',
          }"
          data-testid="link-status-badge"
        >
          {{ linkStatus === 'active' ? 'Aktif' : linkStatus === 'paid' ? 'Lunas' : linkStatus === 'expired' ? 'Kedaluwarsa' : 'Dibatalkan' }}
        </span>
      </header>

      <p
        v-if="store.errorMessage"
        role="alert"
        data-testid="public-pay-error"
        class="rounded-2xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
      >
        {{ store.errorMessage }}
      </p>

      <section
        v-if="store.isLoading && !store.link"
        class="rounded-3xl border border-custom-border bg-surface p-8 text-center text-sm text-text-secondary"
        aria-live="polite"
      >
        Memuat tagihan…
      </section>

      <template v-else-if="store.link">
        <section class="rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
          <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-text-secondary">Total Tagihan</p>
          <p class="mt-1 text-3xl font-black tabular-nums text-text-primary" data-testid="pay-amount">
            {{ formatMoney(store.link.amount) }}
          </p>
          <div class="mt-4 grid gap-2 text-xs text-text-secondary sm:grid-cols-2">
            <p v-if="store.link.outlet.name">
              <span class="font-semibold text-text-primary">Outlet:</span> {{ store.link.outlet.name }}
            </p>
            <p v-if="store.link.order.order_number">
              <span class="font-semibold text-text-primary">No. Pesanan:</span> {{ store.link.order.order_number }}
            </p>
            <p v-if="store.link.customer_label">
              <span class="font-semibold text-text-primary">Pelanggan:</span> {{ store.link.customer_label }}
            </p>
            <p>
              <span class="font-semibold text-text-primary">Berlaku sampai:</span> {{ formatDateTime(store.link.expires_at) }}
            </p>
          </div>
        </section>

        <section
          v-if="isPaidLink"
          data-testid="pay-paid-state"
          class="rounded-3xl border border-success/30 bg-success/10 p-6 text-center"
        >
          <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-success text-surface">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M20 6L9 17l-5-5" />
            </svg>
          </div>
          <h2 class="mt-3 text-lg font-black text-success">Pembayaran Berhasil</h2>
          <p class="mt-1 text-xs text-text-secondary">
            Pembayaran sudah diterima. Terima kasih! Waktu bayar: {{ formatDateTime(store.link.paid_at) }}
          </p>
        </section>

        <section
          v-else-if="isExpiredLink || isCancelledLink"
          data-testid="pay-unavailable-state"
          class="rounded-3xl border border-error/30 bg-error/5 p-6 text-center"
        >
          <h2 class="text-lg font-black text-error">
            {{ isExpiredLink ? 'Link Kedaluwarsa' : 'Link Dibatalkan' }}
          </h2>
          <p class="mt-1 text-xs text-text-secondary">
            {{
              isExpiredLink
                ? 'Batas waktu pembayaran sudah lewat. Silakan minta link baru ke staf.'
                : (store.link.cancel_reason ?? 'Link pembayaran ini sudah dibatalkan oleh staf.')
            }}
          </p>
        </section>

        <template v-else>
          <section
            v-if="store.activeIntent"
            data-testid="pay-instructions"
            class="rounded-3xl border border-custom-border bg-surface p-6 shadow-sm"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-text-secondary">Sesi Pembayaran</p>
                <h2 class="mt-0.5 text-base font-black">{{ methodLabel(store.activeIntent.payment_method) }}</h2>
              </div>
              <span
                class="rounded-full border px-2.5 py-1 text-[10px] font-bold uppercase"
                :class="statusTone"
                data-testid="pay-status"
              >
                {{ statusLabel }}
              </span>
            </div>

            <p
              v-if="isPending"
              class="mt-4 rounded-2xl bg-background px-4 py-3 text-center text-sm font-bold tabular-nums text-text-primary"
              data-testid="pay-countdown"
            >
              Sisa waktu <span class="text-primary">{{ countdownLabel }}</span>
            </p>

            <div v-if="intentStatus === 'pending_review'" class="mt-4 rounded-2xl border border-warning/30 bg-warning/10 p-4 text-xs text-warning">
              Pembayaran kartu sedang ditinjau oleh sistem keamanan (FDS). Jangan tutup halaman ini; status akan diperbarui otomatis.
            </div>

            <div v-if="intentStatus === 'pending' && store.activeIntent.payment_method === 'va'" class="mt-4 space-y-3">
              <div class="rounded-2xl border border-custom-border bg-background/70 p-4">
                <p class="text-[10px] font-bold uppercase tracking-wide text-text-secondary">Bank</p>
                <p class="mt-1 text-sm font-black">{{ providerLabel(bankCode) }}</p>
              </div>
              <div v-if="vaNumber" class="rounded-2xl border border-custom-border bg-background/70 p-4">
                <p class="text-[10px] font-bold uppercase tracking-wide text-text-secondary">Nomor Virtual Account</p>
                <div class="mt-1 flex flex-wrap items-center justify-between gap-2">
                  <p class="font-mono text-lg font-black tracking-wide" data-testid="va-number">{{ vaNumber }}</p>
                  <button
                    type="button"
                    class="rounded-xl border border-primary/30 bg-primary/10 px-3 py-1.5 text-[11px] font-bold text-primary"
                    @click="copyValue('va', vaNumber)"
                  >
                    {{ copiedField === 'va' ? 'Tersalin ✓' : 'Salin' }}
                  </button>
                </div>
              </div>
              <div v-if="billerCode && billKey" class="rounded-2xl border border-custom-border bg-background/70 p-4">
                <p class="text-[10px] font-bold uppercase tracking-wide text-text-secondary">Mandiri Bill Payment</p>
                <div class="mt-2 grid gap-2 text-sm">
                  <div class="flex items-center justify-between gap-2">
                    <span class="text-text-secondary">Biller Code</span>
                    <span class="font-mono font-bold" data-testid="va-biller-code">{{ billerCode }}</span>
                  </div>
                  <div class="flex items-center justify-between gap-2">
                    <span class="text-text-secondary">Bill Key</span>
                    <span class="font-mono font-bold" data-testid="va-bill-key">{{ billKey }}</span>
                  </div>
                </div>
                <button
                  type="button"
                  class="mt-3 w-full rounded-xl border border-primary/30 bg-primary/10 px-3 py-2 text-[11px] font-bold text-primary"
                  @click="copyValue('bill', `${billerCode}${billKey}`)"
                >
                  {{ copiedField === 'bill' ? 'Tersalin ✓' : 'Salin Biller + Bill Key' }}
                </button>
              </div>
              <p class="text-xs leading-relaxed text-text-secondary">
                Transfer tepat sesuai nominal ke nomor Virtual Account di atas sebelum waktu habis.
              </p>
            </div>

            <div v-if="intentStatus === 'pending' && store.activeIntent.payment_method === 'ewallet'" class="mt-4 space-y-3">
              <p class="text-xs text-text-secondary">
                Buka aplikasi {{ providerLabel(store.activeIntent.channel_provider ?? '') }} lalu selesaikan pembayaran.
              </p>
              <div v-if="qrUrl" class="flex justify-center rounded-2xl border border-custom-border bg-white p-4">
                <img :src="qrUrl" alt="Kode QR e-wallet" class="h-52 w-52 object-contain" />
              </div>
              <a
                v-if="deeplinkUrl"
                :href="deeplinkUrl"
                target="_blank"
                rel="noopener noreferrer"
                data-testid="ewallet-deeplink"
                class="block w-full rounded-2xl bg-primary px-4 py-3 text-center text-sm font-bold text-surface shadow-sm"
              >
                Buka {{ providerLabel(store.activeIntent.channel_provider ?? '') }}
              </a>
            </div>

            <div v-if="intentStatus === 'pending' && store.activeIntent.payment_method === 'card_3ds'" class="mt-4 space-y-3">
              <p class="text-xs leading-relaxed text-text-secondary">
                Lanjutkan ke halaman aman penyedia untuk memasukkan data kartu dan menyelesaikan verifikasi 3DS. Data kartu tidak melewati SelaRasa.
              </p>
              <a
                v-if="redirectUrl"
                :href="redirectUrl"
                target="_blank"
                rel="noopener noreferrer"
                data-testid="card-redirect"
                class="block w-full rounded-2xl bg-primary px-4 py-3 text-center text-sm font-bold text-surface shadow-sm"
              >
                Lanjutkan Pembayaran Kartu
              </a>
            </div>

            <div v-if="store.activeIntent && store.activeIntent.masked_card" class="mt-4 rounded-2xl border border-custom-border bg-background/70 p-4 text-xs">
              <p class="font-semibold">Kartu: {{ store.activeIntent.masked_card }}</p>
              <p class="mt-0.5 text-text-secondary">
                {{ store.activeIntent.card_bank ?? store.activeIntent.card_type ?? '' }}
                <span v-if="store.activeIntent.approval_code"> · Approval {{ store.activeIntent.approval_code }}</span>
              </p>
            </div>

            <p
              v-if="intentStatus === 'failed'"
              class="mt-4 rounded-2xl border border-error/30 bg-error/5 p-4 text-xs text-error"
            >
              Pembayaran gagal ({{ store.activeIntent.failure_reason ?? 'provider_failed' }}). Silakan pilih metode lain.
            </p>
            <p
              v-else-if="intentStatus === 'expired'"
              class="mt-4 rounded-2xl border border-warning/30 bg-warning/10 p-4 text-xs text-warning"
            >
              Sesi pembayaran kedaluwarsa. Pilih metode lain untuk membuat sesi baru.
            </p>
            <p
              v-else-if="intentStatus === 'cancelled'"
              class="mt-4 rounded-2xl border border-custom-border bg-background p-4 text-xs text-text-secondary"
            >
              Sesi pembayaran dibatalkan. Pilih metode lain untuk mencoba lagi.
            </p>

            <div class="mt-5 flex flex-wrap gap-2">
              <button
                v-if="isPending"
                type="button"
                data-testid="refresh-status-btn"
                :disabled="store.isSubmitting"
                class="flex-1 rounded-xl border border-custom-border bg-surface px-4 py-2.5 text-xs font-bold text-text-primary disabled:opacity-50"
                @click="refreshStatus"
              >
                Periksa Status
              </button>
              <button
                v-if="isPending"
                type="button"
                data-testid="cancel-intent-btn"
                :disabled="store.isSubmitting"
                class="flex-1 rounded-xl border border-error/30 bg-error/5 px-4 py-2.5 text-xs font-bold text-error disabled:opacity-50"
                @click="cancelIntent"
              >
                Batalkan Sesi
              </button>
              <button
                v-if="canPickChannel"
                type="button"
                data-testid="choose-again-btn"
                :disabled="store.isSubmitting"
                class="flex-1 rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface disabled:opacity-50"
                @click="chooseAnotherChannel"
              >
                Pilih Metode Lain
              </button>
            </div>
          </section>

          <section
            v-if="canPickChannel"
            data-testid="pay-channel-picker"
            class="rounded-3xl border border-custom-border bg-surface p-6 shadow-sm"
          >
            <h2 class="text-base font-black">Pilih Metode Pembayaran</h2>
            <p class="mt-1 text-xs text-text-secondary">
              Pembayaran diproses aman melalui penyedia gateway. Pilih salah satu metode yang tersedia.
            </p>

            <div v-if="store.link.channels.length === 0" class="mt-4 rounded-2xl border border-warning/30 bg-warning/10 p-4 text-xs text-warning">
              Belum ada metode pembayaran yang aktif untuk link ini. Hubungi staf outlet.
            </div>

            <div class="mt-4 space-y-3">
              <article
                v-for="channel in store.link.channels"
                :key="channel.method"
                class="rounded-2xl border border-custom-border bg-background/50 p-4"
                :data-testid="`channel-${channel.method}`"
              >
                <div class="flex items-start justify-between gap-3">
                  <div>
                    <h3 class="text-sm font-black">{{ methodLabel(channel.method) }}</h3>
                    <p class="mt-0.5 text-[11px] text-text-secondary">
                      {{
                        channel.method === 'va'
                          ? 'Nomor Virtual Account per bank, bayar dari mobile banking.'
                          : channel.method === 'ewallet'
                            ? 'Deeplink atau QR langsung ke aplikasi e-wallet.'
                            : 'Halaman aman 3DS untuk kartu kredit/debit.'
                      }}
                    </p>
                  </div>
                  <span class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary">
                    {{ channel.method === 'va' ? 'VA' : channel.method === 'ewallet' ? 'E-Wallet' : '3DS' }}
                  </span>
                </div>

                <div v-if="channel.providers.length > 0" class="mt-3 flex flex-wrap gap-2">
                  <button
                    v-for="provider in channel.providers"
                    :key="provider.code"
                    type="button"
                    class="rounded-xl border px-3 py-1.5 text-[11px] font-bold transition-colors"
                    :class="
                      selectedProviderFor(channel) === provider.code
                        ? 'border-primary bg-primary text-surface'
                        : 'border-custom-border bg-surface text-text-primary hover:border-primary/50'
                    "
                    :data-testid="`provider-${channel.method}-${provider.code}`"
                    @click="selectedProviders[channel.method] = provider.code"
                  >
                    {{ provider.label }}
                  </button>
                </div>

                <button
                  type="button"
                  :disabled="store.isSubmitting"
                  :data-testid="`start-channel-${channel.method}`"
                  class="mt-3 w-full rounded-xl bg-primary px-4 py-2.5 text-xs font-bold text-surface shadow-sm disabled:opacity-50"
                  @click="startChannel(channel)"
                >
                  {{ store.isSubmitting ? 'Menyiapkan…' : `Bayar dengan ${methodLabel(channel.method)}` }}
                </button>
              </article>
            </div>
          </section>
        </template>
      </template>

      <footer class="pt-2 text-center text-[10px] leading-relaxed text-text-secondary">
        <p>Pembayaran diproses oleh penyedia gateway berlisensi. SelaRasa tidak menyimpan data kartu Anda.</p>
      </footer>
    </div>
  </div>
</template>
