// @vitest-environment jsdom
import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementReasonReferenceFields from '../MovementReasonReferenceFields.vue';

describe('MovementReasonReferenceFields.vue', () => {
  const createWrapper = (props: Record<string, unknown> = {}) =>
    mount(MovementReasonReferenceFields, {
      props: {
        reason: '',
        referenceId: '',
        errors: {},
        ...props,
      },
    });

  it('emits reason and reference updates from inputs', async () => {
    const wrapper = createWrapper();
    const inputs = wrapper.findAll('input');

    await inputs[0]!.setValue('Stock Opname');
    await inputs[1]!.setValue('PO-001');

    expect(wrapper.emitted('update:reason')).toEqual([['Stock Opname']]);
    expect(wrapper.emitted('update:referenceId')).toEqual([['PO-001']]);
  });

  it('renders suggestion chips and emits selected reason', async () => {
    const wrapper = createWrapper();
    const chip = wrapper.findAll('button').find((b) => b.text() === 'Supplier Delivery');

    expect(chip).toBeDefined();
    await chip!.trigger('click');

    expect(wrapper.emitted('update:reason')).toContainEqual(['Supplier Delivery']);
    expect(wrapper.text()).toContain('Expired / Spillage');
    expect(wrapper.text()).toContain('Return to Supplier');
  });

  it('shows validation errors', () => {
    const wrapper = createWrapper({
      errors: {
        reason: ['Reason is required.'],
        reference_id: ['Reference too long.'],
      },
    });

    expect(wrapper.text()).toContain('Reason is required.');
    expect(wrapper.text()).toContain('Reference too long.');
  });
});
