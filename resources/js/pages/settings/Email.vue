<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    destroyServer,
    index,
    test,
    update,
} from '@/actions/App/Http/Controllers/Settings/EmailController';
import { index as users } from '@/actions/App/Http/Controllers/Settings/UsersController';
import { mailRequestError } from '@/components/email/errors';
import MailErrorNote from '@/components/email/MailErrorNote.vue';
import MailServerDialog from '@/components/email/MailServerDialog.vue';
import RecipientsDialog from '@/components/email/RecipientsDialog.vue';
import type {
    MailError,
    MailServer,
    OpenAlert,
} from '@/components/email/types';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { formatBytes, formatDateTime } from '@/composables/useFormat';

/**
 * Settings > E-mail and alerts (admins only): the mailbox Tidebox sends
 * from, what the admin is told about and at which addresses, and "Forgot
 * password?" on the sign-in page. Until there is a mailbox the page only
 * says what one is for.
 */
const props = defineProps<{
    server: MailServer;
    configured: boolean;
    /** The last e-mail did not go out. */
    failure: { reason: string; message: string; at: string } | null;
    alerts: {
        recipients: string[];
        backup: boolean;
        space: boolean;
        /** Bytes: less room than this is "almost full". */
        low_space: number;
        open: OpenAlert[];
    };
    passwordReset: boolean;
    ownEmail: string;
    maxRecipients: number;
}>();

const { t } = useI18n();

// ── The mailbox ─────────────────────────────────────────────────────────────
const dialogOpen = ref(false);

const securityLabel = computed(() => {
    const labels = {
        starttls: t('email.security.starttls'),
        ssl: t('email.security.ssl'),
        none: t('email.security.none'),
    };

    return props.server.security ? labels[props.server.security] : null;
});

const serverText = computed(() => {
    const server = props.server;
    const address = [server.host, server.port].filter(Boolean).join(':');
    const where = server.host
        ? t('email.server.through', {
              host: securityLabel.value
                  ? `${address} · ${securityLabel.value}`
                  : address,
          })
        : t('email.server.mailer', { name: server.mailer });

    return server.source === 'env'
        ? `${where} ${t('email.server.fromEnv')}`
        : where;
});

function onSaved(sentTo: string): void {
    toast.success(t('email.server.saved', { address: sentTo }));
    router.reload();
}

/** The password confirmation expired: the page asks for it, then comes back. */
function confirmAgain(): void {
    router.visit(index.url());
}

const testing = ref(false);
const testError = ref<MailError | null>(null);

async function sendTest(): Promise<void> {
    if (testing.value) {
        return;
    }

    testing.value = true;
    testError.value = null;

    try {
        const response = await axios.post<{ sent_to: string }>(test.url());

        toast.success(t('email.test.sent', { address: response.data.sent_to }));
        router.reload({ only: ['failure'] });
    } catch (failure) {
        const problem = mailRequestError(failure);

        if (problem.confirm) {
            confirmAgain();
        }

        testError.value = problem.reason;
    } finally {
        testing.value = false;
    }
}

const removeOpen = ref(false);
const removing = ref(false);

function remove(): void {
    if (removing.value) {
        return;
    }

    removing.value = true;
    router.delete(destroyServer.url(), {
        preserveScroll: true,
        onSuccess: () => {
            testError.value = null;
        },
        onFinish: () => {
            removing.value = false;
            removeOpen.value = false;
        },
    });
}

// ── Switches ────────────────────────────────────────────────────────────────
type Setting = 'backup' | 'space' | 'password_reset';

const saving = ref<Setting | null>(null);

function set(setting: Setting, on: boolean): void {
    if (saving.value) {
        return;
    }

    saving.value = setting;
    router.put(
        update.url(),
        { [setting]: on },
        {
            preserveScroll: true,
            preserveState: true,
            onError: () => {
                toast.error(t('email.saveError'));
            },
            onFinish: () => {
                saving.value = null;
            },
        },
    );
}

const recipientsOpen = ref(false);

const lowSpace = computed(() => formatBytes(props.alerts.low_space));

/** What a mailbox is for, shown until there is one. */
const uses = computed(() => [
    { icon: 'cloud_off', text: t('email.empty.backup') },
    { icon: 'hard_drive', text: t('email.empty.space') },
    { icon: 'person_add', text: t('email.empty.invites') },
    { icon: 'key', text: t('email.empty.password') },
]);
</script>

<template>
    <Head :title="t('email.title')" />

    <SettingsHeader
        :title="t('email.title')"
        :description="t('email.description')"
    />

    <!-- No mailbox yet: what it is for -->
    <SettingsSection
        v-if="!configured && !server.unreadable"
        padded
        data-email="empty"
    >
        <div class="grid gap-5">
            <div class="flex items-start gap-4">
                <span
                    class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                    aria-hidden="true"
                >
                    <Icon name="outgoing_mail" :size="24" />
                </span>
                <div class="grid min-w-0 gap-1">
                    <h2 class="type-title-medium text-on-surface">
                        {{ t('email.empty.title') }}
                    </h2>
                    <p class="type-body-medium text-on-surface-variant">
                        {{ t('email.empty.text') }}
                    </p>
                </div>
            </div>
            <ul class="grid gap-3 sm:ps-16">
                <li
                    v-for="use in uses"
                    :key="use.icon"
                    class="flex items-start gap-3 type-body-medium text-on-surface"
                >
                    <Icon
                        :name="use.icon"
                        :size="20"
                        class="shrink-0 text-on-surface-variant"
                    />
                    <span class="min-w-0">{{ use.text }}</span>
                </li>
            </ul>
            <div class="sm:ps-16">
                <Button data-action="mail-connect" @click="dialogOpen = true">
                    <Icon name="add_link" :size="18" />
                    {{ t('email.empty.connect') }}
                </Button>
            </div>
        </div>
    </SettingsSection>

    <!-- The mailbox -->
    <SettingsSection
        v-else
        :title="t('email.server.title')"
        data-email="server"
    >
        <SettingsRow
            icon="outgoing_mail"
            :label="server.from || t('email.server.title')"
            :description="serverText"
        >
            <Button
                variant="tonal"
                size="sm"
                data-action="mail-edit"
                @click="dialogOpen = true"
            >
                {{ t('email.server.edit') }}
            </Button>
        </SettingsRow>
        <div
            v-if="server.unreadable || testError || failure"
            class="px-5 pb-4"
            data-email="failure"
        >
            <div
                v-if="server.unreadable"
                role="alert"
                class="flex items-start gap-2 rounded-2xl bg-error-container px-4 py-3 type-body-medium text-on-error-container"
            >
                <Icon name="error" :size="20" class="mt-0.5 shrink-0" />
                <p class="min-w-0">{{ t('email.server.unreadable') }}</p>
            </div>
            <MailErrorNote
                v-else-if="testError"
                :title="t('email.test.failed')"
                :code="testError.code"
                :message="testError.message"
            />
            <MailErrorNote
                v-else-if="failure"
                :title="
                    t('email.server.lastFailed', {
                        date: formatDateTime(failure.at),
                    })
                "
                :code="failure.reason"
                :message="failure.message"
            />
        </div>
        <SettingsRow
            v-if="configured"
            icon="send"
            :label="testing ? t('email.test.sending') : t('email.test.label')"
            :description="
                t('email.test.hint', { address: alerts.recipients.join(', ') })
            "
            clickable
            data-action="mail-test"
            @click="sendTest"
        >
            <Icon
                v-if="testing"
                name="progress_activity"
                :size="22"
                class="animate-spin text-on-surface-variant"
            />
        </SettingsRow>
        <SettingsRow
            v-if="server.source === 'saved'"
            icon="link_off"
            :label="t('email.remove.label')"
            clickable
            destructive
            data-action="mail-remove"
            @click="removeOpen = true"
        />
    </SettingsSection>

    <template v-if="configured">
        <!-- Told about and not over yet -->
        <SettingsSection
            v-if="alerts.open.length"
            :title="t('email.open.title')"
            data-email="open"
        >
            <SettingsRow
                v-for="alert in alerts.open"
                :key="alert.key"
                icon="error"
                :label="alert.title"
                :description="
                    alert.sent
                        ? t('email.open.sent', {
                              date: formatDateTime(alert.at),
                          })
                        : t('email.open.waiting', {
                              date: formatDateTime(alert.at),
                          })
                "
                :href="`/settings/${alert.page}`"
                :data-alert="alert.key"
            />
        </SettingsSection>

        <!-- What the admin is told about -->
        <SettingsSection
            :title="t('email.alerts.title')"
            :description="t('email.alerts.description')"
            data-email="alerts"
        >
            <SettingsRow
                icon="cloud_off"
                :label="t('email.alerts.backup')"
                :description="t('email.alerts.backupHint')"
            >
                <Switch
                    :model-value="alerts.backup"
                    :disabled="saving !== null"
                    :aria-label="t('email.alerts.backup')"
                    data-switch="backup"
                    @update:model-value="(on: boolean) => set('backup', on)"
                />
            </SettingsRow>
            <SettingsRow
                icon="hard_drive"
                :label="t('email.alerts.space')"
                :description="t('email.alerts.spaceHint', { size: lowSpace })"
            >
                <Switch
                    :model-value="alerts.space"
                    :disabled="saving !== null"
                    :aria-label="t('email.alerts.space')"
                    data-switch="space"
                    @update:model-value="(on: boolean) => set('space', on)"
                />
            </SettingsRow>
            <SettingsRow
                icon="alternate_email"
                :label="t('email.alerts.recipients')"
                :description="alerts.recipients.join(', ')"
            >
                <Button
                    variant="tonal"
                    size="sm"
                    data-action="recipients-edit"
                    @click="recipientsOpen = true"
                >
                    {{ t('email.server.edit') }}
                </Button>
            </SettingsRow>
        </SettingsSection>

        <!-- For everybody with an account -->
        <SettingsSection :title="t('email.people.title')" data-email="people">
            <SettingsRow
                icon="key"
                :label="t('email.people.password')"
                :description="t('email.people.passwordHint')"
            >
                <Switch
                    :model-value="passwordReset"
                    :disabled="saving !== null"
                    :aria-label="t('email.people.password')"
                    data-switch="password-reset"
                    @update:model-value="
                        (on: boolean) => set('password_reset', on)
                    "
                />
            </SettingsRow>
            <SettingsRow
                icon="person_add"
                :label="t('email.people.invites')"
                :description="t('email.people.invitesHint')"
                :href="users.url()"
            />
        </SettingsSection>
    </template>

    <MailServerDialog
        v-model:open="dialogOpen"
        :server="server"
        :test-to="ownEmail"
        @saved="onSaved"
        @confirm="confirmAgain"
    />

    <RecipientsDialog
        v-model:open="recipientsOpen"
        :recipients="alerts.recipients"
        :max="maxRecipients"
    />

    <ConfirmDialog
        v-model:open="removeOpen"
        destructive
        icon="link_off"
        :busy="removing"
        :title="t('email.remove.title')"
        :description="
            server.fallback
                ? t('email.remove.textFallback')
                : t('email.remove.text')
        "
        :confirm-label="t('email.remove.confirm')"
        @confirm="remove"
    />
</template>
