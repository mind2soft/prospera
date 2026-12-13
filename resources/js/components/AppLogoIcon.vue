<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <!-- Prospera mark: a sprout growing out of an open envelope. -->
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 32 32"
        fill="none"
        aria-hidden="true"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
        :class="className"
        v-bind="$attrs"
    >
        <!-- sprout: two leaves -->
        <path
            d="M15.5 13C13.5 8 10 6.5 6 7c.5 4 3.5 6.5 9.5 6Z"
            fill="currentColor"
            stroke="none"
        />
        <path
            d="M16.5 13c2-5 5.5-6.5 9.5-6-.5 4-3.5 6.5-9.5 6Z"
            fill="currentColor"
            stroke="none"
        />
        <!-- stem / P upright -->
        <path d="M16 13v6" />
        <!-- envelope pocket with open flap -->
        <path d="M7 17l9 6 9-6v7a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2Z" />
    </svg>
</template>
