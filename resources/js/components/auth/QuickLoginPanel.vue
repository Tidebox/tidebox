<script setup lang="ts">
import axios, { isAxiosError } from 'axios';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    destroy,
    show,
    store,
} from '@/actions/App/Http/Controllers/Auth/QuickLoginController';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useCopyText } from '@/composables/useCopyText';

/**
 * "Sign in with your phone" on the login page: asks the server for a
 * quick sign-in request, shows its QR code and match number, and polls
 * until a signed-in phone approved or denied it. On approval the server
 * has already signed this browser in; the panel only navigates on.
 */

const props = withDefaults(
    defineProps<{
        /**
         * The e-mail typed into the login form, if any. Sent with every new
         * code: the server binds the request to that account, so only its
         * phones can see and approve it. The answer does not say whether
         * the address has an account.
         */
        email?: string;
    }>(),
    { email: '' },
);

const emit = defineEmits<{
    /** Back to the password form. */
    cancel: [];
}>();

type Created = {
    id: string;
    url: string;
    qr: string;
    match_number: number;
    expires_in: number;
    poll_interval: number;
};

type PollAnswer =
    | { status: 'pending'; expires_in: number }
    | { status: 'signed_in'; redirect: string }
    | { status: 'denied' | 'expired' | 'consumed' };

type State =
    | 'creating'
    | 'waiting'
    | 'signedIn'
    | 'denied'
    | 'expired'
    | 'lost'
    | 'error';

const { t } = useI18n();
const { copyText, copiedKey } = useCopyText();

const state = ref<State>('creating');
const errorKey = ref<string>('generic');
const request = ref<Created | null>(null);
/** Date.now() at which the request expires, from the server's countdown. */
const deadline = ref(0);
const now = ref(Date.now());

const root = useTemplateRef<HTMLElement>('root');

let pollTimer: ReturnType<typeof setTimeout> | undefined;
let clockTimer: ReturnType<typeof setInterval> | undefined;
let polling = false;
let disposed = false;
/** Bumped by every new request, so answers about an older one are ignored. */
let generation = 0;

const secondsLeft = computed(() =>
    Math.max(0, Math.ceil((deadline.value - now.value) / 1000)),
);

const countdown = computed(() => {
    const seconds = secondsLeft.value;

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
});

const message = computed(() => {
    switch (state.value) {
        case 'signedIn':
            return t('devices.quickLogin.signedIn');
        case 'denied':
            return t('devices.quickLogin.denied');
        case 'expired':
            return t('devices.quickLogin.expired');
        case 'lost':
            return t('devices.quickLogin.lost');
        case 'error':
            return t(`devices.quickLogin.errors.${errorKey.value}`);
        default:
            return '';
    }
});

const finished = computed(() =>
    ['denied', 'expired', 'lost', 'error'].includes(state.value),
);

function stopTimers() {
    clearTimeout(pollTimer);
    clearInterval(clockTimer);
    pollTimer = undefined;
    clockTimer = undefined;
}

function errorFor(error: unknown): string {
    if (!isAxiosError(error)) {
        return 'generic';
    }

    if (!error.response) {
        return 'network';
    }

    const code = (error.response.data as { code?: unknown } | undefined)?.code;

    switch (true) {
        case code === 'quick_login_disabled':
            return 'disabled';
        case code === 'busy':
            return 'busy';
        case error.response.status === 429:
            return 'throttled';
        case error.response.status === 419:
            return 'sessionExpired';
        default:
            return 'generic';
    }
}

async function start() {
    stopTimers();
    const current = ++generation;

    // A code still on screen is given up first (the server also does it).
    const previous = request.value;

    if (previous && state.value === 'waiting') {
        void axios.delete(destroy.url(previous.id)).catch(() => undefined);
    }

    request.value = null;
    state.value = 'creating';

    try {
        const email = props.email.trim();
        const response = await axios.post<Created>(
            store.url(),
            email === '' ? {} : { email },
        );

        if (disposed || current !== generation) {
            return;
        }

        // Anything but the expected JSON means this browser was signed in
        // meanwhile (the route is for guests and redirected): reload.
        if (
            typeof response.data !== 'object' ||
            response.data === null ||
            typeof response.data.id !== 'string' ||
            typeof response.data.qr !== 'string'
        ) {
            window.location.reload();

            return;
        }

        request.value = response.data;
        deadline.value = Date.now() + response.data.expires_in * 1000;
        now.value = Date.now();
        state.value = 'waiting';

        clockTimer = setInterval(() => {
            now.value = Date.now();
        }, 1000);

        schedulePoll(response.data.poll_interval);
    } catch (error) {
        if (disposed || current !== generation) {
            return;
        }

        errorKey.value = errorFor(error);
        state.value = 'error';
    }
}

function schedulePoll(seconds: number) {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(() => void poll(), Math.max(1, seconds) * 1000);
}

async function poll() {
    const current = request.value;

    if (!current || state.value !== 'waiting' || polling || disposed) {
        return;
    }

    const asked = generation;
    polling = true;

    try {
        const response = await axios.get<PollAnswer>(show.url(current.id));

        if (disposed || asked !== generation) {
            return;
        }

        const answer = response.data;

        switch (answer.status) {
            case 'pending':
                deadline.value = Date.now() + answer.expires_in * 1000;
                schedulePoll(current.poll_interval);
                break;
            case 'signed_in':
                stopTimers();
                state.value = 'signedIn';
                // A full page load: the session (and its CSRF token) was
                // renewed when the browser was signed in.
                window.location.assign(answer.redirect || '/files');
                break;
            case 'denied':
                stopTimers();
                state.value = 'denied';
                break;
            default:
                stopTimers();
                state.value = 'expired';
        }
    } catch (error) {
        if (disposed || asked !== generation) {
            return;
        }

        if (isAxiosError(error) && error.response?.status === 404) {
            stopTimers();
            state.value = 'lost';
        } else if (isAxiosError(error) && error.response?.status === 429) {
            const retry = Number(error.response.headers['retry-after']);
            schedulePoll(Number.isFinite(retry) && retry > 0 ? retry : 10);
        } else {
            // Network trouble or a server error: keep trying, a little slower.
            schedulePoll(current.poll_interval * 2);
        }
    } finally {
        polling = false;
    }
}

// Background tabs run timers rarely; look again as soon as the tab is back.
function onVisibilityChange() {
    if (document.visibilityState === 'visible' && state.value === 'waiting') {
        now.value = Date.now();
        void poll();
    }
}

function back() {
    const current = request.value;

    if (current && state.value === 'waiting') {
        void axios.delete(destroy.url(current.id)).catch(() => undefined);
    }

    generation++;
    stopTimers();
    emit('cancel');
}

/** "Show a new code"; after an expired page session only a reload helps. */
function retry() {
    if (state.value === 'error' && errorKey.value === 'sessionExpired') {
        window.location.reload();

        return;
    }

    void start();
}

function copyLink() {
    if (request.value) {
        void copyText('link', request.value.url, root.value);
    }
}

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibilityChange);
    void start();
});

onBeforeUnmount(() => {
    disposed = true;
    stopTimers();
    document.removeEventListener('visibilitychange', onVisibilityChange);
});
</script>

<template>
    <div ref="root" class="space-y-6" data-test="quick-login-panel">
        <p class="text-center text-sm text-muted-foreground">
            {{ t('devices.quickLogin.instructions') }}
        </p>

        <div
            v-if="state === 'creating'"
            class="flex flex-col items-center gap-3 py-10 text-sm text-muted-foreground"
        >
            <Spinner />
            {{ t('devices.quickLogin.creating') }}
        </div>

        <template
            v-else-if="request && (state === 'waiting' || state === 'signedIn')"
        >
            <div class="flex flex-col items-center gap-4">
                <div
                    class="rounded-2xl bg-white p-3 shadow-sm ring-1 ring-outline-variant"
                    :class="{ 'opacity-40': state === 'signedIn' }"
                >
                    <img
                        :src="request.qr"
                        :alt="t('devices.quickLogin.qrAlt')"
                        width="220"
                        height="220"
                        class="block h-[220px] w-[220px]"
                        data-test="quick-login-qr"
                    />
                </div>

                <div class="text-center">
                    <p
                        class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    >
                        {{ t('devices.quickLogin.matchLabel') }}
                    </p>
                    <p
                        class="font-mono text-5xl font-bold tracking-widest tabular-nums"
                        data-test="quick-login-match"
                    >
                        {{ request.match_number }}
                    </p>
                </div>

                <p
                    class="flex items-center gap-2 text-sm text-muted-foreground"
                    aria-live="polite"
                >
                    <Spinner v-if="state === 'waiting'" />
                    <Icon v-else name="check" :size="16" class="text-success" />
                    <span v-if="state === 'waiting'">
                        {{ t('devices.quickLogin.waiting') }}
                        <span class="tabular-nums">
                            {{
                                t('devices.quickLogin.expiresIn', {
                                    time: countdown,
                                })
                            }}
                        </span>
                    </span>
                    <span v-else>{{ message }}</span>
                </p>

                <p
                    v-if="email.trim() !== '' && state === 'waiting'"
                    class="max-w-full text-center text-xs break-words text-muted-foreground"
                    data-test="quick-login-account"
                >
                    {{
                        t('devices.quickLogin.forAccount', {
                            email: email.trim(),
                        })
                    }}
                </p>
            </div>

            <div
                v-if="state === 'waiting'"
                class="space-y-2 rounded-lg border border-border bg-muted/40 p-3 text-xs text-muted-foreground"
            >
                <p>{{ t('devices.quickLogin.linkHint') }}</p>
                <div class="flex items-center gap-2">
                    <code
                        class="min-w-0 flex-1 truncate font-mono"
                        :title="request.url"
                        >{{ request.url }}</code
                    >
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="shrink-0"
                        @click="copyLink"
                    >
                        <Icon
                            v-if="copiedKey === 'link'"
                            name="check"
                            :size="16"
                        />
                        <Icon v-else name="content_copy" :size="16" />
                        {{
                            copiedKey === 'link'
                                ? t('devices.quickLogin.linkCopied')
                                : t('devices.quickLogin.copyLink')
                        }}
                    </Button>
                </div>
            </div>
        </template>

        <div
            v-else-if="finished"
            class="flex flex-col items-center gap-4 py-6 text-center"
            role="alert"
        >
            <div
                class="flex h-14 w-14 items-center justify-center rounded-2xl bg-muted"
            >
                <Icon
                    name="smartphone"
                    :size="28"
                    class="text-muted-foreground"
                />
            </div>
            <p class="text-sm" data-test="quick-login-message">
                {{ message }}
            </p>
            <Button
                v-if="!(state === 'error' && errorKey === 'disabled')"
                type="button"
                data-test="quick-login-retry"
                @click="retry"
            >
                <Icon name="refresh" :size="16" />
                {{ t('devices.quickLogin.newCode') }}
            </Button>
        </div>

        <div class="text-center">
            <Button
                type="button"
                variant="link"
                class="text-sm"
                :disabled="state === 'signedIn'"
                @click="back"
            >
                {{ t('devices.quickLogin.back') }}
            </Button>
        </div>
    </div>
</template>
