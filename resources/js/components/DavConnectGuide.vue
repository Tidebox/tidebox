<script setup lang="ts">
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useCopyText } from '@/composables/useCopyText';
import type { DavConnection } from '@/types/auth';

/**
 * What to type into a WebDAV client: address, username, and which password.
 * Each client has a short how-to; Windows, macOS and GNOME add notes on
 * what trips people up (https, the 50 MB limit of the Windows client,
 * names Windows cannot show, what is not kept on the server).
 */
const props = defineProps<{
    dav: DavConnection;
}>();

const { t } = useI18n();
const { copyText, copiedKey } = useCopyText();

// GNOME and KDE want their own scheme instead of http(s).
const davsAddress = computed(() =>
    props.dav.url.replace(/^http(s?):\/\//i, (_, secure: string) =>
        secure ? 'davs://' : 'dav://',
    ),
);

const fields = computed(() => [
    {
        key: 'url',
        label: t('connections.guide.url'),
        copyLabel: t('connections.guide.copyUrl'),
        icon: 'link',
        value: props.dav.url,
    },
    {
        key: 'username',
        label: t('connections.guide.username'),
        copyLabel: t('connections.guide.copyUsername'),
        icon: 'person',
        value: props.dav.username,
    },
]);

type ClientNote = {
    key: string;
    text: string;
    /** A command to type, shown in a copyable block under the note. */
    command?: string;
};

// Characters a Windows file name cannot hold. Passed as a parameter: "|"
// and "<" are message syntax for vue-i18n.
const windowsChars = '\\ / : * ? " < > |';

// Names of the lock and metadata files the server keeps out of the tree
// (App\Dav\TempFilePlugin::PATTERNS).
const hiddenPatterns = '._…, .DS_Store, ~$…, .~lock.…#';

// `net use` takes the address without the trailing slash; quotes keep a
// username with spaces in one argument.
const netUseCommand = computed(() => {
    const url = props.dav.url.replace(/\/+$/, '');

    return `net use Z: "${url}" /user:"${props.dav.username}" * /persistent:yes`;
});

// The WebClient service's own download limit (50 MB by default); 4 GB is
// the largest value the DWORD can hold. Needs an administrator prompt and
// a restart of the service or the computer.
const sizeLimitCommand =
    'reg add "HKLM\\SYSTEM\\CurrentControlSet\\Services\\WebClient\\Parameters" /v FileSizeLimitInBytes /t REG_DWORD /d 4294967295 /f';

const clientNotes = computed<Record<string, ClientNote[]>>(() => ({
    windows: [
        {
            key: 'https',
            text: t('connections.guide.clients.windows.notes.https'),
        },
        {
            key: 'netUse',
            text: t('connections.guide.clients.windows.notes.netUse'),
            command: netUseCommand.value,
        },
        {
            key: 'sizeLimit',
            text: t('connections.guide.clients.windows.notes.sizeLimit'),
            command: sizeLimitCommand,
        },
        {
            key: 'names',
            text: t('connections.guide.clients.windows.notes.names', {
                chars: windowsChars,
            }),
        },
    ],
    macos: [
        { key: 'tags', text: t('connections.guide.clients.macos.notes.tags') },
        {
            key: 'reconnect',
            text: t('connections.guide.clients.macos.notes.reconnect'),
        },
    ],
    linux: [
        {
            key: 'bookmark',
            text: t('connections.guide.clients.linux.notes.bookmark'),
        },
        { key: 'kde', text: t('connections.guide.clients.linux.notes.kde') },
    ],
}));

const clientIcons = {
    windows: 'desktop_windows',
    macos: 'laptop_mac',
    linux: 'computer',
    android: 'phone_android',
    ios: 'phone_iphone',
    rclone: 'terminal',
} as const;

const clients = computed(() =>
    (['windows', 'macos', 'linux', 'android', 'ios', 'rclone'] as const).map(
        (key) => ({
            key,
            icon: clientIcons[key],
            name: t(`connections.guide.clients.${key}.name`),
            text: t(`connections.guide.clients.${key}.text`, {
                address: davsAddress.value,
            }),
            notes: clientNotes.value[key] ?? [],
        }),
    ),
);

// The how-tos that are unfolded, by client key.
const expanded = reactive(new Set<string>());

function toggle(key: string): void {
    if (expanded.has(key)) {
        expanded.delete(key);
    } else {
        expanded.add(key);
    }
}
</script>

<template>
    <div class="grid gap-8" data-test="dav-connect-guide">
        <SettingsSection
            :title="t('connections.guide.title')"
            :description="t('connections.guide.description')"
        >
            <div
                v-if="!dav.enabled || !dav.available || !dav.secure"
                class="grid gap-1.5 p-1.5"
            >
                <Alert
                    v-if="!dav.enabled"
                    data-test="dav-disabled"
                    variant="warning"
                    class="rounded-[1.125rem]"
                >
                    <Icon name="warning" :size="20" />
                    <AlertDescription>
                        {{ t('connections.guide.disabled') }}
                    </AlertDescription>
                </Alert>

                <Alert
                    v-else-if="!dav.available"
                    data-test="dav-not-available"
                    variant="info"
                    class="rounded-[1.125rem]"
                >
                    <Icon name="info" :size="20" />
                    <AlertDescription>
                        {{ t('connections.guide.notAvailable') }}
                    </AlertDescription>
                </Alert>

                <Alert
                    v-if="!dav.secure"
                    data-test="dav-insecure"
                    variant="warning"
                    class="rounded-[1.125rem]"
                >
                    <Icon name="lock_open" :size="20" />
                    <AlertDescription>
                        {{ t('connections.guide.insecure') }}
                    </AlertDescription>
                </Alert>
            </div>

            <SettingsRow
                v-for="field in fields"
                :key="field.key"
                :icon="field.icon"
                :label="field.label"
            >
                <template #description>
                    <span
                        class="font-mono text-[0.8125rem] break-all text-on-surface select-all"
                        :data-test="`dav-${field.key}`"
                        >{{ field.value }}</span
                    >
                </template>

                <Button
                    type="button"
                    variant="text"
                    size="sm"
                    class="-me-1.5 max-sm:w-10 max-sm:px-0"
                    :aria-label="field.copyLabel"
                    :title="field.copyLabel"
                    @click="copyText(field.key, field.value)"
                >
                    <Icon
                        :name="
                            copiedKey === field.key ? 'check' : 'content_copy'
                        "
                        :size="18"
                    />
                    <span class="max-sm:hidden">
                        {{
                            copiedKey === field.key
                                ? t('connections.guide.copied')
                                : t('connections.guide.copy')
                        }}
                    </span>
                </Button>
            </SettingsRow>

            <SettingsRow icon="key" :label="t('connections.guide.password')">
                <template #description>
                    <span class="block text-on-surface">
                        {{ t('connections.guide.passwordValue') }}
                    </span>
                    <span class="mt-0.5 block type-body-small">
                        {{ t('connections.guide.passwordHint') }}
                    </span>
                </template>
            </SettingsRow>
        </SettingsSection>

        <p class="sr-only" aria-live="polite">
            {{ copiedKey ? t('connections.guide.copied') : '' }}
        </p>

        <div class="grid gap-2">
            <SettingsSection :title="t('connections.guide.clientsTitle')">
                <div
                    v-for="client in clients"
                    :key="client.key"
                    data-settings-row
                    :data-test="`dav-client-${client.key}`"
                >
                    <SettingsRow
                        clickable
                        :icon="client.icon"
                        :label="client.name"
                        :aria-expanded="expanded.has(client.key)"
                        :aria-controls="`dav-client-${client.key}-steps`"
                        @click="toggle(client.key)"
                    >
                        <Icon
                            name="expand_more"
                            :size="22"
                            class="text-on-surface-variant transition-transform duration-(--cs-duration-short4) ease-standard"
                            :class="{ 'rotate-180': expanded.has(client.key) }"
                        />
                    </SettingsRow>
                    <div
                        v-show="expanded.has(client.key)"
                        :id="`dav-client-${client.key}-steps`"
                        class="grid gap-3 px-5 pt-1 pb-4 type-body-medium break-words text-on-surface-variant sm:ps-[3.75rem]"
                    >
                        <p>{{ client.text }}</p>
                        <ul
                            v-if="client.notes.length"
                            class="grid list-disc gap-3 ps-5 marker:text-outline"
                            :data-test="`dav-notes-${client.key}`"
                        >
                            <li
                                v-for="note in client.notes"
                                :key="note.key"
                                class="space-y-2"
                            >
                                <p>{{ note.text }}</p>
                                <div
                                    v-if="note.command"
                                    class="flex items-start gap-1 rounded-xl bg-surface-container-high py-1 ps-3 pe-1"
                                >
                                    <code
                                        class="min-w-0 flex-1 py-1.5 font-mono text-[0.75rem] leading-5 break-all whitespace-pre-wrap text-on-surface select-all"
                                        :data-test="`dav-command-${note.key}`"
                                        >{{ note.command }}</code
                                    >
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon-sm"
                                        :aria-label="
                                            t('connections.guide.copyCommand')
                                        "
                                        :title="
                                            t('connections.guide.copyCommand')
                                        "
                                        @click="
                                            copyText(
                                                `command-${client.key}-${note.key}`,
                                                note.command,
                                            )
                                        "
                                    >
                                        <Icon
                                            :name="
                                                copiedKey ===
                                                `command-${client.key}-${note.key}`
                                                    ? 'check'
                                                    : 'content_copy'
                                            "
                                            :size="16"
                                        />
                                    </Button>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>
            </SettingsSection>

            <div
                class="grid gap-2 px-4 type-body-small text-on-surface-variant"
            >
                <p class="flex gap-2" data-test="dav-locks-note">
                    <Icon name="lock" :size="16" class="mt-px shrink-0" />
                    <span>{{ t('connections.guide.locks') }}</span>
                </p>
                <p class="flex gap-2" data-test="dav-hidden-files-note">
                    <Icon
                        name="visibility_off"
                        :size="16"
                        class="mt-px shrink-0"
                    />
                    <span>
                        {{
                            t('connections.guide.hiddenFiles', {
                                patterns: hiddenPatterns,
                            })
                        }}
                    </span>
                </p>
                <p class="flex gap-2">
                    <Icon name="block" :size="16" class="mt-px shrink-0" />
                    <span>{{ t('connections.guide.lockout') }}</span>
                </p>
            </div>
        </div>
    </div>
</template>
