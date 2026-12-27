<script setup lang="ts">
import axios from 'axios';
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { store as storeDestination } from '@/actions/App/Http/Controllers/Settings/BackupDestinationsController';
import Icon from '@/components/Icon.vue';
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
import BackupErrorNote from './BackupErrorNote.vue';
import CopyLine from './CopyLine.vue';
import { actionError } from './errors';
import type { ActionError, AddedDestination, DiskInfo } from './types';

/**
 * Add a disk of this computer. In Docker only the backup service sees the
 * host's disks, so the disk is chosen on the server with ./tidebox backup
 * disk, which also adds it here (the page shows it when it appears). On
 * other installs the disk is the folder in TIDEBOX_BACKUP_DISK, added here.
 */
const open = defineModel<boolean>('open', { required: true });

const props = defineProps<{ disk: DiskInfo }>();

const emit = defineEmits<{ added: [result: AddedDestination] }>();

const { t } = useI18n();

const busy = ref(false);
const error = ref<ActionError | null>(null);

watch(open, (value) => {
    if (value) {
        error.value = null;
    }
});

async function add(): Promise<void> {
    if (busy.value || props.disk.state !== 'ready') {
        return;
    }

    busy.value = true;
    error.value = null;

    try {
        const response = await axios.post<AddedDestination>(
            storeDestination.url(),
            { kind: 'disk' },
        );

        open.value = false;
        emit('added', response.data);
    } catch (failure) {
        error.value = actionError(failure);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[92dvh] overflow-y-auto sm:max-w-[36rem]"
            data-backup-dialog="disk"
            :data-managed="disk.managed"
        >
            <div class="grid gap-6">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="hard_drive" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{ t('backup.disk.title') }}</DialogTitle>
                        <DialogDescription>
                            {{ t('backup.disk.description') }}
                        </DialogDescription>
                    </div>
                </DialogHeader>

                <!-- Docker: chosen on the server -->
                <ol v-if="disk.managed === 'terminal'" class="grid gap-4">
                    <li class="grid gap-2">
                        <p class="type-body-medium text-on-surface">
                            {{ t('backup.disk.step1') }}
                        </p>
                    </li>
                    <li class="grid gap-2">
                        <p class="type-body-medium text-on-surface">
                            {{ t('backup.disk.step2') }}
                        </p>
                        <CopyLine text="./tidebox backup disk" />
                    </li>
                    <li class="grid gap-2">
                        <p class="type-body-medium text-on-surface">
                            {{ t('backup.disk.step3') }}
                        </p>
                        <CopyLine text="./tidebox backup disk /mnt/backup" />
                        <p class="type-body-small text-on-surface-variant">
                            {{ t('backup.disk.step3Hint') }}
                        </p>
                    </li>
                    <li
                        class="flex items-center gap-2 rounded-2xl bg-surface-container-high px-4 py-3 type-body-medium text-on-surface-variant"
                        data-disk-waiting
                    >
                        <Icon
                            name="progress_activity"
                            :size="20"
                            class="shrink-0 animate-spin"
                        />
                        {{ t('backup.disk.waiting') }}
                    </li>
                </ol>

                <!-- Bare metal: the folder in TIDEBOX_BACKUP_DISK -->
                <div v-else class="grid gap-3">
                    <p
                        v-if="disk.state === 'ready'"
                        class="type-body-medium text-on-surface"
                    >
                        {{ t('backup.disk.ready', { path: disk.path ?? '' }) }}
                    </p>
                    <template v-else-if="disk.state === 'missing'">
                        <p class="type-body-medium text-on-surface">
                            {{
                                t('backup.disk.missing', {
                                    path: disk.path ?? '',
                                })
                            }}
                        </p>
                        <CopyLine
                            :text="`${disk.path ?? '/mnt/backup'}/tidebox-backup/.tidebox-backup-disk`"
                        />
                    </template>
                    <template v-else>
                        <p class="type-body-medium text-on-surface">
                            {{ t('backup.disk.unset') }}
                        </p>
                        <CopyLine text="TIDEBOX_BACKUP_DISK=/mnt/backup" />
                        <p class="type-body-small text-on-surface-variant">
                            {{ t('backup.disk.unsetHint') }}
                        </p>
                    </template>
                </div>

                <BackupErrorNote
                    v-if="error"
                    :code="error.code"
                    :message="error.message"
                />

                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{
                                disk.managed === 'web' && disk.state === 'ready'
                                    ? t('common.cancel')
                                    : t('backup.close')
                            }}
                        </Button>
                    </DialogClose>
                    <Button
                        v-if="disk.managed === 'web' && disk.state === 'ready'"
                        type="button"
                        :disabled="busy"
                        data-action="disk-add"
                        @click="add"
                    >
                        <Icon
                            :name="busy ? 'progress_activity' : 'add'"
                            :size="18"
                            :class="{ 'animate-spin': busy }"
                        />
                        {{
                            busy ? t('backup.connecting') : t('backup.disk.add')
                        }}
                    </Button>
                </DialogFooter>
            </div>
        </DialogContent>
    </Dialog>
</template>
