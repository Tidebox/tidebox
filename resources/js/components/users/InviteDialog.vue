<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { store } from '@/actions/App/Http/Controllers/Settings/UserInvitesController';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import QuotaFields from '@/components/users/QuotaFields.vue';
import SendLinkCheckbox from '@/components/users/SendLinkCheckbox.vue';

/**
 * "Invite someone": optional e-mail and name, the role and the personal
 * storage limit. The server answers with the link as flash data, which
 * the page shows in AccountLinkDialog.
 */
const props = defineProps<{
    quotaMaxGb: number;
    /** Server allocation in bytes (0: none), for the quota presets. */
    allocation: number;
    /** A mailbox is connected: the invite can be sent from here. */
    canEmail: boolean;
}>();

const open = defineModel<boolean>('open', { default: false });

const { t } = useI18n();
const page = usePage();

const form = useForm({
    email: '',
    name: '',
    is_admin: false,
    quota_gb: '',
    send: true,
});

const role = computed({
    get: () => (form.is_admin ? 'admin' : 'member'),
    set: (value: string) => {
        form.is_admin = value === 'admin';
    },
});

// The dialog stays open while the request runs.
const dialogOpen = computed({
    get: () => open.value,
    set: (value: boolean) => {
        if (value) {
            open.value = true;
        } else if (!form.processing) {
            open.value = false;
            form.reset();
            form.clearErrors();
        }
    },
});

function submit(): void {
    if (form.processing) {
        return;
    }

    form.transform((data) => ({
        email: data.email.trim() === '' ? null : data.email.trim(),
        name: data.name.trim() === '' ? null : data.name.trim(),
        is_admin: data.is_admin,
        quota_gb: data.quota_gb === '' ? null : data.quota_gb,
        send: props.canEmail && data.send && data.email.trim() !== '',
    })).post(store.url(), {
        preserveScroll: true,
        onSuccess: () => {
            // An expired password confirmation answers with the "confirm
            // your password" page instead: nothing was created.
            if (page.component !== 'settings/Users') {
                return;
            }

            open.value = false;
            form.reset();
        },
    });
}
</script>

<template>
    <Dialog v-model:open="dialogOpen">
        <DialogContent
            class="sm:max-w-[32rem]"
            data-dialog="user-invite"
            @keydown="keepKeysInDialog"
        >
            <form class="grid gap-6" @submit.prevent="submit">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="person_add" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{ t('users.invite.title') }}</DialogTitle>
                        <DialogDescription>
                            {{
                                canEmail
                                    ? t('users.invite.descriptionMail')
                                    : t('users.invite.description')
                            }}
                        </DialogDescription>
                    </div>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="invite-email">{{
                        t('users.invite.email')
                    }}</Label>
                    <Input
                        id="invite-email"
                        v-model="form.email"
                        type="email"
                        autocomplete="off"
                        :placeholder="t('auth.fields.emailPlaceholder')"
                        :aria-invalid="form.errors.email ? 'true' : undefined"
                    />
                    <p class="type-body-small text-on-surface-variant">
                        {{ t('users.invite.emailHint') }}
                    </p>
                    <InputError :message="form.errors.email" />
                    <SendLinkCheckbox
                        v-if="canEmail && form.email.trim() !== ''"
                        id="invite-send"
                        v-model="form.send"
                        class="mt-1"
                        :address="form.email.trim()"
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="invite-name">{{
                        t('users.invite.name')
                    }}</Label>
                    <Input
                        id="invite-name"
                        v-model="form.name"
                        type="text"
                        autocomplete="off"
                        maxlength="255"
                        :placeholder="t('users.invite.namePlaceholder')"
                        :aria-invalid="form.errors.name ? 'true' : undefined"
                    />
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="invite-role">{{ t('users.role.label') }}</Label>
                    <Select v-model="role">
                        <SelectTrigger id="invite-role" class="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="member">{{
                                t('users.role.member')
                            }}</SelectItem>
                            <SelectItem value="admin">{{
                                t('users.role.admin')
                            }}</SelectItem>
                        </SelectContent>
                    </Select>
                    <p class="type-body-small text-on-surface-variant">
                        {{
                            form.is_admin
                                ? t('users.role.adminHint')
                                : t('users.role.memberHint')
                        }}
                    </p>
                    <InputError :message="form.errors.is_admin" />
                </div>

                <QuotaFields
                    id="invite-quota"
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
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-user-invite-submit
                    >
                        {{
                            form.processing
                                ? t('users.invite.submitting')
                                : t('users.invite.submit')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
