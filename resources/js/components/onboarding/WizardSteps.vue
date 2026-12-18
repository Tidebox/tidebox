<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

/**
 * Where the owner is in the first-run wizard: one bar per step, filled up
 * to the current one, and "Step 2 of 5 · Account" below. The first two
 * steps live on /setup, the others on /welcome.
 */
const props = defineProps<{
    /** 1-based. */
    current: number;
}>();

const { t } = useI18n();

const STEPS = [
    'welcome',
    'account',
    'security',
    'features',
    'devices',
] as const;

const label = computed(() =>
    t('onboarding.steps.progress', {
        current: props.current,
        total: STEPS.length,
        name: t(`onboarding.steps.${STEPS[props.current - 1]}`),
    }),
);
</script>

<template>
    <div class="mb-6 grid gap-2" data-wizard-step="current">
        <div class="flex gap-1.5" aria-hidden="true">
            <span
                v-for="(step, index) in STEPS"
                :key="step"
                class="h-1.5 flex-1 rounded-full transition-colors"
                :class="
                    index < current
                        ? 'bg-primary'
                        : 'bg-surface-container-highest'
                "
            />
        </div>
        <p class="type-label-medium text-on-surface-variant">{{ label }}</p>
    </div>
</template>
