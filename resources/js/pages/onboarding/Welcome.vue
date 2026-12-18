<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    features as saveFeatures,
    finish,
} from '@/actions/App/Http/Controllers/Onboarding/WelcomeController';
import AndroidAppDownload from '@/components/AndroidAppDownload.vue';
import Icon from '@/components/Icon.vue';
import ManageDevices from '@/components/ManageDevices.vue';
import ManagePasskeys from '@/components/ManagePasskeys.vue';
import type { Props as ManagePasskeysProps } from '@/components/ManagePasskeys.vue';
import ManageTwoFactor from '@/components/ManageTwoFactor.vue';
import type { Props as ManageTwoFactorProps } from '@/components/ManageTwoFactor.vue';
import WizardSteps from '@/components/onboarding/WizardSteps.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { useCopyText } from '@/composables/useCopyText';
import { index as connections } from '@/routes/app-passwords';
import type { AndroidAppRelease, DavConnection } from '@/types/auth';

/**
 * First-run wizard, right after the account was created (steps 3 to 5
 * after /setup, 1 to 3 otherwise):
 * security (passkey, two-step verification), features (smart search,
 * trash, versions), devices (the phone app, a computer over WebDAV).
 * Every step can be skipped. The step survives the reloads that the
 * passkey and two-step forms cause (sessionStorage); "Finish" or "Skip
 * all" opens the files page for good.
 */
const props = defineProps<{
    /** The account was just made on /setup (wizard steps 1 and 2). */
    afterSetup: boolean;
    security: ManageTwoFactorProps & ManagePasskeysProps;
    features: {
        /** The ML service is installed (TIDEBOX_ML_URL set). */
        ml: boolean;
        mlOn: boolean;
        /** An admin: trash and versions (server-wide) are chosen here. */
        server: boolean;
        trashDays: number;
        trashChoices: number[];
        versionsKeep: number;
        versionChoices: number[];
    };
    devices: {
        androidApp: AndroidAppRelease | null;
        dav: DavConnection;
    };
}>();

const { t } = useI18n();
const { copyText, copiedKey } = useCopyText();

type Step = 'security' | 'features' | 'devices';
const STEPS: Step[] = ['security', 'features', 'devices'];
const STORAGE_KEY = 'tidebox.welcome.step';

const step = ref<Step>('security');

onMounted(() => {
    const saved = sessionStorage.getItem(STORAGE_KEY) as Step | null;

    if (saved && STEPS.includes(saved)) {
        step.value = saved;
    }
});

watch(step, (value) => {
    sessionStorage.setItem(STORAGE_KEY, value);
    window.scrollTo({ top: 0 });
});

/**
 * Right after /setup (its steps 1 and 2) these are steps 3 to 5; an
 * account made otherwise (an invite, tidebox:user) counts them 1 to 3.
 */
const current = computed(
    () => STEPS.indexOf(step.value) + (props.afterSetup ? 3 : 1),
);

const mlOn = ref(props.features.mlOn);
const trashDays = ref(props.features.trashDays);
const versionsKeep = ref(props.features.versionsKeep);
const saving = ref(false);
const finishing = ref(false);

/** A saved value that is not one of the choices stays offered. */
function choices(list: number[], value: number): number[] {
    return list.includes(value) ? list : [...list, value].sort((a, b) => a - b);
}

function next(): void {
    const index = STEPS.indexOf(step.value);
    step.value = STEPS[Math.min(index + 1, STEPS.length - 1)];
}

function back(): void {
    const index = STEPS.indexOf(step.value);
    step.value = STEPS[Math.max(index - 1, 0)];
}

function submitFeatures(): void {
    router.post(
        saveFeatures.url(),
        {
            ml: props.features.ml ? mlOn.value : undefined,
            // Server-wide: only an admin's wizard sends them.
            trash_days: props.features.server ? trashDays.value : undefined,
            versions_keep: props.features.server
                ? versionsKeep.value
                : undefined,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (saving.value = true),
            onFinish: () => (saving.value = false),
            onSuccess: () => next(),
        },
    );
}

function done(): void {
    router.post(
        finish.url(),
        {},
        {
            onStart: () => (finishing.value = true),
            onFinish: () => (finishing.value = false),
            onSuccess: () => sessionStorage.removeItem(STORAGE_KEY),
        },
    );
}
</script>

<template>
    <Head :title="t('onboarding.welcome.headTitle')" />

    <WizardSteps :current="current" :without-setup="!afterSetup" />

    <!-- 3 · Security -->
    <div v-if="step === 'security'" class="grid gap-6" data-welcome="security">
        <div>
            <h1 class="type-headline-small text-on-surface">
                {{ t('onboarding.security.title') }}
            </h1>
            <p class="mt-1 type-body-medium text-on-surface-variant">
                {{ t('onboarding.security.text') }}
            </p>
        </div>

        <ManagePasskeys
            :can-manage-passkeys="security.canManagePasskeys"
            :passkeys="security.passkeys"
        />
        <ManageTwoFactor
            :can-manage-two-factor="security.canManageTwoFactor"
            :requires-confirmation="security.requiresConfirmation"
            :two-factor-enabled="security.twoFactorEnabled"
        />
    </div>

    <!-- 4 · Features -->
    <div
        v-else-if="step === 'features'"
        class="grid gap-6"
        data-welcome="features"
    >
        <div>
            <h1 class="type-headline-small text-on-surface">
                {{ t('onboarding.features.title') }}
            </h1>
            <p class="mt-1 type-body-medium text-on-surface-variant">
                {{ t('onboarding.features.text') }}
            </p>
        </div>

        <SettingsSection>
            <SettingsRow
                icon="image_search"
                :label="t('onboarding.features.ml')"
                :description="
                    features.ml
                        ? t('onboarding.features.mlHint')
                        : t('onboarding.features.mlMissing')
                "
            >
                <Switch
                    v-if="features.ml"
                    v-model="mlOn"
                    :aria-label="t('onboarding.features.ml')"
                    data-feature="ml"
                />
            </SettingsRow>
        </SettingsSection>

        <SettingsSection
            v-if="features.server"
            :title="t('onboarding.features.trash')"
            :description="t('onboarding.features.trashHint')"
            padded
        >
            <div
                role="radiogroup"
                :aria-label="t('onboarding.features.trash')"
                class="flex flex-wrap gap-2"
            >
                <Button
                    v-for="days in choices(features.trashChoices, trashDays)"
                    :key="days"
                    size="sm"
                    role="radio"
                    :aria-checked="trashDays === days"
                    :variant="trashDays === days ? 'tonal' : 'outlined'"
                    :data-trash-days="days"
                    @click="trashDays = days"
                >
                    <Icon v-if="trashDays === days" name="check" :size="16" />
                    {{ t('onboarding.features.days', days) }}
                </Button>
            </div>
        </SettingsSection>

        <SettingsSection
            v-if="features.server"
            :title="t('onboarding.features.versions')"
            :description="t('onboarding.features.versionsHint')"
            padded
        >
            <div
                role="radiogroup"
                :aria-label="t('onboarding.features.versions')"
                class="flex flex-wrap gap-2"
            >
                <Button
                    v-for="keep in choices(
                        features.versionChoices,
                        versionsKeep,
                    )"
                    :key="keep"
                    size="sm"
                    role="radio"
                    :aria-checked="versionsKeep === keep"
                    :variant="versionsKeep === keep ? 'tonal' : 'outlined'"
                    :data-versions-keep="keep"
                    @click="versionsKeep = keep"
                >
                    <Icon
                        v-if="versionsKeep === keep"
                        name="check"
                        :size="16"
                    />
                    {{
                        keep === 0
                            ? t('onboarding.features.noVersions')
                            : t('onboarding.features.keepVersions', keep)
                    }}
                </Button>
            </div>
        </SettingsSection>
    </div>

    <!-- 5 · Devices -->
    <div v-else class="grid gap-6" data-welcome="devices">
        <div>
            <h1 class="type-headline-small text-on-surface">
                {{ t('onboarding.devices.title') }}
            </h1>
            <p class="mt-1 type-body-medium text-on-surface-variant">
                {{ t('onboarding.devices.text') }}
            </p>
        </div>

        <ManageDevices />
        <AndroidAppDownload :release="devices.androidApp" />

        <SettingsSection
            v-if="devices.dav.enabled && devices.dav.available"
            :title="t('onboarding.devices.computer')"
            :description="t('onboarding.devices.computerHint')"
        >
            <SettingsRow
                icon="computer"
                :label="devices.dav.url"
                :description="
                    t('onboarding.devices.davUser', {
                        user: devices.dav.username,
                    })
                "
            >
                <Button
                    size="sm"
                    variant="text"
                    data-copy="dav-url"
                    @click="copyText('dav', devices.dav.url)"
                >
                    <Icon
                        :name="copiedKey === 'dav' ? 'check' : 'content_copy'"
                        :size="18"
                    />
                    {{
                        copiedKey === 'dav'
                            ? t('onboarding.copied')
                            : t('onboarding.copy')
                    }}
                </Button>
            </SettingsRow>
            <SettingsRow
                icon="key"
                :label="t('onboarding.devices.passwords')"
                :description="t('onboarding.devices.passwordsHint')"
                :href="connections.url()"
            />
        </SettingsSection>
    </div>

    <!-- Navigation -->
    <div
        class="mt-8 flex flex-wrap items-center justify-between gap-3"
        data-welcome="nav"
    >
        <Button
            v-if="step !== 'security'"
            variant="ghost"
            data-welcome-back
            @click="back"
        >
            <Icon name="arrow_back" :size="18" />
            {{ t('onboarding.back') }}
        </Button>
        <Button
            v-else
            variant="ghost"
            :disabled="finishing"
            data-welcome-skip-all
            @click="done"
        >
            {{ t('onboarding.skipAll') }}
        </Button>

        <Button v-if="step === 'security'" data-welcome-next @click="next">
            {{ t('onboarding.next') }}
            <Icon name="arrow_forward" :size="18" />
        </Button>
        <Button
            v-else-if="step === 'features'"
            :disabled="saving"
            data-welcome-next
            @click="submitFeatures"
        >
            <Spinner v-if="saving" />
            {{ t('onboarding.next') }}
            <Icon v-if="!saving" name="arrow_forward" :size="18" />
        </Button>
        <Button v-else :disabled="finishing" data-welcome-finish @click="done">
            <Spinner v-if="finishing" />
            {{ t('onboarding.finish') }}
        </Button>
    </div>
</template>
