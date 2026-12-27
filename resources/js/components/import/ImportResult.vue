<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import {
    formatBytes,
    formatDateTime,
    formatNumber,
} from '@/composables/useFormat';
import { folderUrl } from '@/lib/files';
import { index as photosRoute } from '@/routes/photos';
import ImportEntriesDialog from './ImportEntriesDialog.vue';
import ImportNote from './ImportNote.vue';
import { reasonKey } from './reasons';
import type { ImportedArchive, ImportView } from './types';

/** How an import ended: what came in, what did not, and where the archives are. */
const props = defineProps<{ view: ImportView }>();

const emit = defineEmits<{ again: [] }>();

const { t } = useI18n();

const files = computed(() => props.view.files);
const failed = computed(() => props.view.status === 'failed');
const albums = computed(() => props.view.came?.albums ?? 0);
const hasPhotos = computed(() => props.view.came?.media ?? false);

const title = computed(() => {
    const items = t(
        'import.done.items',
        { n: formatNumber(files.value.stored) },
        files.value.stored,
    );

    return albums.value > 0
        ? t('import.done.withAlbums', {
              items,
              albums: t(
                  'import.done.albums',
                  { n: formatNumber(albums.value) },
                  albums.value,
              ),
          })
        : items;
});

const took = computed(() => {
    const { started_at: from, finished_at: to } = props.view;

    if (!from || !to) {
        return '';
    }

    const seconds = Math.max(
        1,
        Math.round((Date.parse(to) - Date.parse(from)) / 1000),
    );
    const minutes = Math.round(seconds / 60);

    if (seconds < 60) {
        return t('upload.duration.seconds', { s: seconds });
    }

    return minutes < 60
        ? t('upload.duration.minutes', { m: minutes })
        : t('upload.duration.hours', {
              h: Math.floor(minutes / 60),
              m: minutes % 60,
          });
});

const when = computed(() =>
    [
        formatDateTime(props.view.finished_at),
        took.value ? t('import.done.took', { time: took.value }) : '',
        files.value.stored ? formatBytes(props.view.bytes.stored) : '',
    ]
        .filter((part) => part !== '')
        .join(' · '),
);

const deleted = computed(() =>
    props.view.archives.filter((archive) => archive.status === 'deleted'),
);
/** Archives that are still there, or that could not be read. */
const others = computed(() =>
    props.view.archives.filter((archive) => archive.status !== 'deleted'),
);

function archiveText(archive: ImportedArchive): string {
    const text =
        archive.status === 'waiting' || archive.status === 'read'
            ? t('import.archive.notReached')
            : archive.status === 'failed' || archive.error
              ? t(reasonKey(archive.error))
              : t('import.archive.kept');

    return `${formatBytes(archive.size)} · ${text}`;
}

const listOpen = ref(false);
</script>

<template>
    <SettingsHeader
        :title="failed ? t('import.failed.title') : t('import.done.title')"
        :description="
            failed && !deleted.length
                ? t('import.failed.description')
                : t('import.done.description')
        "
    />

    <ImportNote v-if="failed">{{
        view.error === 'no_archive'
            ? t('import.failed.noneReadable')
            : t(reasonKey(view.error))
    }}</ImportNote>

    <SettingsSection
        v-if="!failed || files.stored || files.known"
        data-import-result
        :data-status="view.status"
    >
        <SettingsRow icon="check_circle" :label="title" :description="when">
            <Button
                v-if="hasPhotos"
                variant="tonal"
                as-child
                class="max-sm:hidden"
            >
                <Link :href="photosRoute.url()">{{
                    t('import.done.photos')
                }}</Link>
            </Button>
        </SettingsRow>
        <SettingsRow
            v-if="files.known"
            icon="content_copy"
            :label="
                t(
                    'import.done.known',
                    { n: formatNumber(files.known) },
                    files.known,
                )
            "
            :description="t('import.done.knownHint')"
        />
        <SettingsRow
            v-if="files.failed"
            icon="error"
            destructive
            :label="
                t(
                    'import.done.failed',
                    { n: formatNumber(files.failed) },
                    files.failed,
                )
            "
            :description="t('import.done.failedHint')"
        >
            <Button
                variant="text"
                data-action="look-failed"
                @click="listOpen = true"
                >{{ t('import.done.which') }}</Button
            >
        </SettingsRow>
        <SettingsRow
            v-if="hasPhotos && files.stored"
            icon="hourglass_top"
            :label="t('import.done.thumbnails')"
            :description="t('import.done.thumbnailsHint')"
        />
        <SettingsRow
            v-if="hasPhotos"
            icon="photo_library"
            :label="t('import.done.photos')"
            :href="photosRoute.url()"
            class="sm:hidden"
        />
        <SettingsRow
            v-if="view.target_id"
            icon="folder_open"
            :label="t('import.done.folder')"
            :description="view.target.replace(/^\//, '')"
            :href="folderUrl(view.target_id)"
            data-action="open-target"
        />
    </SettingsSection>

    <SettingsSection :title="t('import.archives.title')" data-import-archives>
        <SettingsRow
            v-if="deleted.length"
            icon="delete_sweep"
            :label="
                t('import.done.deleted', { n: deleted.length }, deleted.length)
            "
            :description="
                t('import.done.deletedHint', {
                    size: formatBytes(
                        deleted.reduce((sum, archive) => sum + archive.size, 0),
                    ),
                })
            "
        />
        <SettingsRow
            v-for="archive in others"
            :key="archive.id"
            :icon="archive.status === 'failed' ? 'error' : 'folder_zip'"
            :label="archive.name"
            :description="archiveText(archive)"
            :destructive="archive.status === 'failed'"
            class="wrap-anywhere"
        />
    </SettingsSection>

    <div class="flex justify-end">
        <Button
            variant="outlined"
            data-action="new-import"
            @click="emit('again')"
            >{{ t('import.done.again') }}</Button
        >
    </div>

    <ImportEntriesDialog
        v-model:open="listOpen"
        :import-id="view.id"
        list="failed"
        :title="t('import.entries.failed')"
        :description="t('import.entries.failedHint')"
    />
</template>
