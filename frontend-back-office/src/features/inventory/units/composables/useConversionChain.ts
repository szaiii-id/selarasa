import type { ConversionSummary, Unit, UnitConversion } from '../types/unit';

/**
 * ==========================================
 * RINGKASAN RANTAI KONVERSI
 * ==========================================
 * Membangun graph konversi dari data yang ada, lalu:
 * - menampilkan bentuk langsung: "1 KARTON = 12 KOTAK"
 * - menambahkan ekuivalen ke satuan dasar: "setara 12.000 ML"
 * - mendeteksi konversi yang arahnya terbalik / tidak konsisten dengan rantai.
 *
 * Semua fungsi murni (tanpa state) supaya mudah dites.
 */

interface ChainEdge {
  to: number;
  factor: number;
  conversionId: number;
  /** 1 = aturan khusus bahan, 0 = global. Aturan bahan menimpa global. */
  priority: number;
}

export type ConversionGraph = Map<number, ChainEdge[]>;

/** Toleransi relatif untuk membandingkan hasil perkalian desimal. */
const RELATIVE_TOLERANCE = 1e-3;

const nearlyEqual = (a: number, b: number): boolean => {
  const scale = Math.max(Math.abs(a), Math.abs(b), 1);
  return Math.abs(a - b) <= RELATIVE_TOLERANCE * scale;
};

const addEdge = (
  graph: ConversionGraph,
  from: number,
  to: number,
  factor: number,
  conversionId: number,
  priority: number
): void => {
  let edges = graph.get(from);
  if (!edges) {
    edges = [];
    graph.set(from, edges);
  }

  const samePair = edges.filter((edge) => edge.to === to);

  // Aturan khusus bahan menang atas global untuk pasangan yang sama.
  if (samePair.some((edge) => edge.priority > priority)) return;

  if (priority > 0) {
    for (let index = edges.length - 1; index >= 0; index--) {
      if (edges[index]!.to === to && edges[index]!.priority < priority) {
        edges.splice(index, 1);
      }
    }
  }

  edges.push({ to, factor, conversionId, priority });
};

/**
 * Bangun graph dua arah dari daftar konversi aktif.
 * `ingredientId` null = hanya aturan global.
 */
export function buildConversionGraph(
  conversions: UnitConversion[],
  ingredientId: number | null = null
): ConversionGraph {
  const graph: ConversionGraph = new Map();

  // Global dulu, lalu spesifik bahan, supaya aturan bahan menimpa global.
  const ordered = [...conversions].sort(
    (a, b) => Number(a.ingredient_id !== null) - Number(b.ingredient_id !== null)
  );

  for (const conversion of ordered) {
    if (!conversion.is_active) continue;
    if (conversion.ingredient_id !== null && conversion.ingredient_id !== ingredientId) {
      continue;
    }

    const multiplier = Number(conversion.multiplier);
    if (!Number.isFinite(multiplier) || multiplier <= 0) continue;

    const priority = conversion.ingredient_id === null ? 0 : 1;

    addEdge(graph, conversion.from_unit_id, conversion.to_unit_id, multiplier, conversion.id, priority);
    addEdge(graph, conversion.to_unit_id, conversion.from_unit_id, 1 / multiplier, conversion.id, priority);
  }

  return graph;
}

/**
 * Cari rantai terpendek dari `from` ke `to` (BFS) dan kembalikan faktor total.
 * `excludeConversionId` dipakai agar sebuah baris tidak "membandingkan dirinya sendiri".
 */
export function findFactor(
  graph: ConversionGraph,
  from: number,
  to: number,
  excludeConversionId?: number
): number | null {
  return findPath(graph, from, to, excludeConversionId)?.factor ?? null;
}

/**
 * Sama seperti `findFactor`, tetapi mengembalikan juga urutan unit pada rantai.
 */
export function findPath(
  graph: ConversionGraph,
  from: number,
  to: number,
  excludeConversionId?: number
): { factor: number; path: number[] } | null {
  if (from === to) return { factor: 1, path: [from] };

  const visited = new Set<number>([from]);
  const queue: Array<{ unitId: number; factor: number; path: number[] }> = [
    { unitId: from, factor: 1, path: [from] },
  ];

  for (let index = 0; index < queue.length; index++) {
    const current = queue[index]!;
    const neighbors = graph.get(current.unitId);
    if (!neighbors) continue;

    for (const edge of neighbors) {
      if (edge.conversionId === excludeConversionId) continue;
      if (visited.has(edge.to)) continue;

      const factor = current.factor * edge.factor;
      const path = [...current.path, edge.to];

      if (edge.to === to) return { factor, path };

      visited.add(edge.to);
      queue.push({ unitId: edge.to, factor, path });
    }
  }

  return null;
}

/**
 * Format angka desimal gaya Indonesia (maks 4 angka di belakang koma).
 * Contoh: 12000 → "12.000", 0.083333 → "0,0833".
 */
export function formatQuantity(value: number): string {
  if (!Number.isFinite(value)) return '—';
  return new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 4,
  }).format(value);
}

/**
 * Buat ringkasan rantai untuk satu konversi.
 *
 * @param conversion konversi yang diringkas (boleh draft dari form)
 * @param units      seluruh satuan yang dikenal
 * @param conversions seluruh konversi untuk membangun graph (termasuk draft bila perlu)
 * @param baseUnitId satuan dasar bahan (opsional, untuk "setara ...")
 */
export function summarizeConversion(
  conversion: Pick<
    UnitConversion,
    'id' | 'from_unit_id' | 'to_unit_id' | 'multiplier' | 'ingredient_id' | 'is_active'
  >,
  units: Unit[],
  conversions: UnitConversion[],
  baseUnitId: number | null = null
): ConversionSummary | null {
  const unitById = new Map(units.map((unit) => [unit.id, unit]));

  const from = unitById.get(conversion.from_unit_id);
  const to = unitById.get(conversion.to_unit_id);
  const multiplier = Number(conversion.multiplier);

  if (!from || !to || !Number.isFinite(multiplier) || multiplier <= 0) return null;

  const graph = buildConversionGraph(conversions, conversion.ingredient_id ?? null);

  const summary: ConversionSummary = {
    direct: `1 ${from.code} = ${formatQuantity(multiplier)} ${to.code}`,
    equivalent: null,
    alternate: null,
    warning: null,
    warningText: null,
  };

  // ------------------------------------------
  // Ekuivalen ke satuan dasar bahan
  // ------------------------------------------
  if (baseUnitId !== null && baseUnitId !== from.id) {
    const base = unitById.get(baseUnitId);
    const result = findPath(graph, from.id, baseUnitId);

    if (base && result) {
      const chain =
        result.path.length > 2
          ? ` (${result.path.map((id) => unitById.get(id)?.code ?? '?').join(' → ')})`
          : '';
      summary.equivalent = `setara ${formatQuantity(result.factor)} ${base.code}${chain}`;
    }
  }

  // ------------------------------------------
  // Deteksi arah terbalik / tidak konsisten
  // ------------------------------------------
  const reverse = findFactor(graph, to.id, from.id, conversion.id);

  if (reverse !== null) {
    const expected = 1 / reverse;

    if (nearlyEqual(multiplier, reverse) && !nearlyEqual(reverse, 1)) {
      summary.warning = 'reversed';
      summary.warningText =
        `Arah tampak terbalik: rantai yang ada menyatakan ` +
        `1 ${to.code} = ${formatQuantity(reverse)} ${from.code}.`;
    } else if (!nearlyEqual(multiplier, expected)) {
      summary.warning = 'inconsistent';
      summary.warningText =
        `Tidak konsisten dengan rantai: 1 ${from.code} seharusnya = ` +
        `${formatQuantity(expected)} ${to.code}.`;
    } else {
      summary.alternate =
        `Konsisten dengan rantai: 1 ${from.code} = ${formatQuantity(expected)} ${to.code}`;
    }
  }

  return summary;
}

/**
 * Daftar unit yang punya jalur konversi ke satuan dasar (untuk filter
 * Default Recipe Unit). Mengembalikan Map id → faktor.
 */
export function getUnitsWithPathToBase(
  conversions: UnitConversion[],
  units: Unit[],
  baseUnitId: number | null,
  ingredientId: number | null = null
): Map<number, number> {
  const result = new Map<number, number>();
  if (baseUnitId === null) return result;

  const graph = buildConversionGraph(conversions, ingredientId);

  for (const unit of units) {
    const factor = findFactor(graph, unit.id, baseUnitId);
    if (factor !== null) result.set(unit.id, factor);
  }

  return result;
}
