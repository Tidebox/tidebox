<script setup lang="ts">
import { Form, Head, Link, setLayoutProps, usePage } from '@inertiajs/vue3';
import { computed, watchEffect } from 'vue';
import { useI18n } from 'vue-i18n';
import { show as forgotPassword } from '@/actions/App/Http/Controllers/Auth/ForgotPasswordController';
import { update } from '@/actions/App/Http/Controllers/Auth/PasswordLinkController';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import type { SharedFeatures } from '@/types/shared';

/**
 * /reset/{token}: a password reset link an admin made, or asked for with
 * "Forgot password?". The person sets a new password and signs in again. A
 * used, expired or unknown link (account null) only says that it does not
 * work, and where to get another.
 */
const props = defineProps<{
    token: string;
    account: { name: string; email: string } | null;
    passwordRules: string;
}>();

const { t } = useI18n();
const page = usePage();

/** "Forgot password?" is open: a new link is one click away. */
const canAskAgain = computed(
    () =>
        (page.props.features as SharedFeatures | undefined)?.passwordReset ===
        true,
);

watchEffect(() => {
    setLayoutProps(
        props.account
            ? {
                  title: t('users.passwordLink.title'),
                  description: t('users.passwordLink.description', {
                      email: props.account.email,
                  }),
              }
            : { title: t('users.passwordLink.invalidTitle'), description: '' },
    );
});
</script>

<template>
    <Head :title="t('users.passwordLink.headTitle')" />

    <div
        v-if="!account"
        class="grid justify-items-center gap-5 text-center"
        data-password-link="invalid"
    >
        <span
            class="flex size-14 items-center justify-center rounded-2xl bg-surface-container-high text-on-surface-variant"
            aria-hidden="true"
        >
            <Icon name="link_off" :size="28" />
        </span>
        <p class="type-body-medium text-on-surface-variant">
            {{
                canAskAgain
                    ? t('users.passwordLink.invalidAskAgain')
                    : t('users.passwordLink.invalidText')
            }}
        </p>
        <Button v-if="canAskAgain" as-child>
            <Link :href="forgotPassword()">{{
                t('users.passwordLink.askAgain')
            }}</Link>
        </Button>
        <Button as-child :variant="canAskAgain ? 'text' : 'tonal'">
            <Link :href="login()">{{ t('users.invitation.toLogin') }}</Link>
        </Button>
    </div>

    <Form
        v-else
        v-bind="update.form(token)"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="grid gap-6"
        data-password-link="form"
    >
        <!-- For password managers: the account the new password is for. -->
        <Input
            type="email"
            name="email"
            autocomplete="username"
            :model-value="account.email"
            readonly
            class="sr-only"
            tabindex="-1"
            aria-hidden="true"
        />

        <div class="grid gap-2">
            <Label for="password">{{ t('auth.fields.newPassword') }}</Label>
            <PasswordInput
                id="password"
                required
                autofocus
                autocomplete="new-password"
                name="password"
                :placeholder="t('auth.fields.newPassword')"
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

        <Button
            type="submit"
            class="mt-2 w-full"
            :disabled="processing"
            data-password-link="submit"
        >
            <Spinner v-if="processing" />
            {{ t('users.passwordLink.submit') }}
        </Button>
    </Form>
</template>
