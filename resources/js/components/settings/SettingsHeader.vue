<script setup lang="ts">
/** The title of a settings page (the page's h1) and one line under it. */
defineProps<{ title: string; description?: string }>();
</script>

<template>
    <header class="px-1 pb-2">
        <h1 class="type-headline-small text-on-surface">{{ title }}</h1>
        <p
            v-if="description"
            class="mt-1 type-body-medium text-on-surface-variant"
        >
            {{ description }}
        </p>
    </header>
</template>
