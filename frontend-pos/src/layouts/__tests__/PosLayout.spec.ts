// @vitest-environment jsdom
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import PosLayout from '@/layouts/PosLayout.vue';

const state = vi.hoisted(() => ({
  systemMessage: null as string | null,
  isAuthenticated: true,
  dismissSystemMessage: vi.fn(),
  logout: vi.fn(),
}));

vi.mock('@/features/shift/stores/shiftStore', () => ({
  useShiftStore: () => ({
    get systemMessage() {
      return state.systemMessage;
    },
    dismissSystemMessage: state.dismissSystemMessage,
  }),
}));

vi.mock('@/features/auth/stores/authStore', () => ({
  useAuthStore: () => ({
    get isAuthenticated() {
      return state.isAuthenticated;
    },
    logout: state.logout,
  }),
}));

describe('PosLayout', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    state.systemMessage = null;
    state.isAuthenticated = true;
  });

  const mountLayout = () =>
    mount(PosLayout, {
      global: {
        stubs: {
          PosTopbar: { template: '<div />' },
          RouterView: { template: '<div />' },
        },
      },
    });

  it('menampilkan system message saat ada', () => {
    state.systemMessage =
      'System Alert: Your shift has been force-closed by Management. You will be logged out securely.';
    const wrapper = mountLayout();

    expect(wrapper.text()).toContain('force-closed');
    expect(wrapper.find('button[aria-label="Dismiss message"]').exists()).toBe(true);
  });

  it('dismiss system message membersihkan pesan dan logout agar tidak bocor ke sesi berikutnya', async () => {
    state.systemMessage =
      'System Alert: Your shift has been force-closed by Management. You will be logged out securely.';
    const wrapper = mountLayout();

    await wrapper.find('button[aria-label="Dismiss message"]').trigger('click');

    expect(state.dismissSystemMessage).toHaveBeenCalledTimes(1);
    expect(state.logout).toHaveBeenCalledTimes(1);
  });
});
