<script setup lang="ts">
import axios from 'axios';
import { computed, nextTick, reactive, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { updateServer } from '@/actions/App/Http/Controllers/Settings/EmailController';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { mailRequestError } from './errors';
import MailErrorNote from './MailErrorNote.vue';
import type { MailError, MailSecurity, MailServer } from './types';

/**
 * The mailbox Tidebox sends from. The server keeps it only after a test
 * message went out through it, so the dialog stays open, with the reason,
 * until one does.
 */
const props = defineProps<{
    server: MailServer;
    /** Where the test goes unless changed. */
    testTo: string;
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ saved: [sentTo: string]; confirm: [] }>();

const { t } = useI18n();

const PORTS: Record<MailSecurity, string> = {
    starttls: '587',
    ssl: '465',
    none: '25',
};

const form = reactive({
    host: '',
    port: PORTS.starttls,
    security: 'starttls' as MailSecurity,
    username: '',
    password: '',
    from: '',
    test_to: '',
});
const busy = ref(false);
const error = ref<MailError | null>(null);
const fields = ref<Record<string, string>>({});
/** The sender follows the user name until somebody types one. */
const fromTouched = ref(false);

watch(open, (value) => {
    if (!value) {
        form.password = '';

        return;
    }

    const server = props.server;

    form.host = server.host ?? '';
    form.security = server.security ?? 'starttls';
    form.port = String(server.port ?? PORTS[form.security]);
    form.username = server.username ?? '';
    form.password = '';
    form.from = server.from ?? '';
    form.test_to = props.testTo;
    fromTouched.value = form.from !== '';
    error.value = null;
    fields.value = {};
});

const errorBox = useTemplateRef<HTMLElement>('errorBox');

// The reason appears at the end of a dialog that may be taller than the
// screen: bring it into view.
watch(error, async (value) => {
    if (value) {
        await nextTick();
        errorBox.value?.scrollIntoView({ block: 'nearest' });
    }
});

/**
 * The saved password serves again only for the same user and server, and
 * not to go out unencrypted all of a sudden (EmailController).
 */
const keepsPassword = computed(
    () =>
        props.server.has_password &&
        form.host.trim().toLowerCase() === props.server.host &&
        form.username.trim() === props.server.username &&
        (form.security !== 'none' || props.server.security === 'none'),
);

const security = computed({
    get: () => form.security,
    set: (value: MailSecurity) => {
        // The usual port of the choice, unless a port of one's own is there.
        if (Object.values(PORTS).includes(form.port.trim())) {
            form.port = PORTS[value];
        }

        form.security = value;
    },
});

function onPort(value: string | number): void {
    form.port = String(value);

    // 465 is always encrypted from the start, 587 never is.
    if (form.port.trim() === PORTS.ssl) {
        form.security = 'ssl';
    } else if (form.port.trim() === PORTS.starttls && form.security === 'ssl') {
        form.security = 'starttls';
    }
}

function onUsername(value: string | number): void {
    form.username = String(value);

    if (!fromTouched.value) {
        form.from = form.username.includes('@') ? form.username.trim() : '';
    }
}

function onFrom(value: string | number): void {
    form.from = String(value);
    fromTouched.value = form.from !== '';
}

const ready = computed(
    () =>
        form.host.trim() !== '' &&
        /^\d{1,5}$/.test(form.port.trim()) &&
        form.from.trim() !== '' &&
        form.test_to.trim() !== '',
);

// The dialog stays while the test runs: its answer decides what is saved.
const dialogOpen = computed({
    get: () => open.value,
    set: (value: boolean) => {
        if (value || !busy.value) {
            open.value = value;
        }
    },
});

async function submit(): Promise<void> {
    if (busy.value || !ready.value) {
        return;
    }

    busy.value = true;
    error.value = null;
    fields.value = {};

    try {
        const response = await axios.put<{ sent_to: string }>(
            updateServer.url(),
            {
                host: form.host.trim(),
                port: Number(form.port.trim()),
                security: form.security,
                username: form.username.trim() || null,
                password: form.password || null,
                from: form.from.trim(),
                test_to: form.test_to.trim(),
            },
        );

        open.value = false;
        emit('saved', response.data.sent_to);
    } catch (failure) {
        const problem = mailRequestError(failure);

        if (problem.confirm) {
            open.value = false;
            emit('confirm');
        }

        error.value = problem.reason;
        fields.value = problem.fields;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:open="dialogOpen">
        <DialogContent
            class="max-h-[92dvh] overflow-y-auto sm:max-w-[36rem]"
            data-dialog="mail-server"
        >
            <form class="grid gap-6" novalidate @submit.prevent="submit">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="outgoing_mail" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle class="pe-6">{{
                            server.source
                                ? t('email.dialog.editTitle')
                                : t('email.dialog.title')
                        }}</DialogTitle>
                        <DialogDescription>
                            {{ t('email.dialog.description') }}
                        </DialogDescription>
                    </div>
                </DialogHeader>

                <div class="grid gap-4">
                    <div class="grid gap-4 sm:grid-cols-[1fr_7rem]">
                        <div class="grid content-start gap-2">
                            <Label for="mail-host">{{
                                t('email.dialog.host')
                            }}</Label>
                            <Input
                                id="mail-host"
                                v-model="form.host"
                                autocomplete="off"
                                autocapitalize="none"
                                spellcheck="false"
                                :placeholder="t('email.dialog.hostPlaceholder')"
                                :aria-invalid="fields.host ? 'true' : undefined"
                            />
                            <InputError :message="fields.host" />
                        </div>
                        <div class="grid content-start gap-2">
                            <Label for="mail-port">{{
                                t('email.dialog.port')
                            }}</Label>
                            <Input
                                id="mail-port"
                                :model-value="form.port"
                                inputmode="numeric"
                                autocomplete="off"
                                :aria-invalid="fields.port ? 'true' : undefined"
                                @update:model-value="onPort"
                            />
                            <InputError :message="fields.port" />
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <Label for="mail-security">{{
                            t('email.dialog.security')
                        }}</Label>
                        <Select v-model="security">
                            <SelectTrigger id="mail-security" class="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="starttls">{{
                                    t('email.security.starttls')
                                }}</SelectItem>
                                <SelectItem value="ssl">{{
                                    t('email.security.ssl')
                                }}</SelectItem>
                                <SelectItem value="none">{{
                                    t('email.security.none')
                                }}</SelectItem>
                            </SelectContent>
                        </Select>
                        <p
                            v-if="form.security === 'none'"
                            class="type-body-small text-tertiary"
                        >
                            {{ t('email.dialog.noneHint') }}
                        </p>
                    </div>

                    <div class="grid gap-2">
                        <Label for="mail-username">{{
                            t('email.dialog.username')
                        }}</Label>
                        <Input
                            id="mail-username"
                            :model-value="form.username"
                            autocomplete="off"
                            autocapitalize="none"
                            spellcheck="false"
                            :placeholder="t('auth.fields.emailPlaceholder')"
                            :aria-invalid="fields.username ? 'true' : undefined"
                            @update:model-value="onUsername"
                        />
                        <InputError :message="fields.username" />
                    </div>

                    <div v-if="form.username.trim() !== ''" class="grid gap-2">
                        <Label for="mail-password">{{
                            t('email.dialog.password')
                        }}</Label>
                        <PasswordInput
                            id="mail-password"
                            v-model="form.password"
                            autocomplete="new-password"
                            aria-describedby="mail-password-hint"
                            :aria-invalid="fields.password ? 'true' : undefined"
                        />
                        <p
                            id="mail-password-hint"
                            class="type-body-small text-on-surface-variant"
                        >
                            {{
                                keepsPassword
                                    ? t('email.dialog.passwordKeep')
                                    : t('email.dialog.passwordHint')
                            }}
                        </p>
                        <InputError :message="fields.password" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="mail-from">{{
                            t('email.dialog.from')
                        }}</Label>
                        <Input
                            id="mail-from"
                            :model-value="form.from"
                            type="email"
                            autocomplete="off"
                            :placeholder="t('auth.fields.emailPlaceholder')"
                            :aria-invalid="fields.from ? 'true' : undefined"
                            @update:model-value="onFrom"
                        />
                        <InputError :message="fields.from" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="mail-test-to">{{
                            t('email.dialog.testTo')
                        }}</Label>
                        <Input
                            id="mail-test-to"
                            v-model="form.test_to"
                            type="email"
                            autocomplete="off"
                            aria-describedby="mail-test-hint"
                            :placeholder="t('auth.fields.emailPlaceholder')"
                            :aria-invalid="fields.test_to ? 'true' : undefined"
                        />
                        <p
                            id="mail-test-hint"
                            class="type-body-small text-on-surface-variant"
                        >
                            {{ t('email.dialog.testHint') }}
                        </p>
                        <InputError :message="fields.test_to" />
                    </div>
                </div>

                <div v-if="error" ref="errorBox" class="scroll-my-6">
                    <MailErrorNote
                        :code="error.code"
                        :message="error.message"
                    />
                </div>

                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="busy || !ready"
                        data-action="mail-server-save"
                    >
                        <Icon
                            :name="busy ? 'progress_activity' : 'send'"
                            :size="18"
                            :class="{ 'animate-spin': busy }"
                        />
                        {{
                            busy
                                ? t('email.dialog.trying')
                                : t('email.dialog.submit')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
