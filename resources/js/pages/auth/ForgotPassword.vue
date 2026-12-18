<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { Translation, useI18n } from 'vue-i18n';
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { email } from '@/routes/password';

defineOptions({
    layout: {
        title: 'auth.forgot.title',
        description: 'auth.forgot.description',
    },
});

const { t } = useI18n();

defineProps<{
    status?: string;
}>();
</script>

<template>
    <Head :title="t('auth.forgot.headTitle')" />

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-success"
    >
        {{ status }}
    </div>

    <div class="space-y-6">
        <Form v-bind="email.form()" v-slot="{ errors, processing }">
            <div class="grid gap-2">
                <Label for="email">{{ t('auth.fields.email') }}</Label>
                <Input
                    id="email"
                    type="email"
                    name="email"
                    autocomplete="off"
                    autofocus
                    :placeholder="t('auth.fields.emailPlaceholder')"
                />
                <InputError :message="errors.email" />
            </div>

            <div class="my-6 flex items-center justify-start">
                <Button
                    class="w-full"
                    :disabled="processing"
                    data-test="email-password-reset-link-button"
                >
                    <Spinner v-if="processing" />
                    {{ t('auth.forgot.submit') }}
                </Button>
            </div>
        </Form>

        <Translation
            keypath="auth.forgot.returnTo"
            tag="div"
            scope="global"
            class="text-center text-sm text-muted-foreground"
        >
            <template #link>
                <TextLink :href="login()">{{
                    t('auth.forgot.logIn')
                }}</TextLink>
            </template>
        </Translation>
    </div>
</template>
