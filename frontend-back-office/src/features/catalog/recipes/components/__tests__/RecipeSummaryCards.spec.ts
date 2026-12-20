import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecipeSummaryCards from '../RecipeSummaryCards.vue';
import type { RecipeSummaryCounts } from '../../types/recipe';

const counts: RecipeSummaryCounts = {
  missing_recipe: 4,
  incomplete_hpp: 7,
  over_target: 3,
  negative_margin: 1,
};

const mountCards = (props: Record<string, unknown> = {}) =>
  mount(RecipeSummaryCards, {
    props: {
      counts,
      isLoading: false,
      errorMessage: null,
      activeKeys: [],
      ...props,
    },
  });

describe('RecipeSummaryCards.vue', () => {
  it('renders the four attention counters with their labels', () => {
    const wrapper = mountCards();
    const buttons = wrapper.findAll('button');

    expect(buttons).toHaveLength(4);
    expect(wrapper.text()).toContain('Belum punya resep');
    expect(wrapper.text()).toContain('HPP belum lengkap');
    expect(wrapper.text()).toContain('Melebihi target');
    expect(wrapper.text()).toContain('Margin negatif');
    expect(wrapper.text()).toContain('4');
    expect(wrapper.text()).toContain('7');
  });

  it('renders an en dash while a count has not loaded', () => {
    const wrapper = mountCards({ counts: { ...counts, missing_recipe: null } });

    expect(wrapper.findAll('button')[0]!.text()).toContain('–');
  });

  it('emits the summary key when a card is clicked', async () => {
    const wrapper = mountCards();

    await wrapper.findAll('button')[2]!.trigger('click');

    expect(wrapper.emitted('filter')).toEqual([['over_target']]);
  });

  it('marks the active filters with aria-pressed', () => {
    const wrapper = mountCards({ activeKeys: ['over_target'] });
    const buttons = wrapper.findAll('button');

    expect(buttons[2]!.attributes('aria-pressed')).toBe('true');
    expect(buttons[0]!.attributes('aria-pressed')).toBe('false');
  });

  it('offers a retry action when the summary failed to load', async () => {
    const wrapper = mountCards({ errorMessage: 'Sebagian ringkasan biaya gagal dimuat.' });

    const alert = wrapper.find('[role="alert"]');
    expect(alert.text()).toContain('Sebagian ringkasan biaya gagal dimuat.');

    await alert.find('button').trigger('click');

    expect(wrapper.emitted('retry')).toHaveLength(1);
  });
});
