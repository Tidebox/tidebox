<script setup lang="ts">
import { Form, Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { ref, watchEffect } from 'vue';
import { useI18n } from 'vue-i18n';
import { store } from '@/actions/App/Http/Controllers/Auth/InvitationController';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';

/**
 * /invite/{token}: someone an admin invited creates their account. An
 * e-mail fixed by the invite is shown and cannot be changed. A used,
 * expired or unknown link (invitation null) only says that it does not
 * work, the same for all three.
 */
const props = defineProps<{
    token: string;
    invitation: {
        email: string | null;
        name: string | null;
        /** The host name of this server. */
        server: string;
    } | null;
    passwordRules: string;
}>();

const { t } = useI18n();

watchEffect(() => {
    setLayoutProps(
        props.invitation
            ? {
                  title: t('users.invitation.title'),
                  description: t('users.invitation.description', {
                      server: props.invitation.server,
                  }),
              }
            : { title: t('users.invitation.invalidTitle'), description: '' },
    );
});

const name = ref(props.invitation?.name ?? '');
const email = ref(props.invitation?.email ?? '');
</script>

<template>
    <Head :title="t('users.invitation.headTitle')" />

    <div
        v-if="!invitation"
        class="grid justify-items-center gap-5 text-center"
        data-invitation="invalid"
    >
        <span
            class="flex size-14 items-center justify-center rounded-2xl bg-surface-container-high text-on-surface-variant"
            aria-hidden="true"
        >
            <Icon name="link_off" :size="28" />
        </span>
        <p class="type-body-medium text-on-surface-variant">
            {{ t('users.invitation.invalidText') }}
        </p>
        <Button as-child variant="tonal">
            <Link :href="login()">{{ t('users.invitation.toLogin') }}</Link>
        </Button>
    </div>

    <Form
        v-else
        v-bind="store.form(token)"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="grid gap-6"
        data-invitation="form"
    >
        <div class="grid gap-2">
            <Label for="name">{{ t('auth.fields.name') }}</Label>
            <Input
                id="name"
                v-model="name"
                type="text"
                required
                autofocus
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
                v-model="email"
                type="email"
                required
                autocomplete="email"
                name="email"
                :readonly="invitation.email !== null"
                :placeholder="t('auth.fields.emailPlaceholder')"
            />
            <InputError :message="errors.email" />
        </div>

        <div class="grid gap-2">
            <Label for="password">{{ t('auth.fields.password') }}</Label>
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

        <Button
            type="submit"
            class="mt-2 w-full"
            :disabled="processing"
            data-invitation="submit"
        >
            <Spinner v-if="processing" />
            {{ t('users.invitation.submit') }}
        </Button>
    </Form>
</template>
