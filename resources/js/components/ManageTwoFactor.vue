<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import TwoFactorRecoveryCodes from '@/components/TwoFactorRecoveryCodes.vue';
import TwoFactorSetupModal from '@/components/TwoFactorSetupModal.vue';
import { Button } from '@/components/ui/button';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import { disable, enable } from '@/routes/two-factor';

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
};

withDefaults(defineProps<Props>(), {
    canManageTwoFactor: false,
    requiresConfirmation: false,
    twoFactorEnabled: false,
});

const { t } = useI18n();
const { hasSetupData, clearTwoFactorAuthData } = useTwoFactorAuth();
const showSetupModal = ref<boolean>(false);

onUnmounted(() => clearTwoFactorAuthData());
</script>

<template>
    <SettingsSection
        v-if="canManageTwoFactor"
        :title="t('auth.twoFactor.heading')"
        :description="t('auth.twoFactor.description')"
    >
        <SettingsRow
            :icon="twoFactorEnabled ? 'verified_user' : 'gpp_maybe'"
            :label="
                twoFactorEnabled
                    ? t('auth.twoFactor.stateOn')
                    : t('auth.twoFactor.stateOff')
            "
            :description="
                twoFactorEnabled
                    ? t('auth.twoFactor.enabledText')
                    : t('auth.twoFactor.disabledText')
            "
            data-two-factor-state
        >
            <template v-if="!twoFactorEnabled">
                <Button v-if="hasSetupData" @click="showSetupModal = true">
                    {{ t('auth.twoFactor.continueSetup') }}
                </Button>
                <Form
                    v-else
                    v-bind="enable.form()"
                    :options="{ preserveScroll: true }"
                    @success="showSetupModal = true"
                    #default="{ processing }"
                >
                    <Button type="submit" :disabled="processing">
                        {{ t('auth.twoFactor.enable') }}
                    </Button>
                </Form>
            </template>
            <Form
                v-else
                v-bind="disable.form()"
                :options="{ preserveScroll: true }"
                #default="{ processing }"
            >
                <Button
                    variant="outline"
                    type="submit"
                    class="text-error"
                    :disabled="processing"
                >
                    {{ t('auth.twoFactor.disable') }}
                </Button>
            </Form>
        </SettingsRow>

        <div
            v-if="twoFactorEnabled"
            class="border-t border-outline-variant/60 px-5 py-3"
        >
            <TwoFactorRecoveryCodes />
        </div>

        <TwoFactorSetupModal
            v-model:isOpen="showSetupModal"
            :requiresConfirmation="requiresConfirmation"
            :twoFactorEnabled="twoFactorEnabled"
        />
    </SettingsSection>
</template>
