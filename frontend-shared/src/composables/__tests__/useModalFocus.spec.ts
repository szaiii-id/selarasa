import { afterEach, describe, expect, it } from 'vitest';
import { createApp, defineComponent, h, nextTick, ref, type App } from 'vue';
import { useModalFocus } from '../useModalFocus';

interface Harness {
  isOpen: ReturnType<typeof ref<boolean>>;
  state: { closed: number };
  unmount: () => void;
}

const mounted: Array<{ app: App<Element>; container: HTMLElement }> = [];

function mountHarness(initialOpen = false): Harness {
  const isOpen = ref(initialOpen);
  const state = { closed: 0 };
  const container = document.createElement('div');
  document.body.appendChild(container);

  const Comp = defineComponent({
    setup() {
      const panel = ref<HTMLElement | null>(null);
      useModalFocus(panel, () => isOpen.value, {
        onClose: () => {
          state.closed += 1;
        },
      });
      return () =>
        h('div', { ref: panel, tabindex: -1 }, [
          h('button', { id: 'first' }, 'first'),
          h('button', { id: 'last' }, 'last'),
        ]);
    },
  });

  const app = createApp(Comp);
  app.mount(container);
  const entry = { app, container };
  mounted.push(entry);

  return {
    isOpen,
    state,
    unmount: () => {
      const index = mounted.indexOf(entry);
      if (index !== -1) {
        app.unmount();
        container.remove();
        mounted.splice(index, 1);
      }
    },
  };
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

afterEach(() => {
  while (mounted.length > 0) {
    const entry = mounted.pop()!;
    entry.app.unmount();
    entry.container.remove();
  }
  document.body.innerHTML = '';
});

describe('useModalFocus', () => {
  it('moves focus to the first focusable element when opened', async () => {
    const harness = mountHarness();
    harness.isOpen.value = true;
    await flush();

    expect(document.activeElement?.id).toBe('first');
  });

  it('restores focus to the trigger when closed', async () => {
    const trigger = document.createElement('button');
    document.body.appendChild(trigger);
    trigger.focus();

    const harness = mountHarness();
    harness.isOpen.value = true;
    await flush();

    harness.isOpen.value = false;
    await nextTick();

    expect(document.activeElement).toBe(trigger);
  });

  it('restores focus to the trigger when unmounted while open', async () => {
    const trigger = document.createElement('button');
    document.body.appendChild(trigger);
    trigger.focus();

    const harness = mountHarness();
    harness.isOpen.value = true;
    await flush();

    expect(document.activeElement?.id).toBe('first');

    harness.unmount();
    await nextTick();

    expect(document.activeElement).toBe(trigger);
  });

  it('traps Shift+Tab even when the panel itself has focus', async () => {
    const harness = mountHarness();
    harness.isOpen.value = true;
    await flush();

    const panel = document.querySelector('[tabindex="-1"]') as HTMLElement;
    panel.focus();

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true }));

    expect(document.activeElement?.id).toBe('last');
  });

  it('closes on Escape only for the top-most modal', async () => {
    const first = mountHarness();
    first.isOpen.value = true;
    await flush();

    const second = mountHarness();
    second.isOpen.value = true;
    await flush();

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

    expect(second.state.closed).toBe(1);
    expect(first.state.closed).toBe(0);

    second.isOpen.value = false;
    await nextTick();

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

    expect(first.state.closed).toBe(1);
  });

  it('does not steal focus after a fast close', async () => {
    const harness = mountHarness();
    harness.isOpen.value = true;
    harness.isOpen.value = false;
    await flush();

    expect(document.activeElement?.id).not.toBe('first');
  });
});
