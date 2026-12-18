<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
    watchEffect,
} from 'vue';
import { useI18n } from 'vue-i18n';
import {
    approve as approveRoute,
    deny as denyRoute,
} from '@/actions/App/Http/Controllers/Auth/QuickLoginApprovalController';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useFormat } from '@/composables/useFormat';

/**
 * Where the quick sign-in QR code leads (/q/{secret}): a signed-in phone
 * sees who is asking and the match number, and approves or denies.
 */

type RequestDetails = {
    id: string;
    ip: string | null;
    browser: string | null;
    system: string | null;
    user_agent: string | null;
    created_at: string | null;
    expires_at: string;
    expires_in: number;
    /** Only while the request is pending. */
    match_number?: number;
};

type State =
    | 'pending'
    | 'approved'
    | 'consumed'
    | 'denied'
    | 'expired'
    | 'invalid'
    /** Opened for another account's e-mail: only that account can approve. */
    | 'other_account';

const props = defineProps<{
    secret: string | null;
    state: State;
    request: RequestDetails | null;
    account: { name: string; email: string };
    /** Seconds an approved request waits for its browser after expiry. */
    graceSeconds: number;
}>();

const { t } = useI18n();
const { formatDateTime, formatRelative } = useFormat();

watchEffect(() => {
    setLayoutProps({
        title:
            props.state === 'pending'
                ? t('devices.approve.title')
                : t('devices.approve.pageTitle'),
        description: '',
    });
});

// ── Countdown ────────────────────────────────────────────────────────────

const deadline = ref(0);
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;

watch(
    () => props.request?.expires_in,
    (seconds) => {
        deadline.value = Date.now() + (seconds ?? 0) * 1000;
        now.value = Date.now();
    },
    { immediate: true },
);

const secondsLeft = computed(() =>
    Math.max(0, Math.ceil((deadline.value - now.value) / 1000)),
);

const countdown = computed(() => {
    const seconds = secondsLeft.value;

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
});

// ── Refreshing ───────────────────────────────────────────────────────────

// While pending, the page asks the server again when the time is up (the
// request is then shown as expired). After approving, it watches until the
// other browser has picked the approval up.
let refreshTimer: ReturnType<typeof setTimeout> | undefined;
let refreshedAtZero = false;
let watchUntil = 0;
let disposed = false;

function reload() {
    router.reload({
        only: ['state', 'request'],
        // The state may well stay "approved": look again until it changes.
        onFinish: () => scheduleRefresh(),
    });
}

function scheduleRefresh() {
    clearTimeout(refreshTimer);

    if (!disposed && props.state === 'approved' && Date.now() < watchUntil) {
        refreshTimer = setTimeout(reload, 2000);
    }
}

watch(
    () => props.state,
    (state) => {
        if (state === 'approved' && watchUntil === 0) {
            watchUntil =
                Date.now() +
                ((props.request?.expires_in ?? 0) + props.graceSeconds + 5) *
                    1000;
        }

        scheduleRefresh();
    },
    { immediate: true },
);

watch(secondsLeft, (seconds) => {
    if (seconds === 0 && props.state === 'pending' && !refreshedAtZero) {
        refreshedAtZero = true;
        reload();
    }
});

onMounted(() => {
    clock = setInterval(() => {
        now.value = Date.now();
    }, 1000);
});

onBeforeUnmount(() => {
    disposed = true;
    clearInterval(clock);
    clearTimeout(refreshTimer);
});

// ── Deciding ─────────────────────────────────────────────────────────────

const busy = ref<'approve' | 'deny' | null>(null);

function decide(decision: 'approve' | 'deny') {
    if (!props.secret || busy.value) {
        return;
    }

    busy.value = decision;

    const url =
        decision === 'approve'
            ? approveRoute.url(props.secret)
            : denyRoute.url(props.secret);

    router.post(
        url,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                busy.value = null;
            },
        },
    );
}

// ── Display ──────────────────────────────────────────────────────────────

const rows = computed(() => {
    const request = props.request;

    if (!request) {
        return [];
    }

    const unknown = t('devices.approve.unknown');

    return [
        {
            key: 'browser',
            label: t('devices.approve.browser'),
            value: request.browser ?? unknown,
        },
        {
            key: 'system',
            label: t('devices.approve.system'),
            value: request.system ?? unknown,
        },
        {
            key: 'ip',
            label: t('devices.approve.ip'),
            value: request.ip ?? unknown,
        },
        {
            key: 'requested',
            label: t('devices.approve.requested'),
            value: request.created_at
                ? `${formatRelative(request.created_at)} (${formatDateTime(request.created_at)})`
                : unknown,
        },
    ];
});

const outcome = computed(() => {
    switch (props.state) {
        case 'approved':
            return {
                icon: 'check_circle',
                tone: 'text-success',
                title: t('devices.approve.states.approvedTitle'),
                text: t('devices.approve.states.approvedText'),
            };
        case 'consumed':
            return {
                icon: 'check_circle',
                tone: 'text-success',
                title: t('devices.approve.states.consumedTitle'),
                text: t('devices.approve.states.consumedText'),
            };
        case 'denied':
            return {
                icon: 'cancel',
                tone: 'text-destructive',
                title: t('devices.approve.states.deniedTitle'),
                text: t('devices.approve.states.deniedText'),
            };
        case 'expired':
            return {
                icon: 'schedule',
                tone: 'text-muted-foreground',
                title: t('devices.approve.states.expiredTitle'),
                text: t('devices.approve.states.expiredText'),
            };
        case 'other_account':
            return {
                icon: 'person_off',
                tone: 'text-muted-foreground',
                title: t('devices.approve.states.otherAccountTitle'),
                text: t('devices.approve.states.otherAccountText', {
                    email: props.account.email,
                }),
            };
        case 'invalid':
            return {
                icon: 'warning',
                tone: 'text-muted-foreground',
                title: t('devices.approve.states.invalidTitle'),
                text: t('devices.approve.states.invalidText'),
            };
        default:
            return null;
    }
});
</script>

<template>
    <Head :title="t('devices.approve.pageTitle')" />

    <div class="space-y-6" data-test="quick-login-approve">
        <template v-if="state === 'pending' && request">
            <p class="text-center text-sm text-muted-foreground">
                {{ t('devices.approve.intro', { email: account.email }) }}
            </p>

            <div
                class="flex gap-3 rounded-lg border border-warning/40 bg-warning-container p-3 text-sm text-on-warning-container"
                role="note"
            >
                <Icon
                    name="gpp_maybe"
                    :size="16"
                    class="mt-0.5 shrink-0 text-warning"
                />
                <p>{{ t('devices.approve.warning') }}</p>
            </div>

            <div class="text-center">
                <p
                    class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('devices.approve.matchLabel') }}
                </p>
                <p
                    class="font-mono text-6xl font-bold tracking-widest tabular-nums"
                    data-test="quick-login-approve-match"
                >
                    {{ request.match_number }}
                </p>
            </div>

            <dl
                class="divide-y divide-border overflow-hidden rounded-lg border border-border text-sm"
            >
                <div
                    v-for="row in rows"
                    :key="row.key"
                    class="flex items-start justify-between gap-4 px-4 py-2.5"
                >
                    <dt class="shrink-0 text-muted-foreground">
                        {{ row.label }}
                    </dt>
                    <dd class="min-w-0 text-right font-medium break-words">
                        {{ row.value }}
                    </dd>
                </div>
            </dl>

            <details
                v-if="request.user_agent"
                class="text-xs text-muted-foreground"
            >
                <summary class="cursor-pointer select-none">
                    {{ t('devices.approve.userAgent') }}
                </summary>
                <p class="mt-2 font-mono break-all">
                    {{ request.user_agent }}
                </p>
            </details>

            <p
                class="flex items-center justify-center gap-1.5 text-xs text-muted-foreground tabular-nums"
            >
                <Icon name="schedule" :size="14" />
                {{ t('devices.approve.expiresIn', { time: countdown }) }}
            </p>

            <div class="grid grid-cols-2 gap-3">
                <Button
                    type="button"
                    variant="outline"
                    class="w-full"
                    :disabled="busy !== null"
                    data-test="quick-login-deny"
                    @click="decide('deny')"
                >
                    <Spinner v-if="busy === 'deny'" />
                    <Icon v-else name="cancel" :size="16" />
                    {{
                        busy === 'deny'
                            ? t('devices.approve.denying')
                            : t('devices.approve.denyButton')
                    }}
                </Button>
                <Button
                    type="button"
                    class="w-full"
                    :disabled="busy !== null || secondsLeft === 0"
                    data-test="quick-login-approve-button"
                    @click="decide('approve')"
                >
                    <Spinner v-if="busy === 'approve'" />
                    <Icon v-else name="check_circle" :size="16" />
                    {{
                        busy === 'approve'
                            ? t('devices.approve.approving')
                            : t('devices.approve.approveButton')
                    }}
                </Button>
            </div>
        </template>

        <div
            v-else-if="outcome"
            class="flex flex-col items-center gap-3 py-4 text-center"
            role="status"
            data-test="quick-login-approve-outcome"
        >
            <Icon :name="outcome.icon" :size="48" :class="outcome.tone" />
            <p class="text-lg font-semibold">{{ outcome.title }}</p>
            <p class="text-sm text-muted-foreground">{{ outcome.text }}</p>
            <p
                v-if="state === 'approved' && request"
                class="flex items-center gap-2 text-xs text-muted-foreground"
            >
                <Spinner />
                {{ request.browser ?? t('devices.approve.unknown') }}
                <template v-if="request.system">
                    / {{ request.system }}
                </template>
            </p>
            <Button as-child variant="outline" class="mt-2">
                <Link href="/files">{{ t('devices.approve.goToFiles') }}</Link>
            </Button>
        </div>
    </div>
</template>
