<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import PasskeyItem from '@/components/PasskeyItem.vue';
import PasskeyRegister from '@/components/PasskeyRegister.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

withDefaults(defineProps<Props>(), {
    canManagePasskeys: false,
    passkeys: () => [],
});

const { t } = useI18n();

// `done` re-enables the item's button. It runs on every outcome (also a
// failed request, which onError alone would miss); after a success the
// item is gone from the reloaded list anyway.
const handleDelete = (id: number, done: () => void) => {
    router.delete(destroy.url(id), {
        preserveScroll: true,
        onFinish: done,
    });
};

const handleRegisterSuccess = () => {
    router.reload();
};
</script>

<template>
    <SettingsSection
        v-if="canManagePasskeys"
        :title="t('auth.passkeys.heading')"
        :description="t('auth.passkeys.description')"
    >
        <template v-if="passkeys.length">
            <PasskeyItem
                v-for="passkey in passkeys"
                :key="passkey.id"
                :passkey="passkey"
                @remove="handleDelete"
            />
        </template>
        <SettingsRow
            v-else
            icon="passkey"
            :label="t('auth.passkeys.emptyTitle')"
            :description="t('auth.passkeys.emptyText')"
        />

        <div class="border-t border-outline-variant/60 px-5 py-3">
            <PasskeyRegister @success="handleRegisterSuccess" />
        </div>
    </SettingsSection>
</template>
