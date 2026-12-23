import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import ForceCloseModal from '../ForceCloseModal.vue';
import type { CashierShift } from '@/features/shifts/types/shift';

const mockOpenShift: CashierShift = {
  id: 1,
  user_id: 'uuid-1',
  shift_id: 1,
  opening_balance: '500000.00',
  closing_balance: null,
  expected_balance: null,
  variance: null,
  status: 'open',
  version: 3,
  reconciliation_status: 'open',
  notes: null,
  started_at: '2024-01-15T08:00:00+00:00',
  ended_at: null,
  user: { id: 'uuid-1', name: 'John Doe', username: 'johndoe' },
  shift: {
    id: 1,
    name: 'Morning Shift',
    start_time: '08:00:00',
    end_time: '16:00:00',
    is_active: true,
    created_at: '2024-01-01T00:00:00+00:00',
    updated_at: '2024-01-01T00:00:00+00:00',
  },
};

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(ForceCloseModal, {
    props: { isOpen: true, isLoading: false, shift: mockOpenShift, errors: {}, ...props },
    global: { stubs: { Transition: false } },
  });

describe('ForceCloseModal', () => {
  it('shows the shift and its current version', () => {
    const text = createWrapper().text();

    expect(text).toContain('Force Close Shift');
    expect(text).toContain('John Doe');
    expect(text).toContain('Rp 500.000');
    expect(text).toContain('#3');
  });

  it('emits expected_version and a bcmath closing balance', async () => {
    const wrapper = createWrapper();

    await wrapper.find('input[inputmode="numeric"]').setValue('450000');
    await wrapper.find('textarea').setValue('Device crash');
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')?.[0]?.[0]).toEqual({
      expected_version: 3,
      closing_balance: '450000.00',
      notes: 'Device crash',
    });
  });

  it('emits a null closing balance in pending-count mode', async () => {
    const wrapper = createWrapper();

    await wrapper.find('textarea').setValue('Cashier unreachable');
    await wrapper.findAll('input[type="radio"]')[1]!.setValue(true);
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')?.[0]?.[0]).toMatchObject({
      expected_version: 3,
      closing_balance: null,
      notes: 'Cashier unreachable',
    });
  });

  it('disables submit until a reason is given', async () => {
    const wrapper = createWrapper();
    const submit = () => wrapper.find('button[type="submit"]');

    expect(submit().attributes('disabled')).toBeDefined();

    await wrapper.find('textarea').setValue('Device crash');

    expect(submit().attributes('disabled')).toBeUndefined();
  });

  it('renders field errors', () => {
    const wrapper = createWrapper({
      errors: { closing_balance: ['Closing balance is required.'], notes: ['Reason is required.'] },
    });
    const text = wrapper.text();

    expect(text).toContain('Closing balance is required.');
    expect(text).toContain('Reason is required.');
  });

  it('emits close from the X and the Cancel path', async () => {
    const wrapper = createWrapper();

    await wrapper.find('button[aria-label="Close dialog"]').trigger('click');
    expect(wrapper.emitted('close')).toHaveLength(1);
  });

  it('disables the submit while loading', () => {
    const wrapper = createWrapper({ isLoading: true });

    expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined();
  });

  it('does not render when closed', () => {
    const wrapper = createWrapper({ isOpen: false });

    expect(wrapper.text()).not.toContain('Force Close Shift');
  });

  it('closes from the Cancel button', async () => {
    const wrapper = createWrapper();
    const cancel = wrapper.findAll('button').find((button) => button.text().includes('Cancel'));

    await cancel!.trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });

  it('closes on a backdrop mousedown', async () => {
    const wrapper = createWrapper();

    await wrapper.find('.fixed.inset-0').trigger('mousedown');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });

  it('resets the form when the modal is reopened', async () => {
    const wrapper = createWrapper();

    await wrapper.find('textarea').setValue('Draft reason');
    await wrapper.find('input[inputmode="numeric"]').setValue('12345');

    await wrapper.setProps({ isOpen: false });
    await wrapper.setProps({ isOpen: true });

    expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('');
    expect((wrapper.find('input[inputmode="numeric"]').element as HTMLInputElement).value).toBe('');
  });

  it('renders without a shift and with a null user', () => {
    const withoutShift = createWrapper({ shift: null });
    expect(withoutShift.text()).toContain('Force Close Shift');

    const withoutUser = createWrapper({ shift: { ...mockOpenShift, user: undefined } });
    expect(withoutUser.text()).toContain('Unknown');
  });

  it('disables the inputs while loading', () => {
    const wrapper = createWrapper({ isLoading: true });

    expect(wrapper.find('textarea').attributes('disabled')).toBeDefined();
    expect(wrapper.find('input[inputmode="numeric"]').attributes('disabled')).toBeDefined();
  });
});
