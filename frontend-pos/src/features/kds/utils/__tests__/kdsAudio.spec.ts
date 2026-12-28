// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const createMockAudioContext = () => {
  const oscillator = {
    type: 'sine',
    frequency: { setValueAtTime: vi.fn() },
    connect: vi.fn(),
    start: vi.fn(),
    stop: vi.fn(),
  };
  const gain = {
    gain: {
      setValueAtTime: vi.fn(),
      exponentialRampToValueAtTime: vi.fn(),
    },
    connect: vi.fn(),
  };

  return {
    state: 'running' as AudioContextState,
    currentTime: 0,
    destination: {},
    resume: vi.fn(async () => undefined),
    createOscillator: vi.fn(() => oscillator),
    createGain: vi.fn(() => gain),
    oscillator,
    gain,
  };
};

describe('kdsAudio lifecycle', () => {
  beforeEach(() => {
    vi.resetModules();
    vi.clearAllMocks();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('does not construct AudioContext before user unlock and reuses the unlocked instance', async () => {
    const context = createMockAudioContext();
    const AudioContextSpy = vi.fn(function MockAudioContext() {
      return context;
    });
    Object.defineProperty(window, 'AudioContext', {
      value: AudioContextSpy,
      configurable: true,
      writable: true,
    });

    const { playKdsChime, unlockKdsAudio } = await import('../kdsAudio');

    await playKdsChime('new');
    expect(AudioContextSpy).not.toHaveBeenCalled();
    expect(context.createOscillator).not.toHaveBeenCalled();

    const unlocked = await unlockKdsAudio();
    expect(unlocked).toBe(true);
    expect(AudioContextSpy).toHaveBeenCalledTimes(1);

    await playKdsChime('void');
    expect(AudioContextSpy).toHaveBeenCalledTimes(1);
    expect(context.createOscillator).toHaveBeenCalledTimes(1);
    expect(context.createGain).toHaveBeenCalledTimes(1);
    expect(context.oscillator.start).toHaveBeenCalledTimes(1);

    await playKdsChime('new');
    expect(AudioContextSpy).toHaveBeenCalledTimes(1);
    expect(context.createOscillator).toHaveBeenCalledTimes(2);
  });
});
