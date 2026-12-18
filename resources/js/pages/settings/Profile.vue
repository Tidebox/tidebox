<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import AvatarDialog from '@/components/account/AvatarDialog.vue';
import UserAvatar from '@/components/account/UserAvatar.vue';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { send } from '@/routes/verification';

const { t } = useI18n();
const page = usePage();
const user = computed(() => page.props.auth.user);

// Its own picker, nested in the settings modal (the shell's one would open
// outside the modal's focus trap).
const avatarOpen = ref(false);

function changeAvatar(): void {
    avatarOpen.value = true;
}
</script>

<template>
    <Head :title="t('settings.profileSettings')" />

    <SettingsHeader
        :title="t('settings.profileHeading')"
        :description="t('settings.profileDescription')"
    />

    <!-- Who you are: the avatar, name and address -->
    <section
        class="flex flex-wrap items-center gap-4 rounded-3xl bg-surface-container-low p-5"
        data-settings-identity
    >
        <button
            type="button"
            class="group relative shrink-0 rounded-full focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface-container-low focus-visible:outline-none"
            :aria-label="t('shell.account.changeAvatar')"
            :title="t('shell.account.changeAvatar')"
            @click="changeAvatar"
        >
            <UserAvatar :size="72" />
            <span
                class="absolute -end-0.5 -bottom-0.5 flex size-7 items-center justify-center rounded-full bg-primary-container text-on-primary-container ring-3 ring-surface-container-low"
                aria-hidden="true"
            >
                <Icon name="edit" :size="16" />
            </span>
        </button>
        <div class="min-w-0 flex-1 basis-40">
            <p class="truncate type-title-large text-on-surface">
                {{ user.name }}
            </p>
            <p class="truncate type-body-medium text-on-surface-variant">
                {{ user.email }}
            </p>
        </div>
        <Button
            variant="outline"
            data-action="change-avatar"
            @click="changeAvatar"
        >
            <Icon name="face" :size="18" />
            {{ t('shell.account.changeAvatar') }}
        </Button>
    </section>

    <SettingsSection :title="t('settings.accountSection')" padded>
        <Form
            v-bind="ProfileController.update.form()"
            :options="{ preserveScroll: true }"
            class="grid gap-5"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="name">{{ t('auth.fields.name') }}</Label>
                <Input
                    id="name"
                    name="name"
                    :default-value="user.name"
                    required
                    autocomplete="name"
                    :placeholder="t('auth.fields.namePlaceholder')"
                />
                <InputError :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="email">{{ t('auth.fields.email') }}</Label>
                <Input
                    id="email"
                    type="email"
                    name="email"
                    :default-value="user.email"
                    required
                    autocomplete="username"
                    :placeholder="t('auth.fields.email')"
                />
                <InputError :message="errors.email" />
            </div>

            <div
                v-if="page.props.mustVerifyEmail && !user.email_verified_at"
                class="rounded-2xl bg-tertiary-container/50 px-4 py-3 type-body-medium text-on-surface"
            >
                {{ t('settings.unverifiedEmail') }}
                <Link
                    :href="send()"
                    as="button"
                    class="font-medium text-primary underline underline-offset-4"
                >
                    {{ t('settings.resendVerification') }}
                </Link>
                <p
                    v-if="page.props.status === 'verification-link-sent'"
                    class="mt-2 font-medium text-primary"
                >
                    {{ t('settings.verificationSent') }}
                </p>
            </div>

            <div class="flex justify-end">
                <Button
                    :disabled="processing"
                    data-test="update-profile-button"
                    >{{ t('settings.save') }}</Button
                >
            </div>
        </Form>
    </SettingsSection>

    <AvatarDialog v-model:open="avatarOpen" />
</template>
