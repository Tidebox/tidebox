<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref, useTemplateRef } from 'vue';
import { Translation, useI18n } from 'vue-i18n';
import AlertError from '@/components/AlertError.vue';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import { regenerateRecoveryCodes } from '@/routes/two-factor';

const { t } = useI18n();
const { recoveryCodesList, fetchRecoveryCodes, errors } = useTwoFactorAuth();
const isRecoveryCodesVisible = ref<boolean>(false);
const confirmRegenerateOpen = ref<boolean>(false);
const recoveryCodeSectionRef = useTemplateRef('recoveryCodeSectionRef');

// The composable stores i18n keys; translated here so they follow the
// language of the page.
const errorMessages = computed(() => errors.value.map((key) => t(key)));

const toggleRecoveryCodesVisibility = async () => {
    if (!isRecoveryCodesVisible.value && !recoveryCodesList.value.length) {
        await fetchRecoveryCodes();
    }

    isRecoveryCodesVisible.value = !isRecoveryCodesVisible.value;

    if (isRecoveryCodesVisible.value) {
        await nextTick();
        recoveryCodeSectionRef.value?.scrollIntoView({ behavior: 'smooth' });
    }
};

const onRegenerated = async () => {
    confirmRegenerateOpen.value = false;
    await fetchRecoveryCodes();
};

onMounted(async () => {
    if (!recoveryCodesList.value.length) {
        await fetchRecoveryCodes();
    }
});
</script>

<template>
    <div class="grid w-full gap-3" data-recovery-codes>
        <div>
            <p class="flex items-center gap-2 type-title-small text-on-surface">
                <Icon name="lock" :size="16" />
                {{ t('auth.twoFactor.recovery.title') }}
            </p>
            <p class="mt-0.5 type-body-medium text-on-surface-variant">
                {{ t('auth.twoFactor.recovery.description') }}
            </p>
        </div>
        <div>
            <div
                class="flex flex-col gap-3 select-none sm:flex-row sm:items-center sm:justify-between"
            >
                <Button
                    @click="toggleRecoveryCodesVisibility"
                    class="w-fit"
                    :aria-expanded="isRecoveryCodesVisible"
                >
                    <Icon
                        :name="
                            isRecoveryCodesVisible
                                ? 'visibility_off'
                                : 'visibility'
                        "
                        :size="16"
                    />
                    {{
                        isRecoveryCodesVisible
                            ? t('auth.twoFactor.recovery.hide')
                            : t('auth.twoFactor.recovery.view')
                    }}
                </Button>

                <Button
                    v-if="isRecoveryCodesVisible && recoveryCodesList.length"
                    variant="secondary"
                    type="button"
                    class="w-fit"
                    @click="confirmRegenerateOpen = true"
                >
                    <Icon name="refresh" :size="16" />
                    {{ t('auth.twoFactor.recovery.regenerate') }}
                </Button>
            </div>
            <div
                :class="[
                    'relative overflow-hidden transition-all duration-300',
                    isRecoveryCodesVisible
                        ? 'h-auto opacity-100'
                        : 'h-0 opacity-0',
                ]"
            >
                <div v-if="errorMessages.length" class="mt-6">
                    <AlertError :errors="errorMessages" />
                </div>
                <div v-else class="mt-3 space-y-3">
                    <div
                        ref="recoveryCodeSectionRef"
                        class="grid gap-1 rounded-2xl bg-surface-container p-4 font-mono text-sm"
                    >
                        <div v-if="!recoveryCodesList.length" class="space-y-2">
                            <div
                                v-for="n in 8"
                                :key="n"
                                class="h-4 animate-pulse rounded bg-on-surface-variant/20"
                            ></div>
                        </div>
                        <div
                            v-else
                            v-for="(code, index) in recoveryCodesList"
                            :key="index"
                            class="break-all"
                        >
                            {{ code }}
                        </div>
                    </div>
                    <Translation
                        keypath="auth.twoFactor.recovery.help"
                        tag="p"
                        scope="global"
                        class="type-body-small text-on-surface-variant select-none"
                    >
                        <template #action>
                            <span class="font-bold">{{
                                t('auth.twoFactor.recovery.regenerate')
                            }}</span>
                        </template>
                    </Translation>
                </div>
            </div>
        </div>

        <Dialog v-model:open="confirmRegenerateOpen">
            <DialogContent>
                <DialogTitle>{{
                    t('auth.twoFactor.recovery.regenerate')
                }}</DialogTitle>
                <DialogDescription>
                    {{ t('auth.twoFactor.recovery.regenerateConfirm') }}
                </DialogDescription>
                <Form
                    v-bind="regenerateRecoveryCodes.form()"
                    method="post"
                    :options="{ preserveScroll: true }"
                    @success="onRegenerated"
                    #default="{ processing }"
                >
                    <DialogFooter class="gap-2">
                        <DialogClose as-child>
                            <Button type="button" variant="text">
                                {{ t('auth.passkeys.cancel') }}
                            </Button>
                        </DialogClose>
                        <Button type="submit" :disabled="processing">
                            {{ t('auth.twoFactor.recovery.regenerate') }}
                        </Button>
                    </DialogFooter>
                </Form>
            </DialogContent>
        </Dialog>
    </div>
</template>
