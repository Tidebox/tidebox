<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import PairDeviceDialog from '@/components/PairDeviceDialog.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useFormat } from '@/composables/useFormat';
import type { PairedDevice } from '@/lib/devices';
import {
    fetchDevices,
    needsPasswordConfirmation,
    platformIcon,
    revokeDevice,
} from '@/lib/devices';

/**
 * Settings > Connections > Devices: the phones paired with the account
 * (for quick sign-in approvals and the future app), pairing a new one,
 * and removing one together with its WebDAV app password.
 */

const { t } = useI18n();
const { formatDateTime, formatRelative } = useFormat();

const devices = ref<PairedDevice[]>([]);
const limit = ref(20);
const loading = ref(true);
const loadFailed = ref(false);

const atLimit = computed(() => devices.value.length >= limit.value);
const knownIds = computed(() => devices.value.map((device) => device.id));

async function load() {
    loadFailed.value = false;

    try {
        const list = await fetchDevices();
        devices.value = list.devices;
        limit.value = list.limit;
    } catch (error) {
        if (!needsPasswordConfirmation(error)) {
            loadFailed.value = true;
        }
    } finally {
        loading.value = false;
    }
}

onMounted(load);

// An app password revoked on its own in the list above no longer belongs
// to its device: say so without asking the server again.
const page = usePage();

watch(
    () => page.props.appPasswords,
    (appPasswords) => {
        if (!Array.isArray(appPasswords)) {
            return;
        }

        const ids = new Set(
            appPasswords.map((item) => (item as { id?: unknown }).id),
        );

        for (const device of devices.value) {
            if (device.app_password && !ids.has(device.app_password.id)) {
                device.app_password = null;
            }
        }
    },
);

/** Pairing and removing change the app password list on the same page. */
function refreshAppPasswords() {
    router.reload({ only: ['appPasswords'] });
}

// ── Pairing ─────────────────────────────────────────────────────────────

const pairOpen = ref(false);

function onPaired() {
    void load();
    refreshAppPasswords();
}

// ── Removing ────────────────────────────────────────────────────────────

const removing = ref<PairedDevice | null>(null);
const removeOpen = ref(false);
const removeBusy = ref(false);

function askRemove(device: PairedDevice) {
    removing.value = device;
    removeOpen.value = true;
}

async function confirmRemove() {
    const device = removing.value;

    if (!device || removeBusy.value) {
        return;
    }

    removeBusy.value = true;

    try {
        await revokeDevice(device.id);
        devices.value = devices.value.filter((item) => item.id !== device.id);
        removeOpen.value = false;
        toast.success(t('devices.devices.revoke.done', { name: device.name }));
        refreshAppPasswords();
    } catch (error) {
        if (!needsPasswordConfirmation(error)) {
            toast.error(t('devices.devices.revoke.failed'));
            // It may have been removed elsewhere: show the real list.
            void load();
        }
    } finally {
        removeBusy.value = false;
    }
}

// ── Display ─────────────────────────────────────────────────────────────

function platformLabel(platform: string): string {
    return [
        'android',
        'ios',
        'windows',
        'macos',
        'linux',
        'desktop',
        'other',
    ].includes(platform)
        ? t(`devices.devices.platforms.${platform}`)
        : t('devices.devices.platforms.other');
}

function usage(device: PairedDevice): string {
    if (!device.last_used_at) {
        return t('devices.devices.item.neverUsed');
    }

    const parts = [
        t('devices.devices.item.lastUsed', {
            when: formatRelative(device.last_used_at),
        }),
    ];

    if (device.last_ip) {
        parts.push(t('devices.devices.item.from', { ip: device.last_ip }));
    }

    return parts.join(' ');
}

/** One line about the camera backup of a device, or null when it has none. */
function backupLine(device: PairedDevice): string | null {
    const backup = device.camera_backup;

    if (!backup || (!backup.folder_status && !backup.enabled)) {
        return null;
    }

    const path = backup.folder_path || '';

    if (backup.folder_status === 'missing') {
        return t('devices.devices.item.backupMissing');
    }

    if (backup.folder_status === 'trashed') {
        return t('devices.devices.item.backupTrashed', { path });
    }

    if (!backup.folder_status) {
        return null;
    }

    const where = !backup.enabled
        ? t('devices.devices.item.backupOff', { path })
        : path === ''
          ? t('devices.devices.item.backupRoot')
          : t('devices.devices.item.backup', { path });

    const last = backup.last_success_at
        ? t('devices.devices.item.backupLast', {
              when: formatRelative(backup.last_success_at),
          })
        : t('devices.devices.item.backupNever');

    return `${where} · ${last}`;
}
</script>

<template>
    <div class="grid gap-2" data-test="devices-section">
        <SettingsSection
            :title="t('devices.devices.title')"
            :description="t('devices.devices.description')"
        >
            <template v-if="!loading && !loadFailed && !atLimit" #action>
                <Button
                    variant="tonal"
                    size="sm"
                    data-test="device-pair"
                    @click="pairOpen = true"
                >
                    <Icon name="add" :size="18" />
                    {{ t('devices.devices.pair') }}
                </Button>
            </template>

            <div
                v-if="loading"
                class="flex items-center justify-center gap-2 p-8 type-body-medium text-on-surface-variant"
            >
                <Spinner />
                {{ t('devices.devices.loading') }}
            </div>

            <div
                v-else-if="loadFailed"
                class="flex flex-col items-center gap-3 p-8 text-center"
                role="alert"
            >
                <Icon name="error" :size="28" class="text-error" />
                <p class="type-body-medium text-on-surface">
                    {{ t('devices.devices.loadFailed') }}
                </p>
                <Button type="button" variant="outline" size="sm" @click="load">
                    <Icon name="refresh" :size="18" />
                    {{ t('devices.devices.retry') }}
                </Button>
            </div>

            <template v-else-if="devices.length">
                <SettingsRow
                    v-for="device in devices"
                    :key="device.id"
                    :icon="platformIcon(device.platform)"
                    :label="device.name"
                    class="items-start! [&>.material-symbols-outlined]:mt-0.5"
                    data-test="device-item"
                >
                    <template #description>
                        <span
                            class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1"
                        >
                            <span
                                class="rounded-full bg-secondary-container px-2 py-0.5 type-label-small text-on-secondary-container"
                            >
                                {{ platformLabel(device.platform) }}
                            </span>
                            <span :title="formatDateTime(device.created_at)">
                                {{
                                    t('devices.devices.item.paired', {
                                        when: formatRelative(device.created_at),
                                    })
                                }}
                            </span>
                        </span>
                        <span
                            class="mt-1 block"
                            :title="formatDateTime(device.last_used_at)"
                        >
                            {{ usage(device) }}
                        </span>
                        <span
                            v-if="backupLine(device)"
                            class="mt-1 flex items-start gap-1.5 type-body-small"
                            data-test="device-backup"
                            :title="
                                device.camera_backup?.last_success_at
                                    ? formatDateTime(
                                          device.camera_backup.last_success_at,
                                      )
                                    : undefined
                            "
                        >
                            <Icon
                                name="photo_camera"
                                :size="16"
                                class="mt-px shrink-0"
                            />
                            <span class="min-w-0">{{
                                backupLine(device)
                            }}</span>
                        </span>
                        <span
                            class="mt-1 flex items-start gap-1.5 type-body-small"
                        >
                            <Icon
                                name="key"
                                :size="16"
                                class="mt-px shrink-0"
                            />
                            <span class="min-w-0">
                                {{
                                    device.app_password
                                        ? t('devices.devices.item.webdav', {
                                              hint: device.app_password.hint,
                                          })
                                        : t('devices.devices.item.noWebdav')
                                }}
                            </span>
                        </span>
                    </template>

                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="-me-1.5 hover:text-error"
                        :aria-label="
                            t('devices.devices.item.remove', {
                                name: device.name,
                            })
                        "
                        :title="
                            t('devices.devices.item.remove', {
                                name: device.name,
                            })
                        "
                        data-test="device-remove"
                        @click="askRemove(device)"
                    >
                        <Icon name="delete" :size="20" />
                    </Button>
                </SettingsRow>
            </template>

            <div
                v-else
                class="flex flex-col items-center px-6 py-8 text-center"
            >
                <span
                    class="mb-4 flex size-14 items-center justify-center rounded-2xl bg-surface-container-high text-on-surface-variant"
                >
                    <Icon name="devices" :size="28" />
                </span>
                <p class="type-title-small text-on-surface">
                    {{ t('devices.devices.emptyTitle') }}
                </p>
                <p
                    class="mt-1 max-w-sm type-body-medium text-on-surface-variant"
                >
                    {{ t('devices.devices.emptyText') }}
                </p>
            </div>
        </SettingsSection>

        <div class="grid gap-2 px-4 type-body-small text-on-surface-variant">
            <p v-if="!loading && !loadFailed && atLimit">
                {{ t('devices.devices.limitReached', { max: limit }) }}
            </p>
            <p v-else-if="!loading && !loadFailed && devices.length">
                {{
                    t('devices.devices.count', {
                        count: devices.length,
                        max: limit,
                    })
                }}
            </p>
            <p class="flex gap-2">
                <Icon name="info" :size="16" class="mt-px shrink-0" />
                <span>{{ t('devices.devices.browserHint') }}</span>
            </p>
        </div>

        <PairDeviceDialog
            v-model:open="pairOpen"
            :known-ids="knownIds"
            @paired="onPaired"
        />

        <ConfirmDialog
            v-model:open="removeOpen"
            destructive
            :busy="removeBusy"
            :title="t('devices.devices.revoke.title')"
            :description="
                t('devices.devices.revoke.text', {
                    name: removing?.name ?? '',
                })
            "
            :cancel-label="t('devices.devices.revoke.cancel')"
            :confirm-label="
                removeBusy
                    ? t('devices.devices.revoke.confirming')
                    : t('devices.devices.revoke.confirm')
            "
            :confirm-attrs="{ 'data-test': 'device-remove-confirm' }"
            @confirm="confirmRemove"
        />
    </div>
</template>
