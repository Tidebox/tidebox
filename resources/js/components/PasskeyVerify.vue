<script setup lang="ts">
import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import { passkeyErrorMessage } from '@/lib/passkeyErrors';

type Props = {
    routes?: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    /** Already translated; defaults to "Sign in with a passkey". */
    label?: string;
    loadingLabel?: string;
    separator?: string;
};

const props = defineProps<Props>();

const { t } = useI18n();

const { verify, isLoading, error, errorInstance, isSupported } =
    usePasskeyVerify({
        ...(props.routes
            ? {
                  routes: {
                      options: props.routes.options.url,
                      submit: props.routes.submit.url,
                  },
              }
            : {}),
        onSuccess: (response) => {
            router.visit(response.redirect ?? '/dashboard');
        },
    });

const errorMessage = computed(() =>
    passkeyErrorMessage(errorInstance.value, error.value, t),
);
</script>

<template>
    <div v-if="isSupported">
        <div class="grid gap-2">
            <Button
                type="button"
                variant="outline"
                class="w-full"
                @click="verify"
                :disabled="isLoading"
            >
                <Spinner v-if="isLoading" />
                <Icon v-else name="key" :size="16" />
                {{
                    isLoading
                        ? (props.loadingLabel ?? t('auth.passkeys.signingIn'))
                        : (props.label ?? t('auth.passkeys.signIn'))
                }}
            </Button>

            <div v-if="errorMessage" class="text-center">
                <InputError :message="errorMessage" />
            </div>
        </div>

        <div class="relative my-6">
            <div class="absolute inset-0 flex items-center">
                <Separator class="w-full" />
            </div>
            <div class="relative flex justify-center text-xs uppercase">
                <span
                    class="bg-background px-2 text-center text-muted-foreground"
                >
                    {{ props.separator ?? t('auth.passkeys.orEmail') }}
                </span>
            </div>
        </div>
    </div>
</template>
