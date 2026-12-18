<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { destroy } from '@/actions/App/Http/Controllers/Settings/UsersController';
import InputError from '@/components/InputError.vue';
import ConfirmDialog from '@/components/ui/alert-dialog/ConfirmDialog.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { UserAccount } from '@/types/users';

/**
 * Delete a disabled account for good. The admin types the account's
 * e-mail address before the button works (checked again on the server).
 */
const props = defineProps<{ account: UserAccount | null }>();

const open = defineModel<boolean>('open', { default: false });

const { t } = useI18n();
const page = usePage();

const typed = ref('');
const error = ref<string | undefined>();
const busy = ref(false);

watch(open, (isOpen) => {
    if (isOpen) {
        typed.value = '';
        error.value = undefined;
    }
});

const matches = computed(
    () =>
        !!props.account &&
        typed.value.trim().toLowerCase() === props.account.email.toLowerCase(),
);

function confirm(): void {
    const account = props.account;

    if (!account || !matches.value || busy.value) {
        return;
    }

    busy.value = true;
    router.delete(destroy.url(account.id), {
        data: { email: typed.value.trim() },
        preserveScroll: true,
        onSuccess: () => {
            // An expired password confirmation leads to its own page:
            // nothing was deleted.
            if (page.component === 'settings/Users') {
                open.value = false;
            }
        },
        onError: (errors) => {
            error.value = errors.email;
        },
        onFinish: () => {
            busy.value = false;
        },
    });
}
</script>

<template>
    <ConfirmDialog
        v-model:open="open"
        destructive
        icon="delete_forever"
        :busy="busy"
        :confirm-disabled="!matches"
        :title="t('users.confirm.deleteTitle', { name: account?.name ?? '' })"
        :description="
            t('users.confirm.deleteText', { name: account?.name ?? '' })
        "
        :confirm-label="
            busy ? t('users.confirm.deleting') : t('users.confirm.delete')
        "
        :confirm-attrs="{ 'data-user-delete-confirm': '' }"
        @confirm="confirm"
    >
        <div v-if="account" class="grid gap-2">
            <Label for="user-delete-email" class="break-words">
                {{ t('users.confirm.deleteType', { email: account.email }) }}
            </Label>
            <Input
                id="user-delete-email"
                v-model="typed"
                type="email"
                autocomplete="off"
                spellcheck="false"
                :aria-invalid="error ? 'true' : undefined"
                @keydown.enter.prevent="confirm"
            />
            <InputError :message="error" />
        </div>
    </ConfirmDialog>
</template>
