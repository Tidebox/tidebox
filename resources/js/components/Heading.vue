<script setup lang="ts">
type Props = {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
};

withDefaults(defineProps<Props>(), {
    variant: 'default',
});
</script>

<template>
    <header :class="variant === 'small' ? '' : 'mb-8 space-y-0.5'">
        <h2
            :class="
                variant === 'small'
                    ? 'mb-0.5 type-title-medium text-on-surface'
                    : 'type-headline-small text-on-surface'
            "
        >
            {{ title }}
        </h2>
        <p v-if="description" class="type-body-medium text-on-surface-variant">
            {{ description }}
        </p>
    </header>
</template>
