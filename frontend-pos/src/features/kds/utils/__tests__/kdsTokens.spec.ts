import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

const css = readFileSync(
  resolve(process.cwd(), 'src/features/kds/styles/kds-tokens.css'),
  'utf8',
);

const extractHexTokens = (block: string): Record<string, string> =>
  Object.fromEntries(
    [...block.matchAll(/--kds-([\w-]+):\s*(#[0-9a-fA-F]{6})/g)].map((match) => [
      match[1]!,
      match[2]!.toLowerCase(),
    ]),
  );

const darkBlock = css.match(/\.kds-root\s*\{([\s\S]*?)\n\}/)?.[1] ?? '';
const lightBlock = css.match(/\.kds-root\[data-kds-theme='light'\]\s*\{([\s\S]*?)\n\}/)?.[1] ?? '';

const dark = extractHexTokens(darkBlock);
const light = { ...dark, ...extractHexTokens(lightBlock) };

const luminance = (hex: string): number => {
  const channels = hex
    .replace('#', '')
    .match(/../g)!
    .map((part) => parseInt(part, 16) / 255)
    .map((value) => (value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4));

  return 0.2126 * channels[0]! + 0.7152 * channels[1]! + 0.0722 * channels[2]!;
};

const contrast = (foreground: string, background: string): number => {
  const a = luminance(foreground);
  const b = luminance(background);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
};

const foregroundPairs: Array<[string, string]> = [
  ['text-primary', 'card'],
  ['text-secondary', 'card'],
  ['sla-ok-text', 'card'],
  ['sla-warn-text', 'card'],
  ['sla-late-text', 'card'],
  ['sla-late-badge-text', 'card'],
  ['ready-text', 'card'],
  ['highlight-text', 'card'],
  ['void-text', 'void-bg'],
  ['void-text', 'void-bg-2'],
  ['note-text', 'note-bg'],
  ['on-ready', 'ready-text'],
  ['on-danger', 'danger-text'],
];

describe('KDS token contrast', () => {
  it('defines readable dark and light text tokens at WCAG AA >= 4.5:1', () => {
    expect(Object.keys(dark).length).toBeGreaterThan(20);
    expect(light['bg']).not.toBe(dark['bg']);

    for (const [themeName, tokens] of [
      ['graphite', dark],
      ['light', light],
    ] as const) {
      for (const [foreground, background] of foregroundPairs) {
        const fg = tokens[foreground];
        const bg = tokens[background];
        expect(fg, `${themeName}:--kds-${foreground}`).toBeDefined();
        expect(bg, `${themeName}:--kds-${background}`).toBeDefined();
        expect(
          contrast(fg!, bg!),
          `${themeName}: --kds-${foreground} on --kds-${background}`,
        ).toBeGreaterThanOrEqual(4.5);
      }
    }
  });
});
