import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecipeClearDialog from '../RecipeClearDialog.vue';

const mountDialog = (props: Record<string, unknown> = {}) =>
  mount(RecipeClearDialog, {
    props: {
      isOpen: true,
      isClearing: false,
      itemCount: 3,
      variantLabel: 'Nasi Goreng · Regular',
      errorMessage: null,
      validationErrors: {},
      ...props,
    },
    global: { stubs: { Teleport: true } },
  });

const submitButton = (wrapper: ReturnType<typeof mountDialog>) =>
  wrapper.findAll('button').find((button) => /osongkan/i.test(button.text()));

describe('RecipeClearDialog.vue', () => {
  it('explains what will be removed and requires a reason', async () => {
    const wrapper = mountDialog();

    expect(wrapper.text()).toContain('3 baris bahan akan dihapus.');
    expect(wrapper.text()).toContain('Nasi Goreng · Regular');
    expect(submitButton(wrapper)!.attributes('disabled')).toBeDefined();

    await wrapper.find('textarea').setValue('   ');
    expect(submitButton(wrapper)!.attributes('disabled')).toBeDefined();
  });

  it('emits the trimmed reason', async () => {
    const wrapper = mountDialog();

    await wrapper.find('textarea').setValue('  Resep lama tidak dipakai  ');
    await submitButton(wrapper)!.trigger('click');

    expect(wrapper.emitted('clear')?.[0]).toEqual(['Resep lama tidak dipakai']);
  });

  it('shows the server error and keeps the dialog open', () => {
    const wrapper = mountDialog({
      errorMessage: 'Resep telah diubah oleh pengguna lain.',
      validationErrors: { reason: ['Alasan maksimal 500 karakter.'] },
    });

    expect(wrapper.text()).toContain('Resep telah diubah oleh pengguna lain.');
    expect(wrapper.text()).toContain('Alasan maksimal 500 karakter.');
  });

  it('locks the dialog while clearing', () => {
    const wrapper = mountDialog({ isClearing: true });

    expect(submitButton(wrapper)!.attributes('disabled')).toBeDefined();
    expect(submitButton(wrapper)!.text()).toContain('Mengosongkan');
    expect(wrapper.findAll('button').find((button) => button.text() === 'Batal')!.attributes('disabled')).toBeDefined();
  });
});
