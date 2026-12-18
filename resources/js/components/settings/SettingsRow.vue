<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Icon from '@/components/Icon.vue';

/**
 * One setting in a SettingsSection: an optional icon, the label and its
 * value or explanation, and a control on the right (the `default` slot:
 * a switch, a button, a select). With `href` the whole row is a link with
 * a chevron; with `clickable` it is a button that emits `click`.
 */
const props = withDefaults(
    defineProps<{
        label: string;
        description?: string | null;
        icon?: string;
        href?: string;
        /** `href` is another site: a plain link opening a new tab. */
        external?: boolean;
        clickable?: boolean;
        destructive?: boolean;
    }>(),
    {
        description: null,
        icon: undefined,
        href: undefined,
        external: false,
        clickable: false,
        destructive: false,
    },
);

defineEmits<{ click: [] }>();

const interactive = computed(() => !!props.href || props.clickable);
const tag = computed(() =>
    props.href
        ? props.external
            ? 'a'
            : Link
        : props.clickable
          ? 'button'
          : 'div',
);
</script>

<template>
    <component
        :is="tag"
        :href="href"
        :target="external ? '_blank' : undefined"
        :rel="external ? 'noopener noreferrer' : undefined"
        :type="clickable && !href ? 'button' : undefined"
        class="flex min-h-14 w-full items-center gap-4 px-5 py-3 text-start"
        :class="
            interactive
                ? 'transition-colors hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none focus-visible:ring-inset'
                : ''
        "
        data-settings-row
        @click="clickable ? $emit('click') : undefined"
    >
        <Icon
            v-if="icon"
            :name="icon"
            :size="22"
            class="shrink-0"
            :class="destructive ? 'text-error' : 'text-on-surface-variant'"
        />
        <span class="grid min-w-0 flex-1 gap-0.5">
            <span
                class="type-body-large"
                :class="destructive ? 'text-error' : 'text-on-surface'"
                >{{ label }}</span
            >
            <span
                v-if="description || $slots.description"
                class="type-body-medium break-words text-on-surface-variant"
            >
                <slot name="description">{{ description }}</slot>
            </span>
        </span>
        <span v-if="$slots.default" class="flex shrink-0 items-center gap-2">
            <slot />
        </span>
        <Icon
            v-else-if="href"
            :name="external ? 'open_in_new' : 'chevron_right'"
            :size="22"
            class="shrink-0 text-on-surface-variant"
        />
    </component>
</template>
