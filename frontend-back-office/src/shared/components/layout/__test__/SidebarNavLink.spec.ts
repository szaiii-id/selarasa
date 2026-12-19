// @vitest-environment jsdom
import { describe, it, expect } from 'vitest';
import { h } from 'vue';
import { mount, flushPromises } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import SidebarNavLink from '../SidebarNavLink.vue';

const makeRouter = () =>
  createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/dashboard', component: { template: '<div>dashboard</div>' } },
      { path: '/users', component: { template: '<div>users</div>' } },
    ],
  });

describe('SidebarNavLink.vue', () => {
  it('renders label, href, and inactive classes; icon slot receives isActive', async () => {
    const router = makeRouter();
    await router.push('/users');
    await router.isReady();

    const wrapper = mount(SidebarNavLink, {
      props: { to: '/dashboard', label: 'Dashboard' },
      slots: {
        icon: ({ isActive }: { isActive: boolean }) =>
          h('span', { 'data-test': 'icon' }, isActive ? 'active' : 'inactive'),
      },
      global: { plugins: [router] },
    });

    expect(wrapper.text()).toContain('Dashboard');
    const link = wrapper.find('a');
    expect(link.attributes('href')).toBe('/dashboard');
    expect(link.classes()).toContain('text-text-secondary');
    expect(wrapper.find('[data-test="icon"]').text()).toBe('inactive');
    expect(wrapper.find('.rounded-full.bg-surface').exists()).toBe(false);
  });

  it('applies active classes and navigates on click', async () => {
    const router = makeRouter();
    await router.push('/dashboard');
    await router.isReady();

    const wrapper = mount(SidebarNavLink, {
      props: { to: '/dashboard', label: 'Dashboard' },
      slots: {
        icon: ({ isActive }: { isActive: boolean }) =>
          h('span', { 'data-test': 'icon' }, isActive ? 'active' : 'inactive'),
      },
      global: { plugins: [router] },
    });

    const link = wrapper.find('a');
    expect(link.classes()).toContain('bg-primary/90');
    expect(wrapper.find('[data-test="icon"]').text()).toBe('active');
    expect(wrapper.find('.rounded-full.bg-surface').exists()).toBe(true);

    const wrapper2 = mount(SidebarNavLink, {
      props: { to: '/users', label: 'Users' },
      global: { plugins: [router] },
    });
    await wrapper2.find('a').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.path).toBe('/users');
  });
});
