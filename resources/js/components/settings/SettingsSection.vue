<script setup lang="ts">
/**
 * A group of settings: an optional title in primary, then a rounded card
 * on surface-container-low. Rows (SettingsRow) sit in it edge to edge,
 * divided by thin lines, so a row's hover fills its whole width; free content (a form, a chart) passes `padded`.
 */
withDefaults(
    defineProps<{
        title?: string;
        description?: string;
        padded?: boolean;
    }>(),
    { title: undefined, description: undefined, padded: false },
);
</script>

<template>
    <section class="grid gap-2" data-settings-section>
        <header
            v-if="title || description || $slots.action"
            class="flex items-end gap-3 px-4"
        >
            <div class="min-w-0 flex-1">
                <h2 v-if="title" class="type-title-small text-primary">
                    {{ title }}
                </h2>
                <p
                    v-if="description"
                    class="mt-0.5 type-body-small text-on-surface-variant"
                >
                    {{ description }}
                </p>
            </div>
            <slot name="action" />
        </header>
        <div
            class="overflow-hidden rounded-3xl bg-surface-container-low"
            :class="
                padded
                    ? 'p-4 sm:p-5'
                    : '[&>[data-settings-row]+[data-settings-row]]:border-t [&>[data-settings-row]+[data-settings-row]]:border-outline-variant/60'
            "
        >
            <slot />
        </div>
    </section>
</template>
