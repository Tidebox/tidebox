<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { home } from '@/routes';

/**
 * The frame of the sign-in pages: one card in the middle of the theme's
 * background, with the logo, the page title and description, and the form.
 * The same on a computer and on a phone; whoever lands here already has
 * Tidebox, so there is no pitch.
 */
defineProps<{
    title?: string;
    description?: string;
}>();

const { t } = useI18n();
</script>

<template>
    <div
        class="flex min-h-dvh flex-col items-center justify-center bg-surface-container px-4 py-10 font-sans sm:px-6"
    >
        <main
            class="w-full max-w-[27rem] rounded-dialog bg-surface-container-lowest px-5 py-8 shadow-elevation-1 sm:px-10 sm:py-10"
        >
            <Link
                :href="home()"
                class="mx-auto mb-5 flex size-14 items-center justify-center rounded-2xl focus-ring"
                :aria-label="t('auth.layout.home')"
            >
                <img
                    src="/favicon.svg"
                    alt=""
                    width="56"
                    height="56"
                    class="size-14"
                    draggable="false"
                />
            </Link>
            <div class="mb-8 text-center">
                <h1 class="type-headline-small text-on-surface">
                    {{ title }}
                </h1>
                <p
                    v-if="description"
                    class="mt-1.5 type-body-medium text-on-surface-variant"
                >
                    {{ description }}
                </p>
            </div>
            <slot />
        </main>

        <Link
            :href="home()"
            class="mt-6 flex items-center gap-1.5 rounded-full px-3 py-1.5 type-label-large text-on-surface-variant focus-ring transition-colors hover:bg-on-surface/8 hover:text-on-surface"
        >
            <Icon name="arrow_back" :size="18" />
            {{ t('auth.layout.backHome') }}
        </Link>
    </div>
</template>
