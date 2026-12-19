// @vitest-environment jsdom
import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementTypeQuantityFields from '../MovementTypeQuantityFields.vue';

describe('MovementTypeQuantityFields.vue', () => {
  const createWrapper = (props: Record<string, unknown> = {}) =>
    mount(MovementTypeQuantityFields, {
      props: {
        movementType: '' as '' | 'IN' | 'OUT' | 'ADJUSTMENT',
        quantity: '' as number | '',
        unit: 'kg',
        errors: {},
        isOpen: true,
        ...props,
      },
    });

  it('emits movement type when a type button is clicked', async () => {
    const wrapper = createWrapper();

    const inButton = wrapper.findAll('button').find((b) => b.text().trim() === 'IN');
    await inButton!.trigger('click');

    expect(wrapper.emitted('update:movementType')).toEqual([['IN']]);
  });

  it('shows type-specific hints for IN, OUT, and ADJUSTMENT', async () => {
    const wrapper = createWrapper();
    expect(wrapper.text()).toContain('Select a movement type first.');

    await wrapper.setProps({ movementType: 'IN' });
    expect(wrapper.text()).toContain('Enter a positive number — this will ADD to the current stock.');

    await wrapper.setProps({ movementType: 'OUT' });
    expect(wrapper.text()).toContain('Enter a positive number — this will SUBTRACT from the current stock.');

    await wrapper.setProps({ movementType: 'ADJUSTMENT' });
    expect(wrapper.text()).toContain('Enter a signed delta');
  });

  it('keeps partial numeric tokens and emits empty quantity while typing', async () => {
    const wrapper = createWrapper({ movementType: 'ADJUSTMENT', quantity: '' });
    const input = wrapper.find('input[inputmode="decimal"]');

    for (const token of ['-', '.', '-.']) {
      await input.setValue(token);
      // prop stays '' (parent not updated) - local input must preserve token
      expect((input.element as HTMLInputElement).value).toBe(token);
    }

    const emitted = wrapper.emitted('update:quantity') ?? [];
    // all partial tokens emit ''
    expect(emitted).toEqual([[''], [''], ['']]);
  });

  it('emits numeric quantity for valid input and keeps raw text for same numeric value', async () => {
    const wrapper = createWrapper({ quantity: '' });
    const input = wrapper.find('input[inputmode="decimal"]');

    await input.setValue('12.5');
    expect(wrapper.emitted('update:quantity')?.at(-1)).toEqual([12.5]);

    // parent echoes numeric value back; raw text should remain (e.g. trailing dot case)
    await input.setValue('0.');
    await wrapper.setProps({ quantity: 0 });
    expect((input.element as HTMLInputElement).value).toBe('0.');
  });

  it('resets displayed quantity when the modal opens', async () => {
    const wrapper = createWrapper({ isOpen: true, quantity: 0 });
    const input = wrapper.find('input[inputmode="decimal"]');

    // type a raw token that is numerically the same as the prop
    await input.setValue('0.');
    await wrapper.setProps({ quantity: 0 });
    expect((input.element as HTMLInputElement).value).toBe('0.');

    // close then reopen — raw input should normalize to the prop value
    await wrapper.setProps({ isOpen: false });
    await wrapper.setProps({ isOpen: true });

    expect((input.element as HTMLInputElement).value).toBe('0');
  });

  it('keeps typing minus for adjustment (regression)', async () => {
    const wrapper = createWrapper({ movementType: 'ADJUSTMENT', quantity: '' });
    const input = wrapper.find('input[inputmode="decimal"]');

    await input.setValue('-');
    expect((input.element as HTMLInputElement).value).toBe('-');
    expect(wrapper.emitted('update:quantity')?.at(-1)).toEqual(['']);

    await input.setValue('-3');
    expect(wrapper.emitted('update:quantity')?.at(-1)).toEqual([-3]);
  });

  it('rejects invalid numeric tokens without emitting or changing the value', async () => {
    const wrapper = createWrapper({ movementType: 'ADJUSTMENT', quantity: '' });
    const input = wrapper.find('input[inputmode="decimal"]');

    await input.setValue('1.5');
    const emittedBefore = (wrapper.emitted('update:quantity') ?? []).length;
    expect((input.element as HTMLInputElement).value).toBe('1.5');

    for (const invalid of ['abc', '1-2', '0x10', 'Infinity', '--']) {
      await input.setValue(invalid);
      expect((input.element as HTMLInputElement).value).toBe('1.5');
    }

    expect((wrapper.emitted('update:quantity') ?? []).length).toBe(emittedBefore);
  });

  it('keeps empty input valid when an invalid token is entered from empty state', async () => {
    const wrapper = createWrapper({ quantity: '' });
    const input = wrapper.find('input[inputmode="decimal"]');

    await input.setValue('abc');

    expect((input.element as HTMLInputElement).value).toBe('');
    expect(wrapper.emitted('update:quantity')).toBeUndefined();
  });
});
