<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';

const props = defineProps<{ token: string }>();

const { t } = useI18n();

const form = useForm({ password: '' });

function submit() {
    form.post(`/s/${encodeURIComponent(props.token)}/unlock`, {
        onError: () => form.reset('password'),
    });
}
</script>

<template>
    <Head :title="t('share.protectedHeadTitle')" />

    <div
        class="flex min-h-screen flex-col items-center justify-center bg-background p-4 font-sans text-on-background antialiased sm:p-6"
    >
        <div
            class="w-full max-w-md rounded-2xl border border-outline-variant bg-surface-container-lowest p-6 shadow-sm sm:p-10"
        >
            <div
                class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-full bg-secondary-container"
            >
                <Icon name="lock" fill :size="32" class="text-primary" />
            </div>
            <h1
                class="mb-2 text-center text-[20px] font-semibold text-on-surface"
            >
                {{ t('share.protectedTitle') }}
            </h1>
            <p class="mb-6 text-center text-[14px] text-on-surface-variant">
                {{ t('share.protectedBody') }}
            </p>

            <form class="space-y-4" @submit.prevent="submit">
                <div>
                    <input
                        v-model="form.password"
                        type="password"
                        name="password"
                        autocomplete="current-password"
                        :placeholder="t('share.password')"
                        :aria-label="t('share.password')"
                        :aria-invalid="
                            form.errors.password ? 'true' : undefined
                        "
                        autofocus
                        class="w-full rounded-xl border bg-surface-container-low px-4 py-2.5 text-[14px] text-on-surface outline-none placeholder:text-on-surface-variant focus:ring-1"
                        :class="
                            form.errors.password
                                ? 'border-error focus:border-error focus:ring-error'
                                : 'border-outline-variant focus:border-primary focus:ring-primary'
                        "
                    />
                    <p
                        v-if="form.errors.password"
                        class="mt-1.5 text-[12px] text-error"
                        role="alert"
                    >
                        {{ form.errors.password }}
                    </p>
                </div>
                <button
                    type="submit"
                    :disabled="form.processing || !form.password"
                    class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-[14px] font-medium text-on-primary shadow-sm transition-colors hover:bg-primary-hover disabled:opacity-60"
                >
                    <Icon
                        v-if="form.processing"
                        name="progress_activity"
                        :size="18"
                        class="animate-spin"
                    />
                    {{ t('share.unlock') }}
                </button>
            </form>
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
