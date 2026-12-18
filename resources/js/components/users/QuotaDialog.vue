<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { updateQuota } from '@/actions/App/Http/Controllers/Settings/UsersController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { keepKeysInDialog } from '@/components/ui/dialog/keys';
import QuotaFields from '@/components/users/QuotaFields.vue';
import type { UserAccount } from '@/types/users';

/** Set or clear the personal storage limit of an account. */
const props = defineProps<{
    account: UserAccount | null;
    quotaMaxGb: number;
    /** Server allocation in bytes (0: none), for the presets. */
    allocation: number;
}>();

const open = defineModel<boolean>('open', { default: false });

const { t } = useI18n();
const page = usePage();

const GIB = 1024 ** 3;

const form = useForm({ quota_gb: '' });

function gbOf(bytes: number | null): string {
    return bytes ? String(Math.round((bytes / GIB) * 100) / 100) : '';
}

watch(
    () => [open.value, props.account?.id] as const,
    ([isOpen]) => {
        if (isOpen) {
            form.defaults({ quota_gb: gbOf(props.account?.quota ?? null) });
            form.reset();
            form.clearErrors();
        }
    },
    { immediate: true },
);

const dialogOpen = computed({
    get: () => open.value,
    set: (value: boolean) => {
        if (value || !form.processing) {
            open.value = value;
        }
    },
});

function submit(): void {
    const account = props.account;

    if (!account || form.processing) {
        return;
    }

    form.transform((data) => ({
        quota_gb: data.quota_gb === '' ? null : data.quota_gb,
    })).put(updateQuota.url(account.id), {
        preserveScroll: true,
        onSuccess: () => {
            // An expired password confirmation leads to its own page:
            // nothing was saved.
            if (page.component === 'settings/Users') {
                open.value = false;
            }
        },
    });
}
</script>

<template>
    <Dialog v-model:open="dialogOpen">
        <DialogContent
            class="sm:max-w-[30rem]"
            data-dialog="user-quota"
            @keydown="keepKeysInDialog"
        >
            <form v-if="account" class="grid gap-6" @submit.prevent="submit">
                <DialogHeader>
                    <DialogTitle class="break-words">
                        {{ t('users.quota.title', { name: account.name }) }}
                    </DialogTitle>
                    <DialogDescription class="break-words">
                        {{
                            t('users.quota.description', { name: account.name })
                        }}
                    </DialogDescription>
                </DialogHeader>

                <QuotaFields
                    id="user-quota"
                    v-model:gb="form.quota_gb"
                    :max="quotaMaxGb"
                    :allocation="allocation"
                    :error="form.errors.quota_gb"
                />

                <DialogFooter>
                    <DialogClose as-child>
                        <Button
                            type="button"
                            variant="text"
                            :disabled="form.processing"
                        >
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button type="submit" :disabled="form.processing">
                        {{
                            form.processing
                                ? t('users.quota.saving')
                                : t('users.quota.save')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
