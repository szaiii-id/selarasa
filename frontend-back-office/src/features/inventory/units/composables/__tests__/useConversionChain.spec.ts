import { describe, it, expect } from 'vitest';
import type { Unit, UnitConversion } from '../../types/unit';
import {
  buildConversionGraph,
  findFactor,
  formatQuantity,
  getUnitsWithPathToBase,
  summarizeConversion,
} from '../useConversionChain';

// ==========================================================
// HELPERS
// ==========================================================
const createUnit = (id: number, code: string): Unit => ({
  id,
  code,
  name: code,
  dimension: 'count',
  is_active: true,
  created_at: null,
  updated_at: null,
});

const createConversion = (
  id: number,
  fromUnitId: number,
  toUnitId: number,
  multiplier: number,
  ingredientId: number | null = null,
  isActive = true
): UnitConversion => ({
  id,
  ingredient_id: ingredientId,
  scope: ingredientId === null ? 'global' : 'ingredient',
  from_unit_id: fromUnitId,
  to_unit_id: toUnitId,
  multiplier: String(multiplier),
  is_active: isActive,
  created_at: null,
  updated_at: null,
});

const KARTON = createUnit(1, 'KARTON');
const KOTAK = createUnit(2, 'KOTAK');
const ML = createUnit(3, 'ML');
const G = createUnit(4, 'G');
const KG = createUnit(5, 'KG');

const UNITS = [KARTON, KOTAK, ML, G, KG];

describe('useConversionChain (pure helpers)', () => {
  // =========================================================================
  // 1. FORMAT ANGKA
  // =========================================================================
  describe('formatQuantity', () => {
    it('[Happy Path] memakai pemisah ribuan dan desimal Indonesia', () => {
      expect(formatQuantity(12000)).toBe('12.000');
      expect(formatQuantity(0.0833333)).toBe('0,0833');
      expect(formatQuantity(12)).toBe('12');
    });

    it('[Edge Case] nilai tidak valid ditampilkan sebagai dash', () => {
      expect(formatQuantity(Number.NaN)).toBe('—');
    });
  });

  // =========================================================================
  // 2. GRAPH & PENCARIAN JALUR
  // =========================================================================
  describe('buildConversionGraph & findFactor', () => {
    it('[Happy Path] bisa menelusuri dua arah dan multi-hop', () => {
      const graph = buildConversionGraph([
        createConversion(1, KARTON.id, KOTAK.id, 12),
        createConversion(2, KOTAK.id, ML.id, 1000),
      ]);

      expect(findFactor(graph, KARTON.id, ML.id)).toBe(12000);
      expect(findFactor(graph, ML.id, KARTON.id)).toBeCloseTo(1 / 12000, 12);
    });

    it('[Happy Path] aturan spesifik bahan menimpa aturan global pada pasangan sama', () => {
      const conversions = [
        createConversion(1, KOTAK.id, G.id, 500),
        createConversion(2, KOTAK.id, G.id, 450, 7),
      ];

      expect(findFactor(buildConversionGraph(conversions, 7), KOTAK.id, G.id)).toBe(450);
      expect(findFactor(buildConversionGraph(conversions, null), KOTAK.id, G.id)).toBe(500);
    });

    it('[Edge Case] konversi nonaktif diabaikan', () => {
      const graph = buildConversionGraph([
        createConversion(1, KARTON.id, KOTAK.id, 12, null, false),
      ]);

      expect(findFactor(graph, KARTON.id, KOTAK.id)).toBeNull();
    });

    it('[Edge Case] tidak ada jalur → null', () => {
      const graph = buildConversionGraph([createConversion(1, KARTON.id, KOTAK.id, 12)]);

      expect(findFactor(graph, KARTON.id, G.id)).toBeNull();
    });

    it('[Edge Case] baris yang dikecualikan tidak dipakai (anti self-reference)', () => {
      const graph = buildConversionGraph([createConversion(1, KARTON.id, KOTAK.id, 12)]);

      expect(findFactor(graph, KARTON.id, KOTAK.id, 1)).toBeNull();
    });
  });

  // =========================================================================
  // 3. RINGKASAN RANTAI
  // =========================================================================
  describe('summarizeConversion', () => {
    it('[Happy Path] menampilkan bentuk langsung dan ekuivalen ke satuan dasar', () => {
      const conversions = [
        createConversion(1, KARTON.id, KOTAK.id, 12),
        createConversion(2, KOTAK.id, ML.id, 1000),
      ];

      const summary = summarizeConversion(conversions[0]!, UNITS, conversions, ML.id);

      expect(summary?.direct).toBe('1 KARTON = 12 KOTAK');
      expect(summary?.equivalent).toBe('setara 12.000 ML (KARTON → KOTAK → ML)');
      expect(summary?.warning).toBeNull();
    });

    it('[Review Focus] konversi arah terbalik ditandai jelas', () => {
      const existing = createConversion(1, KARTON.id, KOTAK.id, 12);
      const reversedDraft = {
        ...createConversion(-1, KOTAK.id, KARTON.id, 12),
      };

      const summary = summarizeConversion(
        reversedDraft,
        UNITS,
        [existing, reversedDraft],
        null
      );

      expect(summary?.direct).toBe('1 KOTAK = 12 KARTON');
      expect(summary?.warning).toBe('reversed');
      expect(summary?.warningText).toContain('Arah tampak terbalik');
      expect(summary?.warningText).toContain('1 KARTON = 12 KOTAK');
    });

    it('[Happy Path] konversi yang konsisten dengan rantai tidak diberi peringatan', () => {
      const existing = createConversion(1, KARTON.id, KOTAK.id, 12);
      const consistentDraft = createConversion(-1, KOTAK.id, KARTON.id, 1 / 12);

      const summary = summarizeConversion(
        consistentDraft,
        UNITS,
        [existing, consistentDraft],
        null
      );

      expect(summary?.warning).toBeNull();
      expect(summary?.alternate).toContain('Konsisten dengan rantai');
    });

    it('[Negative Path] pengali yang tidak konsisten diberi peringatan', () => {
      const existing = createConversion(1, KARTON.id, KOTAK.id, 12);
      const wrongDraft = createConversion(-1, KOTAK.id, KARTON.id, 5);

      const summary = summarizeConversion(wrongDraft, UNITS, [existing, wrongDraft], null);

      expect(summary?.warning).toBe('inconsistent');
      expect(summary?.warningText).toContain('Tidak konsisten');
    });

    it('[Edge Case] satuan tidak dikenal → null (tidak melempar error)', () => {
      const conversion = createConversion(1, 999, 1000, 12);

      expect(summarizeConversion(conversion, UNITS, [conversion])).toBeNull();
    });

    it('[Edge Case] pengali nol → null', () => {
      const conversion = createConversion(1, KARTON.id, KOTAK.id, 0);

      expect(summarizeConversion(conversion, UNITS, [conversion])).toBeNull();
    });
  });

  // =========================================================================
  // 4. FILTER UNIT RESEP
  // =========================================================================
  describe('getUnitsWithPathToBase', () => {
    it('[Happy Path] hanya mengembalikan unit yang punya jalur ke satuan dasar', () => {
      const conversions = [
        createConversion(1, KARTON.id, KOTAK.id, 12),
        createConversion(2, KOTAK.id, ML.id, 1000),
      ];

      const valid = getUnitsWithPathToBase(conversions, UNITS, ML.id);

      expect(valid.get(KARTON.id)).toBe(12000);
      expect(valid.get(KOTAK.id)).toBe(1000);
      expect(valid.has(G.id)).toBe(false);
      expect(valid.has(KG.id)).toBe(false);
    });

    it('[Edge Case] tanpa satuan dasar → map kosong', () => {
      expect(getUnitsWithPathToBase([], UNITS, null).size).toBe(0);
    });
  });
});
