<script setup lang="ts">
import type { BadgeTone } from '../utils/recipeLabels';
import { BADGE_DOT_CLASSES, BADGE_TONE_CLASSES } from '../utils/recipeLabels';

withDefaults(
  defineProps<{
    label: string;
    tone?: BadgeTone;
  }>(),
  { tone: 'neutral' },
);
</script>

<template>
  <span
    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[10px] font-bold whitespace-nowrap"
    :class="BADGE_TONE_CLASSES[tone]"
  >
    <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="BADGE_DOT_CLASSES[tone]" aria-hidden="true"></span>
    {{ label }}
  </span>
</template>
