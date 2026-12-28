<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import QRCode from 'qrcode'

const props = defineProps<{
  open: boolean
  tableLabel: string
  publicUrl: string
  issuedAt: string | null
}>()

const emit = defineEmits<{
  close: []
}>()

const qrDataUrl = ref<string | null>(null)
const isGenerating = ref(false)
const qrError = ref<string | null>(null)
const copied = ref<'url' | 'token' | null>(null)
let copyTimer: ReturnType<typeof setTimeout> | null = null
let activePrintFrame: HTMLIFrameElement | null = null
let printCleanupTimer: ReturnType<typeof setTimeout> | null = null

const escapeHtml = (value: string): string =>
  value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')

const cleanupPrintFrame = (): void => {
  if (printCleanupTimer !== null) {
    clearTimeout(printCleanupTimer)
    printCleanupTimer = null
  }
  if (activePrintFrame !== null) {
    activePrintFrame.remove()
    activePrintFrame = null
  }
}

const fileName = computed<string>(() => {
  const safeTable = props.tableLabel
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-|-$/g, '')
  return `qr-self-order-${safeTable || 'meja'}.png`
})

const renderQr = async (): Promise<void> => {
  qrDataUrl.value = null
  qrError.value = null
  if (!props.open || !props.publicUrl) return

  isGenerating.value = true
  try {
    qrDataUrl.value = await QRCode.toDataURL(props.publicUrl, {
      width: 360,
      margin: 2,
      errorCorrectionLevel: 'M',
    })
  } catch {
    qrError.value = 'Gagal membuat gambar QR. Salin tautan di bawah sebagai cadangan.'
  } finally {
    isGenerating.value = false
  }
}

watch(
  () => [props.open, props.publicUrl],
  () => {
    void renderQr()
  },
  { immediate: true },
)

const close = (): void => {
  qrDataUrl.value = null
  copied.value = null
  emit('close')
}

const copyText = async (value: string, field: 'url' | 'token'): Promise<void> => {
  if (typeof navigator === 'undefined' || !navigator.clipboard) return
  try {
    await navigator.clipboard.writeText(value)
    copied.value = field
    if (copyTimer !== null) clearTimeout(copyTimer)
    copyTimer = setTimeout(() => {
      copied.value = null
    }, 1800)
  } catch {
    copied.value = null
  }
}

const downloadQr = (): void => {
  if (!qrDataUrl.value) return
  const link = document.createElement('a')
  link.href = qrDataUrl.value
  link.download = fileName.value
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
}

const printQr = (): void => {
  if (!qrDataUrl.value) return
  cleanupPrintFrame()

  const frame = document.createElement('iframe')
  frame.style.position = 'fixed'
  frame.style.right = '0'
  frame.style.bottom = '0'
  frame.style.width = '0'
  frame.style.height = '0'
  frame.style.border = '0'
  frame.setAttribute('aria-hidden', 'true')
  document.body.appendChild(frame)
  activePrintFrame = frame

  const win = frame.contentWindow
  const doc = win?.document
  if (!win || !doc) {
    cleanupPrintFrame()
    return
  }

  const safeLabel = escapeHtml(props.tableLabel)
  const safeUrl = escapeHtml(props.publicUrl)
  const safeQr = escapeHtml(qrDataUrl.value)
  const safeWarning = escapeHtml(
    'QR dan token ini hanya ditampilkan sekali. Jangan bagikan tautan ini kepada orang lain.',
  )

  doc.open()
  doc.write(`<!doctype html>
<html>
<head>
<meta charset="utf-8" />
<title>QR Self Order ${safeLabel}</title>
<style>
  body { font-family: system-ui, sans-serif; text-align: center; padding: 32px; color: #222; }
  h1 { font-size: 22px; margin: 0 0 6px; }
  p { font-size: 12px; margin: 0 0 18px; word-break: break-all; }
  img { width: 320px; height: 320px; }
  .warning { margin-top: 18px; color: #7a5c00; font-weight: 600; }
</style>
</head>
<body>
  <h1>Self Order ${safeLabel}</h1>
  <p>Pindai QR untuk melihat menu dan memesan.</p>
  <img src="${safeQr}" alt="QR Self Order ${safeLabel}" />
  <p>${safeUrl}</p>
  <p class="warning">${safeWarning}</p>
</body>
</html>`)
  doc.close()

  const handleAfterPrint = (): void => {
    cleanupPrintFrame()
  }
  win.addEventListener('afterprint', handleAfterPrint, { once: true })
  printCleanupTimer = setTimeout(handleAfterPrint, 5000)

  win.focus()
  win.print()
}

onBeforeUnmount(() => {
  if (copyTimer !== null) clearTimeout(copyTimer)
  cleanupPrintFrame()
})
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="qr-token-modal-title"
      data-testid="qr-token-modal"
      @click.self="close"
    >
      <div class="w-full max-w-md overflow-hidden rounded-3xl bg-surface shadow-2xl">
        <header
          class="flex items-start justify-between gap-3 border-b border-custom-border px-5 py-4"
        >
          <div>
            <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-text-secondary">
              QR Meja
            </p>
            <h2 id="qr-token-modal-title" class="text-lg font-black text-text-primary">
              {{ tableLabel }}
            </h2>
          </div>
          <button
            type="button"
            class="flex h-9 w-9 items-center justify-center rounded-full border border-custom-border text-text-secondary hover:bg-background"
            aria-label="Tutup modal QR"
            data-testid="qr-token-close"
            @click="close"
          >
            <svg
              class="h-4 w-4"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2.5"
              aria-hidden="true"
            >
              <path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" />
            </svg>
          </button>
        </header>

        <div class="space-y-4 px-5 py-5">
          <div
            class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
          >
            QR dan token ini hanya ditampilkan sekali. Setelah modal ditutup, token tidak dapat
            dilihat lagi — buat ulang QR (QR lama otomatis dicabut) jika perlu.
          </div>

          <div
            class="flex min-h-[260px] items-center justify-center rounded-3xl border border-custom-border bg-white p-4"
            data-testid="qr-token-preview"
          >
            <div v-if="isGenerating" class="text-sm text-text-secondary">Membuat QR...</div>
            <p v-else-if="qrError" class="text-sm font-semibold text-error">{{ qrError }}</p>
            <img v-else-if="qrDataUrl" :src="qrDataUrl" alt="QR Self Order" class="h-64 w-64" />
          </div>

          <div>
            <p class="text-[10px] font-bold uppercase tracking-wide text-text-secondary">
              Tautan publik
            </p>
            <p
              class="mt-1 break-all rounded-2xl bg-background px-3 py-2 font-mono text-[11px] text-text-primary"
              data-testid="qr-token-url"
            >
              {{ publicUrl }}
            </p>
          </div>

          <p v-if="issuedAt" class="text-[11px] text-text-secondary">
            Dibuat: {{ new Date(issuedAt).toLocaleString('id-ID') }}
          </p>

          <div class="grid grid-cols-2 gap-2">
            <button
              type="button"
              class="rounded-xl border border-custom-border bg-surface px-3 py-2.5 text-xs font-bold text-text-primary hover:bg-background disabled:opacity-50"
              :disabled="!qrDataUrl"
              data-testid="qr-token-copy"
              @click="copyText(publicUrl, 'url')"
            >
              {{ copied === 'url' ? 'Tersalin!' : 'Salin Link' }}
            </button>
            <button
              type="button"
              class="rounded-xl border border-custom-border bg-surface px-3 py-2.5 text-xs font-bold text-text-primary hover:bg-background disabled:opacity-50"
              :disabled="!qrDataUrl"
              data-testid="qr-token-download"
              @click="downloadQr"
            >
              Unduh PNG
            </button>
            <button
              type="button"
              class="rounded-xl bg-primary px-3 py-2.5 text-xs font-bold text-surface disabled:opacity-50"
              :disabled="!qrDataUrl"
              data-testid="qr-token-print"
              @click="printQr"
            >
              Cetak QR
            </button>
            <button
              type="button"
              class="rounded-xl border border-custom-border bg-surface px-3 py-2.5 text-xs font-bold text-text-secondary hover:bg-background"
              @click="close"
            >
              Tutup
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>
