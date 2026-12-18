<script setup lang="ts">
import { h } from 'vue';
import { Toaster as SonnerPrimitive } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import { useAppearance } from '@/composables/useAppearance';
import 'vue-sonner/style.css';

// Toasts are floating pills (app.css, "Toasts"): a small tinted circle
// with an icon for the kind, the message, an optional action. The theme
// lives in app.css, keyed on the design tokens; `theme` only tells
// vue-sonner which of its own defaults to start from.
const { resolvedAppearance } = useAppearance();

const glyph = (name: string, spin = false) => () =>
    h(Icon, { name, size: 20, class: spin ? 'animate-spin' : undefined });

const icons = {
    success: glyph('check'),
    info: glyph('info'),
    warning: glyph('warning'),
    error: glyph('error'),
    loading: glyph('progress_activity', true),
    close: glyph('close'),
};
</script>

<template>
    <SonnerPrimitive
        :theme="resolvedAppearance"
        :icons="icons"
        class="toaster group"
        position="bottom-right"
    />
</template>
