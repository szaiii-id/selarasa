// @vitest-environment jsdom
import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import SidebarInventorySection from '../SidebarInventorySection.vue';

const makeRouter = async (path = '/dashboard') => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/dashboard', component: { template: '<div />' } },
      { path: '/inventory/categories', component: { template: '<div />' } },
      { path: '/inventory/materials', component: { template: '<div />' } },
      { path: '/inventory/stock-movements', component: { template: '<div />' } },
      { path: '/inventory/cost-approvals', component: { template: '<div />' } },
    ],
  });
  await router.push(path);
  await router.isReady();
  return router;
};

describe('SidebarInventorySection.vue', () => {
  it('emits update:open when toggled and reflects open state', async () => {
    const router = await makeRouter('/dashboard');
    const wrapper = mount(SidebarInventorySection, {
      props: { lowStockCount: 0, open: false },
      global: { plugins: [router] },
    });

    expect(wrapper.text()).not.toContain('Categories');
    await wrapper.find('button').trigger('click');
    expect(wrapper.emitted('update:open')).toEqual([[true]]);

    await wrapper.setProps({ open: true });
    expect(wrapper.text()).toContain('Categories');
    expect(wrapper.text()).toContain('Raw Materials');
    expect(wrapper.text()).toContain('Stock Movements');
  });

  it('shows low stock badge only when count > 0 and caps at 99+', async () => {
    const router = await makeRouter('/dashboard');
    const wrapper = mount(SidebarInventorySection, {
      props: { lowStockCount: 0, open: true },
      global: { plugins: [router] },
    });

    expect(wrapper.text()).not.toContain('99+');
    expect(wrapper.find('.bg-error').exists()).toBe(false);

    await wrapper.setProps({ lowStockCount: 5 });
    expect(wrapper.text()).toContain('5');

    await wrapper.setProps({ lowStockCount: 120 });
    expect(wrapper.text()).toContain('99+');
  });

  it('uses active styling when route is under /inventory', async () => {
    const router = await makeRouter('/inventory/materials');
    const wrapper = mount(SidebarInventorySection, {
      props: { lowStockCount: 0, open: true },
      global: { plugins: [router] },
    });

    const header = wrapper.find('button');
    expect(header.classes()).toContain('text-primary');
    expect(header.classes()).toContain('bg-primary/10');

    const links = wrapper.findAll('a');
    const materialsLink = links.find((a) => a.text().includes('Raw Materials'));
    expect(materialsLink?.classes()).toContain('bg-primary');
  });

  it('shows the cost approval link only for reviewers', async () => {
    const router = await makeRouter('/dashboard');
    const wrapper = mount(SidebarInventorySection, {
      props: { lowStockCount: 0, open: true, canReviewCostApprovals: false },
      global: { plugins: [router] },
    });

    expect(wrapper.text()).not.toContain('Persetujuan Biaya');

    await wrapper.setProps({ canReviewCostApprovals: true });

    expect(wrapper.text()).toContain('Persetujuan Biaya');
  });

  it('shows the pending approval badge only when count > 0 and caps at 99+', async () => {
    const router = await makeRouter('/dashboard');
    const wrapper = mount(SidebarInventorySection, {
      props: {
        lowStockCount: 0,
        open: true,
        canReviewCostApprovals: true,
        pendingApprovalCount: 0,
      },
      global: { plugins: [router] },
    });

    const approvalLink = () =>
      wrapper.findAll('a').find((a) => a.text().includes('Persetujuan Biaya'))!;

    expect(approvalLink().text()).not.toContain('99+');

    await wrapper.setProps({ pendingApprovalCount: 4 });
    expect(approvalLink().text()).toContain('4');

    await wrapper.setProps({ pendingApprovalCount: 150 });
    expect(approvalLink().text()).toContain('99+');
  });
});
