<script setup lang="ts">
defineProps<{
  to: string;
  label: string;
}>();
</script>

<template>
  <router-link :to="to" custom v-slot="{ isActive, navigate, href }">
    <a
      :href="href"
      @click="navigate"
      :class="[
        'flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium transition-colors duration-300',
        isActive
          ? 'bg-primary/90 text-surface shadow-md backdrop-blur-sm'
          : 'text-text-secondary hover:bg-white/50 hover:text-text-primary hover:shadow-sm',
      ]"
    >
      <slot name="icon" :is-active="isActive" />
      <span>{{ label }}</span>
      <span
        v-if="isActive"
        class="ml-auto w-1.5 h-1.5 rounded-full bg-surface shadow-sm"
      ></span>
    </a>
  </router-link>
</template>
