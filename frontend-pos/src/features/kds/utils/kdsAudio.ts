/**
 * Small WebAudio chime for new KDS tickets. No audio asset is required and
 * any unsupported/blocked browser simply ignores the call.
 */
let sharedContext: AudioContext | null = null;

interface AudioContextConstructor {
  new (): AudioContext;
}

const getAudioContext = (): AudioContext | null => {
  if (typeof window === 'undefined') return null;
  const candidate =
    window.AudioContext ??
    (window as unknown as { webkitAudioContext?: AudioContextConstructor }).webkitAudioContext;
  if (!candidate) return null;

  try {
    sharedContext ??= new candidate();
    return sharedContext;
  } catch {
    return null;
  }
};

export const unlockKdsAudio = async (): Promise<boolean> => {
  const context = getAudioContext();
  if (!context) return false;
  try {
    if (context.state === 'suspended') {
      await context.resume();
    }
    return context.state === 'running';
  } catch {
    return false;
  }
};

export type KdsChimeKind = 'new' | 'void';

export const playKdsChime = async (kind: KdsChimeKind = 'new'): Promise<void> => {
  // Never create an AudioContext before a user gesture. unlockKdsAudio()
  // initializes the shared instance from the first interaction.
  const context = sharedContext;
  if (context === null) return;

  try {
    if (context.state === 'suspended') {
      await context.resume();
    }
    if (context.state !== 'running') return;
    const now = context.currentTime;
    const oscillator = context.createOscillator();
    const gain = context.createGain();
    oscillator.type = 'sine';

    if (kind === 'void') {
      // Descending two-note warning for an item void needing confirmation.
      oscillator.frequency.setValueAtTime(740, now);
      oscillator.frequency.setValueAtTime(440, now + 0.18);
      gain.gain.setValueAtTime(0.0001, now);
      gain.gain.exponentialRampToValueAtTime(0.22, now + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.44);
    } else {
      oscillator.frequency.setValueAtTime(880, now);
      oscillator.frequency.setValueAtTime(1175, now + 0.16);
      gain.gain.setValueAtTime(0.0001, now);
      gain.gain.exponentialRampToValueAtTime(0.2, now + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.36);
    }

    oscillator.connect(gain);
    gain.connect(context.destination);
    oscillator.start(now);
    oscillator.stop(now + (kind === 'void' ? 0.46 : 0.38));
  } catch {
    // Audio is best-effort only.
  }
};
