<script setup lang="ts">
import { Time } from '@internationalized/date';
import type { TimeValue } from 'reka-ui';
import { TimeFieldInput, TimeFieldRoot } from 'reka-ui';
import { computed, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { Calendar } from '@/components/ui/calendar';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { chipClass } from '@/components/ui/select/styles';
import { Switch } from '@/components/ui/switch';
import { formatDate, formatDateTime } from '@/composables/useFormat';
import { EXPIRY_PRESETS, expiryForServer, toLocalInput } from '@/lib/shares';
import type {
    ExpiryChoice,
    ShareLink,
    SharePayload,
    SharePermission,
} from '@/lib/shares';

/**
 * The settings of one public link: permission, password and expiry. Used
 * for a new link (mode 'create') and to edit an existing one ('edit'),
 * where every field starts as "unchanged" and only what the owner touches
 * is sent.
 */
const props = withDefaults(
    defineProps<{
        mode: 'create' | 'edit';
        share?: ShareLink | null;
        isFolder: boolean;
        uploadAvailable?: boolean;
        busy?: boolean;
        serverErrors?: Record<string, string>;
    }>(),
    {
        share: null,
        uploadAvailable: false,
        busy: false,
        serverErrors: () => ({}),
    },
);

const emit = defineEmits<{
    submit: [payload: SharePayload];
    cancel: [];
}>();

const { t, locale } = useI18n();
const uid = useId();

const editing = computed(() => props.mode === 'edit' && props.share !== null);

// ── State ───────────────────────────────────────────────────────────────────
const permission = ref<SharePermission>(props.share?.permission ?? 'download');

/** create: 'none' | 'set'; edit: 'keep' | 'set' | 'remove'. */
type PasswordMode = 'none' | 'keep' | 'set' | 'remove';

const passwordMode = ref<PasswordMode>(
    editing.value ? (props.share?.has_password ? 'keep' : 'none') : 'none',
);
const password = ref('');
const revealPassword = ref(false);

const expiryChoice = ref<ExpiryChoice>(editing.value ? 'keep' : 'never');
const customExpiry = ref(
    toLocalInput(props.share?.expires_at ?? null) ||
        toLocalInput(Date.now() + 7 * 24 * 60 * 60 * 1000),
);

const localErrors = ref<Record<string, string>>({});
const showServerErrors = ref(true);

const errors = computed<Record<string, string>>(() => ({
    ...(showServerErrors.value ? props.serverErrors : {}),
    ...localErrors.value,
}));

watch(
    () => props.serverErrors,
    () => {
        showServerErrors.value = true;
    },
);

// Error messages go away as soon as the owner changes something.
watch([permission, passwordMode, password, expiryChoice, customExpiry], () => {
    localErrors.value = {};
    showServerErrors.value = false;
});

// Anyone holding an upload link can fill the folder up to the quota: a new
// upload link gets an expiry (one week) unless the owner already chose one,
// and the password field opens so a password is one step away.
/** The owner picked an expiry in the select (not set by the suggestion). */
const expiryTouched = ref(false);

watch(permission, (value) => {
    if (value !== 'upload' || editing.value) {
        return;
    }

    if (!expiryTouched.value && expiryChoice.value === 'never') {
        expiryChoice.value = '7d';
    }

    if (passwordMode.value === 'none') {
        passwordMode.value = 'set';
    }
});

/** An upload link that is open to anyone forever. */
const uploadUnprotected = computed(
    () =>
        permission.value === 'upload' &&
        (passwordMode.value === 'none' ||
            passwordMode.value === 'remove' ||
            (passwordMode.value === 'keep' && !props.share?.has_password)) &&
        (expiryChoice.value === 'never' ||
            (expiryChoice.value === 'keep' && !props.share?.expires_at)),
);

// ── Options ─────────────────────────────────────────────────────────────────
const permissionOptions = computed(() => {
    const options: {
        value: SharePermission;
        icon: string;
        label: string;
    }[] = [
        {
            value: 'download',
            icon: 'download',
            label: t('sharing.permissions.download'),
        },
        {
            value: 'view',
            icon: 'visibility',
            label: t('sharing.permissions.view'),
        },
    ];

    // Upload links are for folders; an existing one is always shown as it is.
    if (
        props.isFolder &&
        (props.uploadAvailable || props.share?.permission === 'upload')
    ) {
        options.push({
            value: 'upload',
            icon: 'upload',
            label: t('sharing.permissions.upload'),
        });
    }

    return options;
});

const expiryOptions = computed(() => {
    const options: { value: ExpiryChoice; label: string }[] = [];

    if (editing.value) {
        const current = props.share?.expires_at
            ? formatDateTime(props.share.expires_at)
            : t('sharing.expiry.never');

        options.push({
            value: 'keep',
            label: t('sharing.expiry.keepShort', { current }),
        });
    }

    for (const preset of EXPIRY_PRESETS) {
        options.push({
            value: preset.value,
            label: t(`sharing.expiry.${preset.value}`),
        });
    }

    return options;
});

const minCustom = computed(() => toLocalInput(Date.now()));

function onExpiryChoice(value: ExpiryChoice): void {
    expiryChoice.value = value;
    expiryTouched.value = true;
}

/** The switch of a link without a password (new, or edited without one). */
const passwordOn = computed({
    get: () => passwordMode.value === 'set',
    set: (on: boolean) => {
        passwordMode.value = on ? 'set' : 'none';
    },
});

// The custom expiry stays one "YYYY-MM-DDTHH:mm" string (what
// expiryForServer reads); the calendar edits the day, the time field the
// hour and minute.
const expiryDateOpen = ref(false);
const customDate = computed(() => customExpiry.value.slice(0, 10));
const customTime = computed<Time | undefined>(() => {
    const [hour, minute] = customExpiry.value.slice(11, 16).split(':');

    return hour !== undefined && minute !== undefined
        ? new Time(Number(hour), Number(minute))
        : undefined;
});

function pad2(value: number): string {
    return String(value).padStart(2, '0');
}

function onCustomDate(date: string | null): void {
    if (date === null) {
        return;
    }

    customExpiry.value = `${date}T${customExpiry.value.slice(11, 16) || '23:59'}`;
    expiryDateOpen.value = false;
}

function onCustomTime(time: TimeValue | undefined): void {
    if (!time) {
        return;
    }

    customExpiry.value = `${customDate.value}T${pad2(time.hour)}:${pad2(time.minute)}`;
}

const customDateLabel = computed(() => {
    const [year, month, day] = customDate.value.split('-').map(Number);

    return year && month && day
        ? formatDate(new Date(year, month - 1, day), { dateStyle: 'medium' })
        : '';
});

const fieldLook =
    'h-11 w-full rounded-xl border border-outline-variant bg-surface-container-low px-4 text-[14px] text-on-surface outline-none focus-visible:border-primary focus-visible:ring-1 focus-visible:ring-primary';

const passwordHasInput = computed(() => passwordMode.value === 'set');

// ── Submit ──────────────────────────────────────────────────────────────────
function submit() {
    if (props.busy) {
        return;
    }

    const found: Record<string, string> = {};
    const payload: SharePayload = {};

    if (!editing.value || permission.value !== props.share?.permission) {
        payload.permission = permission.value;
    }

    if (passwordMode.value === 'set') {
        if (password.value.length < 4) {
            found.password = t('sharing.errors.passwordShort');
        } else {
            payload.password = password.value;
        }
    } else if (passwordMode.value === 'remove') {
        payload.remove_password = true;
    }

    const expiry = expiryForServer(expiryChoice.value, customExpiry.value);

    if (!expiry.ok) {
        found.expires_at = t(`sharing.errors.${expiry.error}`);
    } else if (!expiry.omit) {
        payload.expires_at = expiry.value;
    }

    if (Object.keys(found).length > 0) {
        localErrors.value = found;

        return;
    }

    emit('submit', payload);
}
</script>

<template>
    <form
        class="grid grid-cols-[minmax(0,1fr)] gap-5"
        :data-share-form="mode"
        novalidate
        @submit.prevent="submit"
    >
        <!-- Permission: segmented button -->
        <fieldset>
            <legend class="mb-2 type-label-large text-on-surface-variant">
                {{ t('sharing.permissionQuestion') }}
            </legend>
            <div
                class="flex flex-col overflow-hidden rounded-3xl border border-outline sm:flex-row sm:rounded-full"
                role="radiogroup"
                :aria-label="t('sharing.permission')"
            >
                <button
                    v-for="option in permissionOptions"
                    :key="option.value"
                    type="button"
                    role="radio"
                    class="flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 px-3 py-1.5 text-center type-label-large transition-colors not-last:border-b not-last:border-outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary sm:px-2 sm:not-last:border-e sm:not-last:border-b-0"
                    :class="
                        permission === option.value
                            ? 'bg-secondary-container text-on-secondary-container'
                            : 'text-on-surface hover:bg-on-surface/8'
                    "
                    :aria-checked="permission === option.value"
                    :data-permission="option.value"
                    @click="permission = option.value"
                >
                    <Icon
                        :name="
                            permission === option.value ? 'check' : option.icon
                        "
                        :size="18"
                        class="shrink-0"
                    />
                    <span class="min-w-0 leading-tight">{{
                        option.label
                    }}</span>
                </button>
            </div>
            <p
                v-if="permission === 'view'"
                class="mt-2 flex gap-1.5 type-body-small text-on-surface-variant"
                data-hint="view-only"
            >
                <Icon name="info" :size="16" class="shrink-0" />
                <span>{{ t('sharing.viewOnlyHint') }}</span>
            </p>
            <template v-else-if="permission === 'upload'">
                <p
                    class="mt-2 flex gap-1.5 type-body-small text-on-surface-variant"
                    data-hint="upload"
                >
                    <Icon name="info" :size="16" class="shrink-0" />
                    <span>{{ t('sharing.uploadHint') }}</span>
                </p>
                <p
                    class="mt-1.5 flex gap-1.5 type-body-small"
                    :class="
                        uploadUnprotected
                            ? 'text-error'
                            : 'text-on-surface-variant'
                    "
                    data-hint="upload-protect"
                >
                    <Icon
                        :name="uploadUnprotected ? 'warning' : 'shield'"
                        :size="16"
                        class="shrink-0"
                    />
                    <span>{{
                        uploadUnprotected
                            ? t('sharing.uploadUnprotected')
                            : t('sharing.uploadSuggestion')
                    }}</span>
                </p>
            </template>
            <p
                v-if="errors.permission"
                class="mt-1.5 type-body-small text-error"
            >
                {{ errors.permission }}
            </p>
        </fieldset>

        <!-- Expiry: chips -->
        <fieldset>
            <legend class="mb-2 type-label-large text-on-surface-variant">
                {{ t('sharing.expires') }}
            </legend>
            <div
                class="flex flex-wrap gap-2"
                role="radiogroup"
                :aria-label="t('sharing.expires')"
                data-field="expiry"
            >
                <button
                    v-for="option in expiryOptions"
                    :key="option.value"
                    type="button"
                    role="radio"
                    :class="chipClass(expiryChoice === option.value)"
                    :aria-checked="expiryChoice === option.value"
                    :data-expiry="option.value"
                    @click="onExpiryChoice(option.value)"
                >
                    <Icon
                        v-if="expiryChoice === option.value"
                        name="check"
                        :size="18"
                    />
                    <Icon
                        v-else-if="option.value === 'custom'"
                        name="calendar_month"
                        :size="18"
                    />
                    {{ option.label }}
                </button>
            </div>
            <div
                v-if="expiryChoice === 'custom'"
                class="mt-3 grid grid-cols-[minmax(0,1fr)_auto] gap-2"
                role="group"
                :aria-label="t('sharing.expiryCustomLabel')"
            >
                <Popover v-model:open="expiryDateOpen">
                    <PopoverTrigger as-child>
                        <button
                            :id="`${uid}-expiry-custom`"
                            type="button"
                            :class="[
                                fieldLook,
                                'flex cursor-pointer items-center gap-2 text-start',
                            ]"
                            data-field="expiry-custom"
                        >
                            <Icon
                                name="calendar_month"
                                :size="18"
                                class="text-on-surface-variant"
                            />
                            <span class="truncate">{{ customDateLabel }}</span>
                        </button>
                    </PopoverTrigger>
                    <PopoverContent align="start" class="z-230 w-auto p-3">
                        <Calendar
                            :model-value="customDate"
                            :min="minCustom.slice(0, 10)"
                            :label="t('sharing.expiryCustomLabel')"
                            @update:model-value="onCustomDate"
                        />
                    </PopoverContent>
                </Popover>
                <TimeFieldRoot
                    v-slot="{ segments }"
                    :model-value="customTime"
                    :locale="locale === 'it' ? 'it-IT' : 'en-US'"
                    :hour-cycle="locale === 'it' ? 24 : 12"
                    granularity="minute"
                    :class="[
                        fieldLook,
                        'flex w-auto items-center gap-px px-3 focus-within:border-primary focus-within:ring-1 focus-within:ring-primary',
                    ]"
                    data-field="expiry-time"
                    @update:model-value="onCustomTime"
                >
                    <template v-for="(segment, index) in segments" :key="index">
                        <TimeFieldInput
                            v-if="segment.part === 'literal'"
                            :part="segment.part"
                            class="text-on-surface-variant"
                        >
                            {{ segment.value }}
                        </TimeFieldInput>
                        <TimeFieldInput
                            v-else
                            :part="segment.part"
                            class="rounded-sm px-0.5 tabular-nums outline-none focus:bg-primary focus:text-on-primary data-[placeholder]:text-on-surface-variant"
                        >
                            {{ segment.value }}
                        </TimeFieldInput>
                    </template>
                </TimeFieldRoot>
            </div>
            <p
                v-if="errors.expires_at"
                class="mt-1.5 type-body-small text-error"
            >
                {{ errors.expires_at }}
            </p>
        </fieldset>

        <!-- Password -->
        <fieldset>
            <!-- A link that has one: keep, change or remove it -->
            <template v-if="editing && share?.has_password">
                <legend class="mb-2 type-label-large text-on-surface-variant">
                    {{ t('sharing.password') }}
                </legend>
                <div
                    class="flex flex-wrap gap-2"
                    role="radiogroup"
                    :aria-label="t('sharing.password')"
                >
                    <button
                        v-for="choice in ['keep', 'set', 'remove'] as const"
                        :key="choice"
                        type="button"
                        role="radio"
                        :class="chipClass(passwordMode === choice)"
                        :aria-checked="passwordMode === choice"
                        :data-password-mode="choice"
                        @click="passwordMode = choice"
                    >
                        <Icon
                            v-if="passwordMode === choice"
                            name="check"
                            :size="18"
                        />
                        {{
                            t(
                                choice === 'keep'
                                    ? 'sharing.passwordKeep'
                                    : choice === 'set'
                                      ? 'sharing.passwordChange'
                                      : 'sharing.passwordRemove',
                            )
                        }}
                    </button>
                </div>
            </template>

            <!-- No password yet: a switch -->
            <template v-else>
                <legend class="sr-only">{{ t('sharing.password') }}</legend>
                <label
                    :for="`${uid}-password-switch`"
                    class="flex cursor-pointer items-center gap-3"
                >
                    <Icon
                        name="lock"
                        :size="20"
                        class="shrink-0 text-on-surface-variant"
                    />
                    <span class="flex-1 type-body-large text-on-surface">{{
                        t('sharing.passwordProtect')
                    }}</span>
                    <Switch
                        :id="`${uid}-password-switch`"
                        v-model="passwordOn"
                        :data-password-mode="passwordOn ? 'set' : 'none'"
                    />
                </label>
            </template>

            <div v-if="passwordHasInput" class="relative mt-3">
                <label :for="`${uid}-password`" class="sr-only">
                    {{ t('sharing.newPassword') }}
                </label>
                <input
                    :id="`${uid}-password`"
                    v-model="password"
                    :type="revealPassword ? 'text' : 'password'"
                    autocomplete="new-password"
                    maxlength="255"
                    :placeholder="t('sharing.passwordPlaceholder')"
                    :class="[fieldLook, 'pe-12']"
                    data-field="password"
                />
                <Button
                    variant="ghost"
                    size="icon"
                    class="absolute top-1/2 right-1 -translate-y-1/2"
                    :title="
                        revealPassword
                            ? t('sharing.hidePassword')
                            : t('sharing.showPassword')
                    "
                    :aria-label="
                        revealPassword
                            ? t('sharing.hidePassword')
                            : t('sharing.showPassword')
                    "
                    @click="revealPassword = !revealPassword"
                >
                    <Icon
                        :name="revealPassword ? 'visibility_off' : 'visibility'"
                        :size="20"
                    />
                </Button>
            </div>
            <p
                v-if="passwordMode === 'remove'"
                class="mt-2 type-body-small text-on-surface-variant"
            >
                {{ t('sharing.passwordRemoveHint') }}
            </p>
            <p
                v-else-if="
                    editing && passwordMode === 'set' && share?.has_password
                "
                class="mt-2 type-body-small text-on-surface-variant"
            >
                {{ t('sharing.passwordChangeHint') }}
            </p>
            <p v-if="errors.password" class="mt-1.5 type-body-small text-error">
                {{ errors.password }}
            </p>
        </fieldset>

        <div class="flex flex-wrap items-center justify-end gap-2">
            <Button
                type="button"
                variant="text"
                :disabled="busy"
                data-action="cancel-form"
                @click="emit('cancel')"
            >
                {{ t('common.cancel') }}
            </Button>
            <Button
                type="submit"
                :disabled="busy"
                :data-action="mode === 'create' ? 'create-link' : 'save-link'"
            >
                <Icon
                    :name="
                        busy
                            ? 'progress_activity'
                            : mode === 'create'
                              ? 'add_link'
                              : 'check'
                    "
                    :size="18"
                    :class="busy ? 'animate-spin' : ''"
                />
                {{
                    mode === 'create'
                        ? t('sharing.createLink')
                        : t('sharing.saveChanges')
                }}
            </Button>
        </div>
    </form>
</template>
