<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useCopyText } from '@/composables/useCopyText';
import type { PairedDevice, PairingCode } from '@/lib/devices';
import {
    createPairingCode,
    discardPairingCode,
    errorCode,
    fetchDevices,
    groupCode,
    needsPasswordConfirmation,
} from '@/lib/devices';

/**
 * "Pair a phone": shows a one-time QR code of
 * tidebox://pair?url=…&code=… for the Tidebox app, counts down its
 * five minutes, and watches the device list until the phone shows up.
 * Closing the dialog throws the code away.
 */
const props = defineProps<{
    /** Ids of the devices already paired, to recognise the new one. */
    knownIds: string[];
}>();

const emit = defineEmits<{
    paired: [device: PairedDevice];
}>();

const isOpen = defineModel<boolean>('open', { default: false });

const { t } = useI18n();
const { copyText, copiedKey, failedKey } = useCopyText();
const body = useTemplateRef<HTMLElement>('body');

type State = 'creating' | 'ready' | 'expired' | 'error';

const state = ref<State>('creating');
const errorKey = ref('generic');
const pairing = ref<PairingCode | null>(null);
const deadline = ref(0);
const now = ref(Date.now());

let clock: ReturnType<typeof setInterval> | undefined;
let watcher: ReturnType<typeof setTimeout> | undefined;
let generation = 0;
/** A code exists on the server that closing the dialog should discard. */
let codeLive = false;
/** The last look after the countdown reached zero has been asked for. */
let finalAsked = false;

const secondsLeft = computed(() =>
    Math.max(0, Math.ceil((deadline.value - now.value) / 1000)),
);

const countdown = computed(() => {
    const seconds = secondsLeft.value;

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
});

const groupedCode = computed(() =>
    pairing.value ? groupCode(pairing.value.code) : '',
);

function stopTimers() {
    clearInterval(clock);
    clearTimeout(watcher);
    clock = undefined;
    watcher = undefined;
}

async function create() {
    stopTimers();
    const current = ++generation;

    state.value = 'creating';
    pairing.value = null;

    try {
        const code = await createPairingCode();

        if (current !== generation || !isOpen.value) {
            return;
        }

        codeLive = true;
        pairing.value = code;
        deadline.value = Date.now() + code.expires_in * 1000;
        now.value = Date.now();
        state.value = 'ready';
        finalAsked = false;

        clock = setInterval(() => {
            now.value = Date.now();

            if (
                secondsLeft.value === 0 &&
                state.value === 'ready' &&
                !finalAsked
            ) {
                finalAsked = true;
                // One last look: the phone may have paired in the last second.
                void watchForDevice(current, true);
            }
        }, 1000);

        scheduleWatch(current);
    } catch (error) {
        if (current !== generation) {
            return;
        }

        if (needsPasswordConfirmation(error)) {
            isOpen.value = false;

            return;
        }

        const code = errorCode(error);

        errorKey.value =
            code === 'device_limit' || code === 'app_password_limit'
                ? code
                : (error as { response?: { status?: number } })?.response
                        ?.status === 429
                  ? 'throttled'
                  : 'generic';
        state.value = 'error';
    }
}

function scheduleWatch(current: number) {
    clearTimeout(watcher);
    watcher = setTimeout(() => void watchForDevice(current, false), 3000);
}

async function watchForDevice(current: number, final: boolean) {
    if (current !== generation || state.value !== 'ready') {
        return;
    }

    try {
        const { devices } = await fetchDevices();

        if (current !== generation || state.value !== 'ready') {
            return;
        }

        const added = devices.find(
            (device) => !props.knownIds.includes(device.id),
        );

        if (added) {
            codeLive = false;
            stopTimers();
            toast.success(t('devices.pairDialog.paired', { name: added.name }));
            emit('paired', added);
            isOpen.value = false;

            return;
        }
    } catch (error) {
        if (needsPasswordConfirmation(error)) {
            stopTimers();

            return;
        }
        // Otherwise keep watching: a passing network error is not fatal.
    }

    if (final || secondsLeft.value === 0) {
        stopTimers();
        codeLive = false;
        state.value = 'expired';

        return;
    }

    scheduleWatch(current);
}

function close() {
    generation++;
    stopTimers();

    if (codeLive) {
        codeLive = false;
        void discardPairingCode().catch(() => undefined);
    }
}

watch(
    isOpen,
    (open) => {
        if (open) {
            void create();
        } else {
            close();
        }
    },
    { immediate: true },
);

onBeforeUnmount(close);

function copy(key: string, value: string) {
    void copyText(key, value, body.value);
}
</script>

<template>
    <Dialog v-model:open="isOpen">
        <DialogContent class="sm:max-w-md" data-test="pair-device-dialog">
            <DialogHeader>
                <DialogTitle>{{ t('devices.pairDialog.title') }}</DialogTitle>
                <DialogDescription>
                    {{ t('devices.pairDialog.description') }}
                </DialogDescription>
            </DialogHeader>

            <div ref="body" class="min-w-0 space-y-4">
                <div
                    v-if="state === 'creating'"
                    class="flex flex-col items-center gap-3 py-10 text-sm text-muted-foreground"
                >
                    <Spinner />
                    {{ t('devices.pairDialog.creating') }}
                </div>

                <template v-else-if="state === 'ready' && pairing">
                    <Alert
                        v-if="pairing.behind_access"
                        variant="warning"
                        class="rounded-[1.125rem]"
                        data-test="pair-device-behind-access"
                    >
                        <Icon name="warning" :size="20" />
                        <AlertDescription>
                            {{
                                t('devices.pairDialog.behindAccess', {
                                    server: pairing.server,
                                })
                            }}
                        </AlertDescription>
                    </Alert>

                    <div class="flex flex-col items-center gap-3">
                        <div
                            class="rounded-2xl bg-white p-3 shadow-sm ring-1 ring-outline-variant"
                        >
                            <img
                                :src="pairing.qr"
                                :alt="t('devices.pairDialog.qrAlt')"
                                width="240"
                                height="240"
                                class="block h-[240px] w-[240px]"
                                data-test="pair-device-qr"
                            />
                        </div>
                        <p
                            class="flex items-center gap-2 text-sm text-muted-foreground tabular-nums"
                            aria-live="polite"
                        >
                            <Spinner />
                            {{ t('devices.pairDialog.waiting') }}
                            {{
                                t('devices.pairDialog.expiresIn', {
                                    time: countdown,
                                })
                            }}
                        </p>
                    </div>

                    <div
                        class="space-y-3 rounded-lg border border-border bg-muted/40 p-3"
                    >
                        <p class="text-xs text-muted-foreground">
                            {{ t('devices.pairDialog.manual') }}
                        </p>
                        <dl class="space-y-2 text-sm">
                            <div
                                v-for="row in [
                                    {
                                        key: 'server',
                                        label: t('devices.pairDialog.server'),
                                        shown: pairing.server,
                                        value: pairing.server,
                                    },
                                    {
                                        key: 'code',
                                        label: t('devices.pairDialog.code'),
                                        shown: groupedCode,
                                        value: pairing.code,
                                    },
                                ]"
                                :key="row.key"
                                class="flex items-start justify-between gap-3"
                            >
                                <div class="min-w-0">
                                    <dt class="text-xs text-muted-foreground">
                                        {{ row.label }}
                                    </dt>
                                    <dd
                                        class="font-mono text-[13px] break-all"
                                        :data-test="`pair-device-${row.key}`"
                                    >
                                        {{ row.shown }}
                                    </dd>
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    class="shrink-0"
                                    :aria-label="`${t('devices.pairDialog.copy')} ${row.label}`"
                                    @click="copy(row.key, row.value)"
                                >
                                    <Icon
                                        v-if="copiedKey === row.key"
                                        name="check"
                                        :size="16"
                                    />
                                    <Icon
                                        v-else
                                        name="content_copy"
                                        :size="16"
                                    />
                                    <span class="sr-only sm:not-sr-only">
                                        {{
                                            copiedKey === row.key
                                                ? t('devices.pairDialog.copied')
                                                : t('devices.pairDialog.copy')
                                        }}
                                    </span>
                                </Button>
                            </div>
                        </dl>
                        <p
                            v-if="failedKey"
                            class="text-xs text-error"
                            role="alert"
                        >
                            {{ t('devices.pairDialog.copyFailed') }}
                        </p>
                    </div>
                </template>

                <div
                    v-else
                    class="flex flex-col items-center gap-3 py-6 text-center"
                    role="alert"
                >
                    <p class="text-sm">
                        {{
                            state === 'expired'
                                ? t('devices.pairDialog.expired')
                                : t(`devices.pairDialog.errors.${errorKey}`)
                        }}
                    </p>
                    <Button
                        v-if="
                            state === 'expired' ||
                            errorKey === 'generic' ||
                            errorKey === 'throttled'
                        "
                        type="button"
                        variant="outline"
                        @click="create"
                    >
                        <Icon name="refresh" :size="16" />
                        {{ t('devices.pairDialog.newCode') }}
                    </Button>
                </div>
            </div>

            <DialogFooter>
                <Button type="button" variant="text" @click="isOpen = false">
                    {{ t('devices.pairDialog.close') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
