<script setup lang="ts">
import { Form, Head, setLayoutProps, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import QuickLoginPanel from '@/components/auth/QuickLoginPanel.vue';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import PasskeyVerify from '@/components/PasskeyVerify.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import type { SharedFeatures } from '@/types/shared';

defineOptions({
    layout: {
        title: 'auth.login.title',
        description: 'auth.login.description',
    },
});

const props = defineProps<{
    status?: string;
    /** A warning, e.g. the account was disabled and signed out. */
    notice?: string;
    canResetPassword: boolean;
}>();

// Tidebox is a single-owner installation: registration and password reset
// are closed unless the server switches them on (tidebox.registration,
// tidebox.password_reset). The links only exist while the feature does;
// the account is created and recovered with `php artisan tidebox:user`.
const page = usePage();
const features = computed(
    () => page.props.features as SharedFeatures | undefined,
);
const showSignUp = computed(() => features.value?.registration === true);
const showForgotPassword = computed(
    () => props.canResetPassword && features.value?.passwordReset === true,
);

// "Sign in with your phone" (quick sign-in): offered while the server has
// the feature on (shared prop `quickLogin`). While the QR code is shown it
// takes the place of the password form.
const { t } = useI18n();
const quickLoginAvailable = computed(() => page.props.quickLogin === true);
const quickLoginOpen = ref(false);

// The e-mail typed so far. Kept across the switch to the QR code and back,
// and sent with the quick sign-in request: the server then binds the
// request to that account (only its phones can approve it).
const email = ref('');
/** The e-mail the open QR code was made for. */
const quickLoginEmail = ref('');

function openQuickLogin() {
    // A browser's autofill does not always fire an input event: read the
    // field itself as well.
    const field = document.getElementById('email');
    const typed =
        field instanceof HTMLInputElement && field.value.trim() !== ''
            ? field.value
            : email.value;

    email.value = typed;
    quickLoginEmail.value = typed.trim();
    quickLoginOpen.value = true;
}

watch(quickLoginOpen, (open) => {
    setLayoutProps(
        open
            ? { title: 'devices.quickLogin.title', description: '' }
            : {
                  title: 'auth.login.title',
                  description: 'auth.login.description',
              },
    );
});
</script>

<template>
    <Head :title="t('auth.login.headTitle')" />

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-success"
    >
        {{ status }}
    </div>

    <Alert
        v-if="notice"
        variant="warning"
        class="mb-4"
        role="alert"
        data-login-notice
    >
        <Icon name="person_off" :size="20" />
        <AlertDescription>{{ notice }}</AlertDescription>
    </Alert>

    <QuickLoginPanel
        v-if="quickLoginOpen"
        :email="quickLoginEmail"
        @cancel="quickLoginOpen = false"
    />

    <template v-else>
        <PasskeyVerify />

        <Form
            v-bind="store.form()"
            :reset-on-success="['password']"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-6"
        >
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <Label for="email">{{ t('auth.fields.email') }}</Label>
                    <Input
                        id="email"
                        v-model="email"
                        type="email"
                        name="email"
                        required
                        autofocus
                        :tabindex="1"
                        autocomplete="email"
                        :placeholder="t('auth.fields.emailPlaceholder')"
                    />
                    <InputError :message="errors.email" />
                </div>

                <div class="grid gap-2">
                    <div class="flex items-center justify-between">
                        <Label for="password">{{
                            t('auth.fields.password')
                        }}</Label>
                        <TextLink
                            v-if="showForgotPassword"
                            :href="request()"
                            class="text-sm"
                            :tabindex="5"
                        >
                            {{ t('auth.login.forgot') }}
                        </TextLink>
                    </div>
                    <PasswordInput
                        id="password"
                        name="password"
                        required
                        :tabindex="2"
                        autocomplete="current-password"
                        :placeholder="t('auth.fields.password')"
                    />
                    <InputError :message="errors.password" />
                </div>

                <div class="flex items-center justify-between">
                    <Label for="remember" class="flex items-center space-x-3">
                        <Checkbox id="remember" name="remember" :tabindex="3" />
                        <span>{{ t('auth.login.remember') }}</span>
                    </Label>
                </div>

                <Button
                    type="submit"
                    class="mt-4 w-full"
                    :tabindex="4"
                    :disabled="processing"
                    data-test="login-button"
                >
                    <Spinner v-if="processing" />
                    {{ t('auth.login.submit') }}
                </Button>
            </div>

            <div
                v-if="showSignUp"
                class="text-center text-sm text-muted-foreground"
            >
                {{ t('auth.login.noAccount') }}
                <TextLink :href="register()" :tabindex="5">{{
                    t('auth.login.signUp')
                }}</TextLink>
            </div>
        </Form>

        <div v-if="quickLoginAvailable">
            <div class="relative my-6">
                <div class="absolute inset-0 flex items-center">
                    <Separator class="w-full" />
                </div>
                <div class="relative flex justify-center text-xs uppercase">
                    <span class="bg-background px-2 text-muted-foreground">
                        {{ t('devices.quickLogin.or') }}
                    </span>
                </div>
            </div>

            <Button
                type="button"
                variant="outline"
                class="w-full"
                data-test="quick-login-start"
                @click="openQuickLogin"
            >
                <Icon name="smartphone" :size="16" />
                {{ t('devices.quickLogin.start') }}
            </Button>
        </div>
    </template>
</template>
