// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import SidebarPurchasingSection from '../SidebarPurchasingSection.vue';

const makeRouter = async (path = '/dashboard') => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/dashboard', component: { template: '<div />' } },
      { path: '/purchasing/suppliers', component: { template: '<div />' } },
      { path: '/purchasing/goods-receipts', component: { template: '<div />' } },
      { path: '/purchasing/purchase-orders', component: { template: '<div />' } },
    ],
  });
  await router.push(path);
  await router.isReady();
  return router;
};

describe('SidebarPurchasingSection.vue', () => {
  it('toggles open state and shows all links for admin/manager', async () => {
    const router = await makeRouter('/dashboard');
    const wrapper = mount(SidebarPurchasingSection, {
      props: { open: false, canManage: true },
      global: { plugins: [router] },
    });

    expect(wrapper.text()).not.toContain('Purchase Order');
    await wrapper.find('button').trigger('click');
    expect(wrapper.emitted('update:open')).toEqual([[true]]);

    await wrapper.setProps({ open: true });
    const hrefs = wrapper.findAll('a').map((anchor) => anchor.attributes('href'));
    expect(hrefs).toContain('/purchasing/suppliers');
    expect(hrefs).toContain('/purchasing/goods-receipts');
    expect(hrefs).toContain('/purchasing/purchase-orders');
    expect(hrefs).toContain('/purchasing/invoices');
    expect(hrefs).toContain('/purchasing/payments');
    expect(hrefs).toContain('/purchasing/ap-aging');
  });

  it('shows only supplier and goods receipt links for inventory', async () => {
    const router = await makeRouter('/purchasing/goods-receipts');
    const wrapper = mount(SidebarPurchasingSection, {
      props: { open: true, canManage: false },
      global: { plugins: [router] },
    });

    const hrefs = wrapper.findAll('a').map((anchor) => anchor.attributes('href'));
    expect(hrefs).toEqual(['/purchasing/suppliers', '/purchasing/goods-receipts']);
    expect(wrapper.find('button').classes()).toContain('text-primary');
  });
});
