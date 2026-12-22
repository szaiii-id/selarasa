import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import OutletChannelSettingsForm from '../OutletChannelSettingsForm.vue';
import type { SalesChannel } from '../../types/salesChannel';

const channel = (overrides: Partial<SalesChannel> = {}): SalesChannel => ({
  id: 1,
  code: 'dine_in',
  name: 'Dine In',
  channel_type: 'direct',
  is_default: true,
  sort_order: 0,
  is_active: true,
  version: 0,
  outlet_setting: null,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const props = (overrides: Record<string, unknown> = {}) => ({
  channel: channel(),
  setting: null,
  canManage: true,
  saving: false,
  notFound: false,
  validationErrors: {},
  errorMessage: null,
  ...overrides,
});

describe('OutletChannelSettingsForm', () => {
  it('renders field errors returned by the backend', () => {
    const wrapper = mount(OutletChannelSettingsForm, {
      props: props({
        validationErrors: { tax_rate_percent: ['The tax rate must be between 0 and 100.'] },
      }),
    });

    expect(wrapper.text()).toContain('The tax rate must be between 0 and 100.');
  });

  it('starts an unconfigured default channel open and hides the save button from a manager', () => {
    const wrapper = mount(OutletChannelSettingsForm, {
      props: props({ canManage: false }),
    });

    expect(wrapper.find('input[type="checkbox"]').element).toHaveProperty('checked', true);
    expect(wrapper.find('button[type="submit"]').exists()).toBe(false);
  });
});
