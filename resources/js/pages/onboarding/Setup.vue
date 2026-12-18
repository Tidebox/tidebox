<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { store } from '@/actions/App/Http/Controllers/Auth/SetupController';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import WizardSteps from '@/components/onboarding/WizardSteps.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { setLocale, supportedLocales } from '@/i18n';
import type { Locale } from '@/i18n';

/**
 * First run, steps 1 and 2 of the wizard: language and time zone, then
 * the owner account of a new instance. Reached from the link the installer
 * prints; without it (allowed false) only says where to find that link.
 * The account is created with the time zone; then /welcome goes on.
 */
const props = defineProps<{
    allowed: boolean;
    passwordRules: string;
    /** The server's current zone (tidebox.media_timezone). */
    timezone: string;
}>();

const { t, locale } = useI18n();

/** Prints the setup link again (the helper written by install/install.sh). */
const LINK_COMMAND = './tidebox link';

const step = ref<'welcome' | 'account'>('welcome');

function browserZone(): string | null {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || null;
    } catch {
        return null;
    }
}

/** Every zone the browser knows, or just the proposed one. */
function knownZones(): string[] {
    try {
        return Intl.supportedValuesOf('timeZone');
    } catch {
        return [];
    }
}

const zone = ref<string>(browserZone() ?? props.timezone);

const zones = computed(() => {
    const list = knownZones();

    return list.includes(zone.value) ? list : [zone.value, ...list];
});

function chooseLocale(value: Locale): void {
    setLocale(value);
}
</script>

<template>
    <Head :title="t('onboarding.setup.headTitle')" />

    <div
        v-if="!allowed"
        class="mx-auto mt-10 flex max-w-md flex-col items-center gap-3 rounded-3xl bg-surface-container-high px-5 py-6 text-center"
        data-setup="locked"
    >
        <Icon name="key" :size="28" class="text-primary" />
        <p class="type-title-medium text-on-surface">
            {{ t('onboarding.setup.lockedTitle') }}
        </p>
        <p class="type-body-medium text-on-surface-variant">
            {{ t('onboarding.setup.lockedText') }}
        </p>
        <code
            class="rounded-lg bg-surface-container-highest px-2 py-1 font-mono text-[13px] text-on-surface"
            >{{ LINK_COMMAND }}</code
        >
    </div>

    <template v-else>
        <WizardSteps :current="step === 'welcome' ? 1 : 2" />

        <!-- 1 · Welcome: language and time zone -->
        <div
            v-show="step === 'welcome'"
            class="grid gap-6"
            data-setup="welcome"
        >
            <div>
                <h1 class="type-headline-small text-on-surface">
                    {{ t('onboarding.welcome.title') }}
                </h1>
                <p class="mt-1 type-body-medium text-on-surface-variant">
                    {{ t('onboarding.welcome.text') }}
                </p>
            </div>

            <SettingsSection :title="t('onboarding.welcome.language')">
                <div
                    role="radiogroup"
                    :aria-label="t('onboarding.welcome.language')"
                    class="grid [&>[data-settings-row]+[data-settings-row]]:border-t [&>[data-settings-row]+[data-settings-row]]:border-outline-variant/60"
                >
                    <SettingsRow
                        v-for="option in supportedLocales"
                        :key="option.value"
                        clickable
                        icon="language"
                        :label="option.label"
                        role="radio"
                        :aria-checked="locale === option.value"
                        :lang="option.value"
                        :data-locale-option="option.value"
                        @click="chooseLocale(option.value)"
                    >
                        <Icon
                            :name="
                                locale === option.value
                                    ? 'radio_button_checked'
                                    : 'radio_button_unchecked'
                            "
                            :size="22"
                            :class="
                                locale === option.value
                                    ? 'text-primary'
                                    : 'text-on-surface-variant'
                            "
                        />
                    </SettingsRow>
                </div>
            </SettingsSection>

            <SettingsSection
                :title="t('onboarding.welcome.timezone')"
                :description="t('onboarding.welcome.timezoneHint')"
                padded
            >
                <Select v-model="zone">
                    <SelectTrigger
                        class="w-full"
                        :aria-label="t('onboarding.welcome.timezone')"
                        data-setup="timezone"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent class="max-h-80">
                        <SelectItem v-for="z in zones" :key="z" :value="z">
                            {{ z }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </SettingsSection>

            <div class="flex justify-end">
                <Button data-setup="next" @click="step = 'account'">
                    {{ t('onboarding.next') }}
                    <Icon name="arrow_forward" :size="18" />
                </Button>
            </div>
        </div>

        <!-- 2 · Account -->
        <Form
            v-show="step === 'account'"
            v-bind="store.form()"
            :reset-on-success="['password', 'password_confirmation']"
            v-slot="{ errors, processing }"
            class="grid gap-6"
            data-setup="form"
        >
            <div>
                <h1 class="type-headline-small text-on-surface">
                    {{ t('onboarding.setup.title') }}
                </h1>
                <p class="mt-1 type-body-medium text-on-surface-variant">
                    {{ t('onboarding.setup.description') }}
                </p>
            </div>

            <input type="hidden" name="timezone" :value="zone" />

            <div
                class="grid gap-6 rounded-3xl bg-surface-container-low p-4 sm:p-5"
            >
                <div class="grid gap-2">
                    <Label for="name">{{ t('auth.fields.name') }}</Label>
                    <Input
                        id="name"
                        type="text"
                        required
                        autocomplete="name"
                        name="name"
                        :placeholder="t('auth.fields.namePlaceholder')"
                    />
                    <InputError :message="errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="email">{{ t('auth.fields.email') }}</Label>
                    <Input
                        id="email"
                        type="email"
                        required
                        autocomplete="email"
                        name="email"
                        :placeholder="t('auth.fields.emailPlaceholder')"
                    />
                    <p class="type-body-small text-on-surface-variant">
                        {{ t('onboarding.setup.emailHint') }}
                    </p>
                    <InputError :message="errors.email" />
                </div>

                <div class="grid gap-2">
                    <Label for="password">{{
                        t('auth.fields.password')
                    }}</Label>
                    <PasswordInput
                        id="password"
                        required
                        autocomplete="new-password"
                        name="password"
                        :placeholder="t('auth.fields.password')"
                        :passwordrules="passwordRules"
                    />
                    <InputError :message="errors.password" />
                </div>

                <div class="grid gap-2">
                    <Label for="password_confirmation">{{
                        t('auth.fields.confirmPassword')
                    }}</Label>
                    <PasswordInput
                        id="password_confirmation"
                        required
                        autocomplete="new-password"
                        name="password_confirmation"
                        :placeholder="t('auth.fields.confirmPassword')"
                        :passwordrules="passwordRules"
                    />
                    <InputError :message="errors.password_confirmation" />
                </div>
                <InputError :message="errors.timezone" />
            </div>

            <div class="flex items-center justify-between gap-3">
                <Button
                    type="button"
                    variant="ghost"
                    data-setup="back"
                    @click="step = 'welcome'"
                >
                    <Icon name="arrow_back" :size="18" />
                    {{ t('onboarding.back') }}
                </Button>
                <Button type="submit" :disabled="processing">
                    <Spinner v-if="processing" />
                    {{ t('onboarding.setup.submit') }}
                </Button>
            </div>
        </Form>
    </template>
</template>
