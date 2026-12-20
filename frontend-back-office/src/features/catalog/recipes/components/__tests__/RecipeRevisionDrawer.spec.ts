import { describe, it, expect, beforeEach, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import RecipeRevisionDrawer from '../RecipeRevisionDrawer.vue';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { unitApi } from '@/features/inventory/units/api/unitApi';
import type {
  RecipeRevisionDetail,
  RecipeRevisionListItem,
} from '@/features/catalog/recipes/types/recipe';

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getVariantRevisions: vi.fn(),
    getVariantRevision: vi.fn(),
  },
}));

vi.mock('@/features/inventory/units/api/unitApi', () => ({
  unitApi: {
    getUnits: vi.fn(),
  },
}));

vi.mock('@/features/inventory/materials/composables/useMaterialOptions', () => ({
  useMaterialOptions: () => ({
    options: {
      value: [
        { value: 1, label: 'Beras', sku: 'BERAS-01' },
        { value: 2, label: 'Telur', sku: 'TELUR-01' },
        { value: 3, label: 'Minyak', sku: 'MINYAK-01' },
      ],
    },
    load: vi.fn(),
  }),
}));

const revision = (overrides: Partial<RecipeRevisionListItem> = {}): RecipeRevisionListItem => ({
  id: 22,
  version: 2,
  change_type: 'update',
  reason: 'Koreksi porsi',
  changed_by: 2,
  changed_by_name: 'Manajer',
  source_version: null,
  created_at: '2026-12-20T10:00:00+00:00',
  ...overrides,
});

const revisionDetail = (overrides: Partial<RecipeRevisionDetail> = {}): RecipeRevisionDetail => ({
  ...revision(),
  source_variant_id: null,
  items_snapshot: [
    {
      raw_material_id: 1,
      unit_id: 5,
      net_qty: '2.0000',
      yield_percent: '100.00',
      net_qty_base: '2000.0000',
      gross_qty_base: '2000.0000',
    },
  ],
  diff: {
    added: [{ raw_material_id: 3, unit_id: 6, net_qty: '10.0000' }],
    removed: [{ raw_material_id: 2, unit_id: 6, net_qty: '5.0000' }],
    changed: [
      {
        raw_material_id: 1,
        unit_id: 5,
        net_qty: '2.0000',
        previous_unit_id: 5,
        previous_net_qty: '1.0000',
      },
    ],
  },
  ...overrides,
});

const mountDrawer = () => {
  const pinia = createPinia();
  setActivePinia(pinia);

  return mount(RecipeRevisionDrawer, {
    props: {
      isOpen: false,
      variantId: 10,
      variantLabel: 'Nasi Goreng · Regular',
    },
    global: {
      plugins: [pinia],
      stubs: { Teleport: true, Transition: false },
    },
  });
};

const openDrawer = async (wrapper: ReturnType<typeof mountDrawer>) => {
  await wrapper.setProps({ isOpen: true });
  await flushPromises();
};

const buttonByText = (wrapper: ReturnType<typeof mountDrawer>, text: string) =>
  wrapper.findAll('button').find((button) => button.text().includes(text));

describe('RecipeRevisionDrawer.vue', () => {
  beforeEach(() => {
    vi.clearAllMocks();

    vi.mocked(unitApi.getUnits).mockResolvedValue({
      data: {
        data: [
          { id: 5, code: 'KG', name: 'Kilogram' },
          { id: 6, code: 'G', name: 'Gram' },
        ],
      },
    } as never);

    vi.mocked(recipeApi.getVariantRevisions).mockResolvedValue({
      data: {
        data: [revision(), revision({ id: 21, version: 1, change_type: 'create', reason: 'Awal' })],
        meta: { current_page: 1, last_page: 2, per_page: 15, total: 20 },
      },
    } as never);

    vi.mocked(recipeApi.getVariantRevision).mockResolvedValue({
      data: { data: revisionDetail() },
    } as never);
  });

  it('loads the history when opened and shows the latest revision', async () => {
    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    expect(recipeApi.getVariantRevisions).toHaveBeenCalledWith(10, { page: 1 });
    expect(recipeApi.getVariantRevision).toHaveBeenCalledWith(10, 22);
    expect(wrapper.text()).toContain('Riwayat Revisi');
    expect(wrapper.text()).toContain('Nasi Goreng · Regular');
    expect(wrapper.text()).toContain('v2');
    expect(wrapper.text()).toContain('Manajer');
    expect(wrapper.text()).toContain('Koreksi porsi');
    expect(wrapper.text()).toContain('20 revisi');
  });

  it('labels every diff group with text next to the colour', async () => {
    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    expect(wrapper.text()).toContain('Ditambah');
    expect(wrapper.text()).toContain('Dihapus');
    expect(wrapper.text()).toContain('Diubah');

    // Material names and unit codes are resolved for ids from the payload.
    expect(wrapper.text()).toContain('Beras');
    expect(wrapper.text()).toContain('Telur');
    expect(wrapper.text()).toContain('Minyak');
    expect(wrapper.text()).toContain('dari 1 KG');
    expect(wrapper.text()).toContain('menjadi 2 KG');
  });

  it('renders the rupiah-free snapshot table', async () => {
    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    expect(wrapper.text()).toContain('Snapshot komposisi (1 baris)');
    expect(wrapper.findAll('th').map((th) => th.text())).toEqual(
      expect.arrayContaining(['Bahan', 'Jumlah', 'Yield', 'Netto basis', 'Bruto basis']),
    );
    expect(wrapper.find('table').text()).toContain('Beras');
  });

  it('offers no write action', async () => {
    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    const buttonLabels = wrapper.findAll('button').map((button) => button.text());
    expect(buttonLabels.join(' ')).not.toMatch(/Simpan|Kosongkan|Salin|Tambah|Hapus/);
  });

  it('paginates with explicit previous / next buttons', async () => {
    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    expect(buttonByText(wrapper, 'Sebelumnya')!.attributes('disabled')).toBeDefined();

    vi.mocked(recipeApi.getVariantRevisions).mockResolvedValueOnce({
      data: {
        data: [revision({ id: 5, version: 1 })],
        meta: { current_page: 2, last_page: 2, per_page: 15, total: 20 },
      },
    } as never);

    await buttonByText(wrapper, 'Berikutnya')!.trigger('click');
    await flushPromises();

    expect(recipeApi.getVariantRevisions).toHaveBeenCalledWith(10, { page: 2 });
    expect(wrapper.text()).toContain('2/2');
  });

  it('shows the empty state when the variant has no revisions', async () => {
    vi.mocked(recipeApi.getVariantRevisions).mockResolvedValueOnce({
      data: { data: [], meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 } },
    } as never);

    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    expect(wrapper.text()).toContain('Belum ada revisi');
  });

  it('shows a list error and retries', async () => {
    vi.mocked(recipeApi.getVariantRevisions).mockRejectedValueOnce({
      response: { status: 500, data: { message: 'Server error.' } },
    });

    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    expect(wrapper.text()).toContain('Riwayat gagal dimuat.');
    expect(wrapper.text()).toContain('Server error.');

    await buttonByText(wrapper, 'Coba lagi')!.trigger('click');
    await flushPromises();

    expect(recipeApi.getVariantRevisions).toHaveBeenCalledTimes(2);
    expect(wrapper.text()).toContain('Koreksi porsi');
  });

  it('closes through the header button', async () => {
    const wrapper = mountDrawer();
    await openDrawer(wrapper);

    await wrapper.find('button[aria-label="Tutup riwayat revisi"]').trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
