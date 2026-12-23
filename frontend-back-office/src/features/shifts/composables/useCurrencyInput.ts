import { computed } from 'vue';

/**
 * Two-way binding for Rupiah inputs: displays grouped thousands and emits an
 * integer number. Money crosses the API boundary as a bcmath string.
 */
export function useCurrencyInput(
  getValue: () => number | null | undefined,
  setValue: (val: number) => void,
) {
  return computed({
    get: () => {
      const val = getValue();
      if (!val) return '';
      return val.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    },
    set: (val: string) => {
      const numericString = val.replace(/\D/g, '');
      setValue(numericString ? parseInt(numericString, 10) : 0);
    },
  });
}
