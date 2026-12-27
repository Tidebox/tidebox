<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { formatBytes, formatNumber } from '@/composables/useFormat';
import ImportNote from './ImportNote.vue';
import { reasonKey } from './reasons';
import type { ImportedArchive, ImportView } from './types';

/**
 * An import while the server works on it (reading the archives, then
 * storing what they hold) or that was stopped on the way.
 */
const props = defineProps<{
    view: ImportView;
    busy: boolean;
    error: string | null;
}>();

const emit = defineEmits<{
    stop: [];
    resume: [];
    /** Forget it: before anything was stored, or giving up on the rest. */
    drop: [];
}>();

const { t } = useI18n();

const stopped = computed(() => props.view.status === 'stopped');
/** Reading the archives; nothing is stored yet. */
const checking = computed(() => !props.view.checked);

const files = computed(() => props.view.files);
const handled = computed(
    () => files.value.stored + files.value.known + files.value.failed,
);
const archivesRead = computed(
    () =>
        props.view.archives.filter((archive) => archive.status !== 'waiting')
            .length,
);

const percent = computed(() => {
    if (checking.value) {
        const information = props.view.information;
        const archives = props.view.archives.length || 1;

        // Two passes: the lists of the archives, then the information files.
        return information && information.total > 0
            ? 50 + (information.read / information.total) * 50
            : (archivesRead.value / archives) * 50;
    }

    const { total, done } = props.view.bytes;

    return total > 0
        ? (done / total) * 100
        : files.value.total > 0
          ? (handled.value / files.value.total) * 100
          : 0;
});
const shown = computed(() => Math.max(0, Math.min(100, percent.value)));

const title = computed(() => {
    if (checking.value) {
        const information = props.view.information;

        return information && information.total > 0
            ? t('import.checking.information', {
                  done: formatNumber(information.read),
                  total: formatNumber(information.total),
              })
            : t(
                  'import.checking.archives',
                  {
                      done: archivesRead.value,
                      total: props.view.archives.length,
                  },
                  props.view.archives.length,
              );
    }

    return t('import.running.files', {
        done: formatNumber(Math.min(handled.value, files.value.total)),
        total: formatNumber(files.value.total),
    });
});

const detail = computed(() =>
    [
        checking.value
            ? ''
            : t('import.running.bytes', {
                  done: formatBytes(props.view.bytes.done),
                  total: formatBytes(props.view.bytes.total),
              }),
        stopped.value
            ? ''
            : props.view.waits
              ? props.view.waits === 'import'
                  ? t('import.running.waitsForImport')
                  : t('import.running.waits')
              : props.view.current
                ? t('import.running.now', { name: placeOf(props.view.current) })
                : '',
    ]
        .filter((part) => part !== '')
        .join(' · '),
);

const header = computed(() => {
    if (stopped.value) {
        return {
            title: t('import.stopped.title'),
            description: checking.value
                ? t('import.stopped.checking')
                : t('import.stopped.description'),
        };
    }

    return checking.value
        ? {
              title: t('import.checking.title'),
              description: t('import.checking.description'),
          }
        : {
              title: t('import.running.title'),
              description: t('import.running.description'),
          };
});

/** "Photos from 2021" of "Google Photos/Photos from 2021/IMG_1.jpg". */
function placeOf(current: string): string {
    const parts = current.split('/').filter((part) => part !== '');

    return parts.at(-2) ?? current;
}

/** They are worked on in their order: the first one that is not over. */
const now = computed(() =>
    stopped.value || props.view.waits || props.view.information
        ? undefined
        : props.view.archives.find(
              (archive) =>
                  archive.status === (checking.value ? 'waiting' : 'read'),
          )?.id,
);

const ICONS: Record<ImportedArchive['status'], string> = {
    waiting: 'schedule',
    read: 'schedule',
    done: 'check_circle',
    deleted: 'check_circle',
    failed: 'error',
};

function archiveIcon(archive: ImportedArchive): string {
    if (archive.id === now.value) {
        return 'sync';
    }

    return checking.value && archive.status === 'read'
        ? 'check_circle'
        : ICONS[archive.status];
}

function archiveText(archive: ImportedArchive): string {
    if (archive.status === 'failed') {
        return t(reasonKey(archive.error));
    }

    const state =
        archive.status === 'done'
            ? t('import.archive.done')
            : archive.status === 'deleted'
              ? t('import.archive.deleted')
              : checking.value && archive.status === 'read'
                ? t('import.archive.read')
                : archive.id === now.value
                  ? t('import.archive.now')
                  : t('import.archive.waiting');

    return `${formatBytes(archive.size)} · ${state}`;
}

const dropOpen = ref(false);
</script>

<template>
    <SettingsHeader :title="header.title" :description="header.description" />

    <ImportNote v-if="stopped && view.error">{{
        t(reasonKey(view.error))
    }}</ImportNote>

    <SettingsSection padded>
        <div
            class="flex flex-wrap items-start gap-x-4 gap-y-3"
            data-import-progress
            :data-status="view.status"
        >
            <Icon
                :name="stopped ? 'pause_circle' : 'sync'"
                :size="24"
                class="mt-0.5 shrink-0 text-primary"
                :class="{ 'motion-safe:animate-spin': !stopped }"
            />
            <div class="grid min-w-0 flex-1 basis-56 gap-1">
                <p class="type-title-medium text-on-surface">{{ title }}</p>
                <p
                    v-if="detail"
                    class="type-body-medium wrap-anywhere text-on-surface-variant"
                >
                    {{ detail }}
                </p>
                <div
                    class="mt-2 h-2 overflow-hidden rounded-full bg-surface-container-highest"
                    role="progressbar"
                    :aria-label="header.title"
                    :aria-valuenow="Math.floor(shown)"
                    aria-valuemin="0"
                    aria-valuemax="100"
                >
                    <div
                        class="h-full rounded-full transition-[width] duration-700"
                        :class="stopped ? 'bg-outline' : 'bg-primary'"
                        :style="{ width: `${shown}%` }"
                    />
                </div>
            </div>
        </div>
    </SettingsSection>

    <ImportNote v-if="error">{{ t(reasonKey(error)) }}</ImportNote>

    <div class="flex flex-wrap justify-end gap-2">
        <Button
            v-if="checking"
            variant="text"
            :disabled="busy"
            data-action="cancel-import"
            @click="emit('drop')"
            >{{ t('common.cancel') }}</Button
        >
        <Button
            v-else-if="!stopped"
            variant="outlined"
            :disabled="busy"
            data-action="stop-import"
            @click="emit('stop')"
        >
            <Icon name="stop" :size="20" />
            {{ t('import.running.stop') }}
        </Button>
        <ConfirmDialog
            v-if="stopped && !checking"
            v-model:open="dropOpen"
            :busy="busy"
            :title="t('import.stopped.dropTitle')"
            :description="t('import.stopped.dropText')"
            :confirm-label="t('import.stopped.drop')"
            :confirm-attrs="{ 'data-action': 'confirm-drop' }"
            @confirm="emit('drop')"
        >
            <template #trigger>
                <Button
                    variant="text"
                    :disabled="busy"
                    data-action="drop-import"
                    >{{ t('import.stopped.drop') }}</Button
                >
            </template>
        </ConfirmDialog>
        <Button
            v-if="stopped"
            :disabled="busy"
            data-action="resume-import"
            @click="emit('resume')"
        >
            <Icon name="play_arrow" :size="20" />
            {{ t('import.stopped.resume') }}
        </Button>
    </div>

    <SettingsSection :title="t('import.archives.title')" data-import-archives>
        <SettingsRow
            v-for="archive in view.archives"
            :key="archive.id"
            :icon="archiveIcon(archive)"
            :label="archive.name"
            :description="archiveText(archive)"
            :destructive="archive.status === 'failed'"
            class="wrap-anywhere"
        />
    </SettingsSection>
</template>
