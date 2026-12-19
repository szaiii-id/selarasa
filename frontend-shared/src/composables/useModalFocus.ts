import { nextTick, onBeforeUnmount, watch, type Ref } from 'vue';

const FOCUSABLE_SELECTOR =
  'button:not([disabled]), [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';

export interface UseModalFocusOptions {
  /** Return false to keep Escape from closing (e.g. while loading). */
  canClose?: () => boolean;
  /** Called when Escape requests a close. */
  onClose?: () => void;
}

interface ModalEntry {
  id: symbol;
  panel: Ref<HTMLElement | null>;
}

// Module-level so stacked modals across components share one ordering.
const stack: ModalEntry[] = [];

/**
 * Shared modal focus management: saves and restores the trigger, moves focus
 * into the dialog, traps Tab at the document level, and closes on Escape only
 * for the top-most open modal.
 */
export function useModalFocus(
  panel: Ref<HTMLElement | null>,
  isOpen: () => boolean,
  options: UseModalFocusOptions = {},
) {
  const id = Symbol('modal');
  let previousActiveElement: HTMLElement | null = null;

  const getFocusable = (): HTMLElement[] => {
    if (!panel.value) return [];
    return Array.from(panel.value.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR)).filter(
      (el) => !el.hasAttribute('disabled'),
    );
  };

  const isTop = (): boolean => stack[stack.length - 1]?.id === id;

  const focusFirst = async (): Promise<void> => {
    await nextTick();
    // Guard: the modal may have closed while waiting for the DOM update.
    if (!isOpen()) return;
    const focusables = getFocusable();
    (focusables[0] ?? panel.value)?.focus();
  };

  const restoreFocus = (): void => {
    const target = previousActiveElement;
    previousActiveElement = null;
    if (target && typeof target.focus === 'function') target.focus();
  };

  const detach = (): void => {
    document.removeEventListener('keydown', handleKeydown);
    const index = stack.findIndex((entry) => entry.id === id);
    if (index !== -1) stack.splice(index, 1);
  };

  const handleKeydown = (event: KeyboardEvent): void => {
    if (!isOpen() || !isTop()) return;

    if (event.key === 'Escape') {
      if (event.defaultPrevented) return;
      if (options.canClose?.() ?? true) {
        event.preventDefault();
        options.onClose?.();
      }
      return;
    }

    if (event.key !== 'Tab') return;

    const focusables = getFocusable();
    const active = document.activeElement as HTMLElement | null;

    if (focusables.length === 0) {
      event.preventDefault();
      panel.value?.focus();
      return;
    }

    const first = focusables[0]!;
    const last = focusables[focusables.length - 1]!;

    // Focus escaped the panel (backdrop click, or the panel itself has focus).
    if (!panel.value?.contains(active)) {
      event.preventDefault();
      (event.shiftKey ? last : first).focus();
      return;
    }

    if (event.shiftKey && (active === first || active === panel.value)) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && active === last) {
      event.preventDefault();
      first.focus();
    }
  };

  watch(
    isOpen,
    async (open) => {
      if (open) {
        previousActiveElement =
          document.activeElement instanceof HTMLElement ? document.activeElement : null;
        stack.push({ id, panel });
        document.addEventListener('keydown', handleKeydown);
        await focusFirst();
        return;
      }

      detach();
      restoreFocus();
    },
    { immediate: true },
  );

  onBeforeUnmount(() => {
    detach();
    // Unmounting while open must still return focus to the trigger.
    if (isOpen()) restoreFocus();
  });

  return { getFocusable, focusFirst, restoreFocus };
}
