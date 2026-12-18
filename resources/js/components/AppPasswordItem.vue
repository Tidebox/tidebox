<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { useFormat } from '@/composables/useFormat';
import type { AppPassword } from '@/types/auth';

const props = defineProps<{
    appPassword: AppPassword;
}>();

const emit = defineEmits<{
    /** `onDone` is called when the request has finished, whatever its outcome. */
    remove: [id: number, onDone: () => void];
}>();

const { t } = useI18n();
const { formatDateTime, formatRelative } = useFormat();

const confirmOpen = ref(false);
const isRevoking = ref(false);

const handleRevoke = () => {
    isRevoking.value = true;
    emit('remove', props.appPassword.id, () => {
        isRevoking.value = false;
    });
};

// User-Agent fragments of the usual WebDAV clients, most specific first.
const KNOWN_CLIENTS: [pattern: RegExp, label: string][] = [
    [/Microsoft-WebDAV-MiniRedir|DavClnt/i, 'Windows'],
    [/WebDAVFS|WebDAVLib/i, 'macOS Finder'],
    [/rclone/i, 'rclone'],
    [/gvfs/i, 'GNOME Files'],
    [/davfs2/i, 'davfs2'],
    [/\bKIO\//, 'KDE'],
    [/DAVx5|DAVdroid/i, 'DAVx⁵'],
    [/WinSCP/i, 'WinSCP'],
    [/Cyberduck/i, 'Cyberduck'],
    [/cadaver/i, 'cadaver'],
    [/FolderSync/i, 'FolderSync'],
    [/curl/i, 'curl'],
];

const client = computed(() => {
    const agent = props.appPassword.last_used_agent?.trim();

    if (!agent) {
        return null;
    }

    return KNOWN_CLIENTS.find(([pattern]) => pattern.test(agent))?.[1] ?? agent;
});

const usage = computed(() => {
    const { last_used_at: usedAt, last_used_ip: ip } = props.appPassword;

    if (!usedAt) {
        return t('connections.appPasswords.item.neverUsed');
    }

    const parts = [
        t('connections.appPasswords.item.lastUsed', {
            when: formatRelative(usedAt),
        }),
    ];

    if (ip) {
        parts.push(t('connections.appPasswords.item.from', { ip }));
    }

    return parts.join(' ');
});
</script>

<template>
    <SettingsRow
        icon="key"
        :label="appPassword.name"
        class="items-start! [&>.material-symbols-outlined]:mt-0.5"
        data-test="app-password-item"
    >
        <template #description>
            <span class="block">
                <span :title="formatDateTime(appPassword.created_at)">
                    {{
                        t('connections.appPasswords.item.created', {
                            when: formatRelative(appPassword.created_at),
                        })
                    }}
                </span>
                <span aria-hidden="true"> · </span>
                <span :title="formatDateTime(appPassword.last_used_at)">
                    {{ usage }}
                </span>
            </span>
            <span
                class="mt-1 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1"
            >
                <span
                    class="rounded-full bg-surface-container-high px-2 py-0.5 type-label-small font-mono text-on-surface-variant"
                    :title="
                        t('connections.appPasswords.item.hint', {
                            hint: appPassword.hint,
                        })
                    "
                >
                    <span class="sr-only">
                        {{
                            t('connections.appPasswords.item.hint', {
                                hint: appPassword.hint,
                            })
                        }}
                    </span>
                    <span aria-hidden="true">{{ appPassword.hint }}-…</span>
                </span>
                <span
                    v-if="client && appPassword.last_used_at"
                    class="min-w-0 truncate type-body-small"
                    :title="appPassword.last_used_agent ?? undefined"
                >
                    {{ client }}
                </span>
            </span>
        </template>

        <ConfirmDialog
            v-model:open="confirmOpen"
            destructive
            :busy="isRevoking"
            :title="t('connections.appPasswords.revoke.title')"
            :description="
                t('connections.appPasswords.revoke.text', {
                    name: appPassword.name,
                })
            "
            :cancel-label="t('connections.appPasswords.revoke.cancel')"
            :confirm-label="
                isRevoking
                    ? t('connections.appPasswords.revoke.confirming')
                    : t('connections.appPasswords.revoke.confirm')
            "
            :confirm-attrs="{ 'data-test': 'app-password-revoke-confirm' }"
            @confirm="handleRevoke"
        >
            <template #trigger>
                <Button
                    variant="ghost"
                    size="icon"
                    class="-me-1.5 hover:text-error"
                    :aria-label="
                        t('connections.appPasswords.item.revoke', {
                            name: appPassword.name,
                        })
                    "
                    :title="
                        t('connections.appPasswords.item.revoke', {
                            name: appPassword.name,
                        })
                    "
                    data-test="app-password-revoke"
                >
                    <Icon name="delete" :size="20" />
                </Button>
            </template>
        </ConfirmDialog>
    </SettingsRow>
</template>
