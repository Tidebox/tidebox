<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';

const { t } = useI18n();
</script>

<template>
    <Head :title="t('share.expiredHeadTitle')" />

    <div
        class="flex min-h-screen flex-col items-center justify-center bg-background p-4 font-sans text-on-background antialiased sm:p-6"
    >
        <div
            class="w-full max-w-md rounded-2xl border border-outline-variant bg-surface-container-lowest p-6 text-center shadow-sm sm:p-10"
        >
            <div
                class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-full bg-error-container"
            >
                <Icon name="link_off" :size="32" class="text-error" />
            </div>
            <h1 class="mb-2 text-[20px] font-semibold text-on-surface">
                {{ t('share.expiredTitle') }}
            </h1>
            <p class="text-[14px] text-on-surface-variant">
                {{ t('share.expiredBody') }}
            </p>
        </div>

        <Link
            href="/"
            class="mt-6 flex items-center gap-2 text-[13px] font-medium text-on-surface-variant transition-colors hover:text-primary"
        >
            <img
                src="/favicon.svg"
                alt=""
                width="24"
                height="24"
                class="h-6 w-6 shrink-0"
                aria-hidden="true"
                draggable="false"
            />
            {{ t('share.poweredBy') }}
        </Link>
    </div>
</template>
