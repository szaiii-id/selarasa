import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import CostApprovalStatusTabs from '../CostApprovalStatusTabs.vue';

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(CostApprovalStatusTabs, {
    props: {
      status: 'pending',
      pendingCount: 0,
      ...props,
    },
  });

describe('CostApprovalStatusTabs.vue', () => {
  it('[Happy Path] merender semua pilihan status', () => {
    const wrapper = createWrapper();

    expect(wrapper.text()).toContain('Menunggu');
    expect(wrapper.text()).toContain('Disetujui');
    expect(wrapper.text()).toContain('Ditolak');
    expect(wrapper.text()).toContain('Semua');
  });

  it('[Happy Path] aria-pressed mengikuti status aktif', () => {
    const wrapper = createWrapper({ status: 'rejected' });
    const buttons = wrapper.findAll('button');

    expect(buttons.find((button) => button.text().includes('Ditolak'))?.attributes('aria-pressed')).toBe('true');
    expect(buttons.find((button) => button.text().includes('Menunggu'))?.attributes('aria-pressed')).toBe('false');
  });

  it('[Happy Path] badge pending hanya tampil saat count > 0 dan dibatasi 99+', async () => {
    const wrapper = createWrapper({ pendingCount: 0 });

    expect(wrapper.text()).not.toContain('99+');

    await wrapper.setProps({ pendingCount: 5 });
    expect(wrapper.text()).toContain('5');

    await wrapper.setProps({ pendingCount: 120 });
    expect(wrapper.text()).toContain('99+');
  });

  it('[Happy Path] klik status mengemit update:status', async () => {
    const wrapper = createWrapper();
    const approved = wrapper
      .findAll('button')
      .find((button) => button.text().includes('Disetujui'));

    await approved!.trigger('click');

    expect(wrapper.emitted('update:status')).toEqual([['approved']]);
  });
});
