<template>
  <div class="space-y-4">
    <div class="flex items-center justify-between">
      <h1 class="text-lg font-bold">Manajemen Outlet</h1>
      <button v-if="isAdmin" type="button" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface" @click="showCreate = true">
        Tambah Outlet
      </button>
    </div>

    <p v-if="errorMessage" class="rounded-xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error">
      {{ errorMessage }}
    </p>

    <div class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[10px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Kode</th>
            <th class="px-4 py-2">Nama</th>
            <th class="px-4 py-2">Zona Waktu</th>
            <th class="px-4 py-2">Status</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="outlet in store.outlets" :key="outlet.id" class="border-b border-custom-border/40">
            <td class="px-4 py-2 font-semibold">{{ outlet.code }}</td>
            <td class="px-4 py-2">{{ outlet.name }}</td>
            <td class="px-4 py-2">{{ outlet.timezone }}</td>
            <td class="px-4 py-2">{{ outlet.is_active ? 'Aktif' : 'Nonaktif' }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <div v-if="showCreate" class="fixed inset-0 z-[160] flex items-center justify-center bg-black/40 p-4">
      <div class="w-full max-w-md rounded-2xl bg-surface p-5 space-y-3">
        <h2 class="text-sm font-bold">Tambah Outlet</h2>
        <input v-model="form.code" placeholder="Kode (OUTLET-02)" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
        <input v-model="form.name" placeholder="Nama outlet" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
        <input v-model="form.timezone" placeholder="Asia/Jakarta" class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs" />
        <div class="flex gap-2">
          <button type="button" class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface" @click="create">Simpan</button>
          <button type="button" class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold" @click="showCreate = false">Batal</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { outletApi } from '@/features/outlet/api/outletApi';
import type { OutletDetail } from '@shared/types/outlet';

const authStore = useAuthStore();
const store = useActiveOutletStore();
const isAdmin = authStore.user?.role === 'admin';

const showCreate = ref(false);
const errorMessage = ref<string | null>(null);
const form = ref({ code: '', name: '', timezone: 'Asia/Jakarta' });

const load = async (): Promise<void> => {
  try {
    const res = await outletApi.list();
    const items = (res.data?.data ?? []) as OutletDetail[];
    store.setOutlets(items.map((o) => ({
      id: o.id,
      code: o.code,
      name: o.name,
      timezone: o.timezone,
      is_active: o.is_active,
      is_primary: false,
    })));
  } catch (e) {
    // ignore
  }
};

const create = async (): Promise<void> => {
  try {
    await outletApi.create(form.value);
    showCreate.value = false;
    form.value = { code: '', name: '', timezone: 'Asia/Jakarta' };
    await load();
  } catch (e) {
    // ignore
  }
};

onMounted(load);
</script>
EOF
echo done