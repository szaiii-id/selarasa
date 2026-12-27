<script setup lang="ts">
defineProps<{
  to: string;
  label: string;
  badge?: number;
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
        v-if="badge !== undefined && badge > 0"
        data-testid="sidebar-nav-badge"
        class="ml-auto min-w-5 rounded-full bg-error px-1.5 py-0.5 text-center text-[10px] font-bold text-white shadow-sm"
      >
        {{ badge > 99 ? '99+' : badge }}
      </span>
      <span
        v-else-if="isActive"
        class="ml-auto w-1.5 h-1.5 rounded-full bg-surface shadow-sm"
      ></span>
    </a>
  </router-link>
</template>
