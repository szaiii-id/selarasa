import { computed, ref, toValue, watch, type MaybeRefOrGetter } from 'vue';
import { unitApi } from '@/features/inventory/units/api/unitApi';
import { getErrorMessage } from '@shared/utils/getErrorMessage';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';
import type { MovementType } from '@/features/inventory/types/inventory';
import { isAdjustmentType } from '../utils/movementTypeMeta';

/**
 * ==========================================
 * SATUAN VALID UNTUK BAHAN TERPILIH
 * ==========================================
 * Memuat GET /inventory/materials/{id}/units saat bahan berubah.
 * Permintaan lama diabaikan (race guard) supaya memilih bahan cepat
 * tidak menampilkan satuan milik bahan sebelumnya.
 */
export function useMaterialUnits(materialId: MaybeRefOrGetter<number | ''>) {
  const units = ref<MaterialUnitOption[]>([]);
  const isLoading = ref(false);
  const error = ref<string | null>(null);

  let requestToken = 0;

  const load = async (id: number): Promise<void> => {
    const token = ++requestToken;
    isLoading.value = true;
    error.value = null;

    try {
      const response = await unitApi.getMaterialUnits(id);
      if (token !== requestToken) return;
      units.value = (response.data.data ?? []) as MaterialUnitOption[];
    } catch (caught: unknown) {
      if (token !== requestToken) return;
      units.value = [];
      error.value = getErrorMessage(caught, 'Gagal memuat satuan bahan.');
    } finally {
      if (token === requestToken) isLoading.value = false;
    }
  };

  watch(
    () => toValue(materialId),
    (id) => {
      // Selalu batalkan permintaan sebelumnya, bahkan saat bahan dikosongkan.
      requestToken++;
      units.value = [];
      error.value = null;
      isLoading.value = false;
      if (typeof id === 'number' && id > 0) void load(id);
    },
    { immediate: true },
  );

  const baseUnit = computed<MaterialUnitOption | null>(
    () => units.value.find((unit) => unit.is_base_unit) ?? null,
  );

  const defaultPurchaseUnit = computed<MaterialUnitOption | null>(
    () => units.value.find((unit) => unit.is_default_purchase_unit) ?? null,
  );

  /**
   * Unit yang masuk akal dipilih pertama untuk sebuah tipe movement:
   * pembelian memakai default purchase unit, tipe lain memakai satuan dasar.
   */
  const resolveDefaultUnitId = (type: MovementType | ''): number | '' => {
    if (type === 'PURCHASE_IN') {
      const purchase = defaultPurchaseUnit.value;
      if (purchase) return purchase.id;
    }

    const base = baseUnit.value;
    if (base) return base.id;

    const first = units.value[0];
    return first ? first.id : '';
  };

  const unitById = computed<Map<number, MaterialUnitOption>>(
    () => new Map(units.value.map((unit) => [unit.id, unit])),
  );

  const findUnit = (id: number | ''): MaterialUnitOption | null =>
    typeof id === 'number' ? unitById.value.get(id) ?? null : null;

  const isSignedQuantity = (type: MovementType | ''): boolean =>
    type !== '' && isAdjustmentType(type);

  return {
    units,
    isLoading,
    error,
    baseUnit,
    defaultPurchaseUnit,
    resolveDefaultUnitId,
    findUnit,
    isSignedQuantity,
  };
}
