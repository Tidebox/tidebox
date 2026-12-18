<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import type { Component, VNode } from 'vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { SharedProps } from '@/types/shared';

// A standalone page: it must render for guests, for signed-in users and
// when the application shell itself cannot be built, so it opts out of the
// default layout with a pass-through render function.
defineOptions({
    // Inertia types the second argument as a component; at runtime it is the
    // already created page vnode, which is returned untouched.
    layout: (_h: unknown, page: Component): VNode => page as unknown as VNode,
});

const props = defineProps<{
    status: number;
    /** Where "home" is; null where there is no file manager (share host). */
    homeUrl?: string | null;
}>();

type Kind = {
    icon: string;
    titleKey: string;
    descriptionKey: string;
    /** Trying the same address again can help. */
    retry: boolean;
    tone: 'neutral' | 'warning' | 'error';
};

const KINDS: Record<number, Kind> = {
    403: {
        icon: 'lock',
        titleKey: 'errors.title.forbidden',
        descriptionKey: 'errors.description.forbidden',
        retry: false,
        tone: 'warning',
    },
    404: {
        icon: 'travel_explore',
        titleKey: 'errors.title.notFound',
        descriptionKey: 'errors.description.notFound',
        retry: false,
        tone: 'neutral',
    },
    405: {
        icon: 'block',
        titleKey: 'errors.title.notAllowed',
        descriptionKey: 'errors.description.notAllowed',
        retry: false,
        tone: 'neutral',
    },
    413: {
        icon: 'upload_file',
        titleKey: 'errors.title.tooLarge',
        descriptionKey: 'errors.description.tooLarge',
        retry: false,
        tone: 'warning',
    },
    429: {
        icon: 'hourglass_top',
        titleKey: 'errors.title.tooManyRequests',
        descriptionKey: 'errors.description.tooManyRequests',
        retry: true,
        tone: 'warning',
    },
    500: {
        icon: 'error',
        titleKey: 'errors.title.serverError',
        descriptionKey: 'errors.description.serverError',
        retry: true,
        tone: 'error',
    },
    503: {
        icon: 'construction',
        titleKey: 'errors.title.unavailable',
        descriptionKey: 'errors.description.unavailable',
        retry: true,
        tone: 'warning',
    },
};

const GENERIC: Kind = {
    icon: 'error',
    titleKey: 'errors.title.generic',
    descriptionKey: 'errors.description.generic',
    retry: true,
    tone: 'error',
};

const { t } = useI18n();
const page = usePage();
const shared = computed(() => page.props as unknown as Partial<SharedProps>);

const kind = computed(() => KINDS[props.status] ?? GENERIC);
const title = computed(() => t(kind.value.titleKey));
const appName = computed(() => shared.value.name ?? 'Tidebox');
const signedIn = computed(() => Boolean(shared.value.auth?.user));

const toneClasses = computed(() => {
    switch (kind.value.tone) {
        case 'error':
            return 'bg-error-container text-on-error-container';
        case 'warning':
            return 'bg-tertiary-fixed text-on-tertiary-fixed-variant';
        default:
            return 'bg-primary-fixed text-on-primary-fixed-variant';
    }
});

// "Go back" only makes sense when this tab has somewhere to go back to.
const canGoBack = ref(false);

function goBack(): void {
    window.history.back();
}

function retry(): void {
    window.location.reload();
}

// During maintenance (503) the page looks after itself: it asks the server
// every few seconds and reloads as soon as the answer is no longer 503.
const AUTO_RETRY_MS = 8000;
const autoRetry = computed(() => props.status === 503);
let timer: number | undefined;

async function probe(): Promise<void> {
    if (document.visibilityState !== 'visible') {
        return;
    }

    try {
        const response = await fetch(window.location.href, {
            method: 'HEAD',
            cache: 'no-store',
            credentials: 'same-origin',
        });

        if (response.status !== 503) {
            window.location.reload();
        }
    } catch {
        // Still unreachable: keep waiting.
    }
}

onMounted(() => {
    canGoBack.value = window.history.length > 1;

    if (autoRetry.value) {
        timer = window.setInterval(probe, AUTO_RETRY_MS);
    }
});

onBeforeUnmount(() => {
    if (timer !== undefined) {
        window.clearInterval(timer);
    }
});
</script>

<template>
    <Head :title="title" />

    <div
        class="flex min-h-dvh flex-col bg-background font-sans text-on-background antialiased"
    >
        <header class="flex items-center gap-2.5 px-5 py-4 sm:px-8 sm:py-6">
            <img
                src="/favicon.svg"
                alt=""
                width="32"
                height="32"
                class="h-8 w-8 shrink-0"
                aria-hidden="true"
                draggable="false"
            />
            <span class="text-[15px] font-bold text-primary" v-text="appName" />
        </header>

        <main
            class="flex flex-1 items-center justify-center px-5 pt-4 pb-16 sm:px-8"
        >
            <div
                class="w-full max-w-md text-center"
                data-testid="error-page"
                :data-status="status"
            >
                <div
                    class="mx-auto mb-6 flex h-20 w-20 items-center justify-center rounded-3xl"
                    :class="toneClasses"
                >
                    <Icon :name="kind.icon" :size="40" />
                </div>

                <p
                    class="mb-2 text-[12px] font-semibold tracking-[0.12em] text-on-surface-variant uppercase"
                >
                    {{ t('errors.code', { status }) }}
                </p>

                <h1
                    class="mb-3 text-[26px] leading-tight font-bold tracking-[-0.01em] text-on-surface sm:text-[30px]"
                >
                    {{ title }}
                </h1>

                <p
                    class="mx-auto max-w-sm text-[15px] leading-relaxed text-on-surface-variant"
                >
                    {{ t(kind.descriptionKey) }}
                </p>

                <p
                    v-if="autoRetry"
                    class="mx-auto mt-4 flex max-w-sm items-center justify-center gap-2 text-[13px] text-on-surface-variant"
                    role="status"
                >
                    <Icon
                        name="progress_activity"
                        :size="16"
                        class="animate-spin"
                    />
                    {{ t('errors.autoRetry') }}
                </p>

                <div
                    class="mt-8 flex flex-col items-stretch justify-center gap-3 sm:flex-row sm:items-center"
                >
                    <button
                        v-if="kind.retry"
                        type="button"
                        class="inline-flex h-11 items-center justify-center gap-2 rounded-full bg-primary px-6 text-[14px] font-semibold text-on-primary transition-colors hover:bg-primary-container focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        @click="retry"
                    >
                        <Icon name="refresh" :size="18" />
                        {{ t('errors.actions.retry') }}
                    </button>

                    <Link
                        v-if="homeUrl"
                        :href="homeUrl"
                        class="inline-flex h-11 items-center justify-center gap-2 rounded-full px-6 text-[14px] font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        :class="
                            kind.retry
                                ? 'border border-outline-variant text-on-surface hover:bg-surface-container'
                                : 'bg-primary text-on-primary hover:bg-primary-container'
                        "
                    >
                        <Icon
                            :name="signedIn ? 'folder_open' : 'login'"
                            :size="18"
                        />
                        {{
                            signedIn
                                ? t('errors.actions.home')
                                : t('errors.actions.signIn')
                        }}
                    </Link>

                    <button
                        v-if="canGoBack"
                        type="button"
                        class="inline-flex h-11 items-center justify-center gap-2 rounded-full px-5 text-[14px] font-semibold text-primary transition-colors hover:bg-surface-container focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                        @click="goBack"
                    >
                        <Icon name="arrow_back" :size="18" />
                        {{ t('errors.actions.back') }}
                    </button>
                </div>
            </div>
        </main>
    </div>
</template>
