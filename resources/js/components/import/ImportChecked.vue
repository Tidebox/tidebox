<script setup lang="ts">
import axios from 'axios';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { room as roomRoute } from '@/actions/App/Http/Controllers/Settings/ImportsController';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { formatBytes, formatNumber } from '@/composables/useFormat';
import ImportEntriesDialog from './ImportEntriesDialog.vue';
import ImportNote from './ImportNote.vue';
import { reasonKey } from './reasons';
import type { EntryList, ImportOptions, ImportRoom, ImportView } from './types';

/**
 * Step two: what the archives hold, what is worth knowing before going on
 * (what is there already, what seems to be missing), what to bring and
 * whether it fits. Nothing has been stored yet.
 */
const props = defineProps<{
    view: ImportView;
    busy: boolean;
    error: string | null;
}>();

const emit = defineEmits<{
    start: [options: ImportOptions];
    cancel: [];
}>();

const { t } = useI18n();

const options = reactive<ImportOptions>({
    ...props.view.options,
    // Archives of an export that has holes in it are never deleted.
    delete_archives:
        props.view.options.delete_archives && !props.view.incomplete,
});

const summary = computed(
    () =>
        props.view.summary ?? {
            photos: 0,
            albums: 0,
            other: 0,
            known_photos: 0,
            known_other: 0,
        },
);
/** Null for an export whose photo library is not looked at. */
const library = computed(() => props.view.photos);
/** An export of the files alone has a library with nothing in it. */
const hasPhotos = computed(() => (library.value?.photos ?? 0) > 0);
/** iCloud has lists of photos where Google has a file next to each. */
const icloud = computed(() => props.view.source === 'icloud');

// ── Space ───────────────────────────────────────────────────────────────────

const room = ref<ImportRoom | null>(null);
let gone = false;

let measuring = false;

async function measure(): Promise<void> {
    if (measuring) {
        return;
    }

    measuring = true;

    try {
        const { data } = await axios.get<ImportRoom>(
            roomRoute.url(props.view.id),
        );

        if (!gone) {
            room.value = data;
        }
    } catch {
        // Not known: start() asks the same and refuses what does not fit.
    } finally {
        measuring = false;
    }
}

onMounted(() => {
    void measure();
    // Somebody told that it does not fit makes room elsewhere and comes back.
    window.addEventListener('focus', measure);
});

onBeforeUnmount(() => {
    gone = true;
    window.removeEventListener('focus', measure);
});

const photosToTake = computed(() =>
    options.archived_photos ? 'all' : 'visible',
);
const needed = computed(() => {
    if (!room.value) {
        return null;
    }

    return room.value.needed[
        `${photosToTake.value}_${options.delete_archives ? 'delete' : 'keep'}`
    ];
});
/** What will be stored: the space needed when nothing is given back. */
const toCopy = computed(
    () => room.value?.needed[`${photosToTake.value}_keep`] ?? null,
);
const fits = computed(
    () =>
        needed.value === null ||
        room.value?.free == null ||
        needed.value <= room.value.free,
);
const wouldFitWithout = computed(
    () =>
        !fits.value &&
        !options.delete_archives &&
        room.value?.free != null &&
        room.value.needed[`${photosToTake.value}_delete`] <= room.value.free,
);

const cards = computed(() => [
    {
        key: 'photos',
        icon: 'photo_library',
        label: t('import.found.photos'),
        value: formatNumber(summary.value.photos),
    },
    ...(hasPhotos.value
        ? [
              {
                  key: 'albums',
                  icon: 'photo_album',
                  label: t('import.found.albums'),
                  value: formatNumber(summary.value.albums),
              },
          ]
        : []),
    {
        key: 'other',
        icon: 'description',
        label: t('import.found.other'),
        value: formatNumber(summary.value.other),
    },
    {
        key: 'bytes',
        icon: 'database',
        label: t('import.found.toCopy'),
        value: toCopy.value === null ? '…' : formatBytes(toCopy.value),
    },
]);

const unreadable = computed(() =>
    props.view.archives.filter((archive) => archive.status === 'failed'),
);
const readable = computed(() =>
    props.view.archives.filter((archive) => archive.status !== 'failed'),
);
const archivesSize = computed(() =>
    readable.value.reduce((sum, archive) => sum + archive.size, 0),
);
const known = computed(() =>
    library.value
        ? summary.value.known_other
        : summary.value.known_photos + summary.value.known_other,
);
const nothing = computed(() => props.view.files.total === 0);

/** Deleting the archives loses what is left out of them for good. */
const losesInformation = computed(
    () =>
        options.delete_archives &&
        !props.view.incomplete &&
        hasPhotos.value &&
        (!options.albums || !options.favourites),
);

// ── The lists behind the numbers ────────────────────────────────────────────

const listOpen = ref(false);
const list = ref<EntryList>('failed');

function look(which: EntryList): void {
    list.value = which;
    listOpen.value = true;
}

const switches = computed(() => [
    ...(library.value && hasPhotos.value
        ? [
              ...(summary.value.albums > 0
                  ? [
                        {
                            key: 'albums' as const,
                            icon: 'photo_album',
                            label: t('import.options.albums'),
                            description: t(
                                'import.options.albumsHint',
                                { n: formatNumber(summary.value.albums) },
                                summary.value.albums,
                            ),
                        },
                    ]
                  : []),
              {
                  key: 'favourites' as const,
                  icon: 'star',
                  label: icloud.value
                      ? t('import.options.favouritesIcloud')
                      : t('import.options.favourites'),
                  description: icloud.value
                      ? t('import.options.favouritesHintIcloud')
                      : t('import.options.favouritesHint'),
              },
              ...(library.value.archived > 0
                  ? [
                        {
                            key: 'archived_photos' as const,
                            icon: icloud.value ? 'visibility_off' : 'archive',
                            label: icloud.value
                                ? t('import.options.archivedIcloud')
                                : t('import.options.archived'),
                            description: icloud.value
                                ? t(
                                      'import.options.archivedHintIcloud',
                                      {
                                          n: formatNumber(
                                              library.value.archived,
                                          ),
                                      },
                                      library.value.archived,
                                  )
                                : t(
                                      'import.options.archivedHint',
                                      {
                                          n: formatNumber(
                                              library.value.archived,
                                          ),
                                      },
                                      library.value.archived,
                                  ),
                        },
                    ]
                  : []),
          ]
        : []),
    {
        key: 'delete_archives' as const,
        icon: 'delete_sweep',
        label: t('import.options.delete'),
        description: props.view.incomplete
            ? t('import.options.deleteIncomplete')
            : t('import.options.deleteHint', {
                  size: formatBytes(archivesSize.value),
              }),
    },
]);
</script>

<template>
    <SettingsHeader
        :title="t('import.found.title')"
        :description="t('import.found.description')"
    />

    <dl
        class="grid grid-cols-2 gap-2.5"
        :class="cards.length === 4 ? 'sm:grid-cols-4' : 'sm:grid-cols-3'"
        data-import-found
    >
        <div
            v-for="card in cards"
            :key="card.key"
            class="grid gap-1 rounded-2xl bg-surface-container-low px-4 py-3"
            :class="{
                'max-sm:col-span-2': cards.length === 3 && card.key === 'bytes',
            }"
            :data-found="card.key"
        >
            <dt
                class="flex items-center gap-2 type-body-medium text-on-surface-variant"
            >
                <Icon :name="card.icon" :size="18" class="shrink-0" />
                {{ card.label }}
            </dt>
            <dd class="type-headline-small text-on-surface">
                {{ card.value }}
            </dd>
        </div>
    </dl>

    <ImportNote v-if="nothing" tone="warning">{{
        t('import.found.nothing')
    }}</ImportNote>

    <SettingsSection :title="t('import.know.title')" data-import-know>
        <SettingsRow
            v-for="archive in unreadable"
            :key="archive.id"
            icon="error"
            destructive
            :label="t('import.know.archive', { name: archive.name })"
            :description="t(reasonKey(archive.error))"
            class="wrap-anywhere"
        />
        <SettingsRow
            v-if="view.missing.length"
            icon="error"
            destructive
            :label="
                t(
                    'import.know.missing',
                    { n: view.missing.length },
                    view.missing.length,
                )
            "
            :description="
                icloud
                    ? t('import.know.missingHintIcloud', {
                          names: view.missing.slice(0, 4).join(', '),
                      })
                    : t('import.know.missingHint', {
                          names: view.missing.slice(0, 4).join(', '),
                      })
            "
            class="wrap-anywhere"
        />
        <SettingsRow
            v-if="view.files.failed"
            icon="error"
            destructive
            :label="
                t(
                    'import.know.unusable',
                    { n: formatNumber(view.files.failed) },
                    view.files.failed,
                )
            "
            :description="t('import.know.unusableHint')"
        >
            <Button
                variant="text"
                data-action="look-failed"
                @click="look('failed')"
                >{{ t('import.know.look') }}</Button
            >
        </SettingsRow>
        <SettingsRow
            v-if="library && summary.known_photos"
            icon="check_circle"
            :label="
                t(
                    'import.know.knownPhotos',
                    { n: formatNumber(summary.known_photos) },
                    summary.known_photos,
                )
            "
            :description="
                icloud
                    ? t('import.know.knownPhotosHintIcloud')
                    : t('import.know.knownPhotosHint')
            "
        />
        <SettingsRow
            v-if="known"
            icon="check_circle"
            :label="
                t('import.know.knownFiles', { n: formatNumber(known) }, known)
            "
            :description="t('import.know.knownFilesHint')"
        />
        <template v-if="library">
            <SettingsRow
                v-if="library.without_information"
                icon="info"
                :label="
                    icloud
                        ? t(
                              'import.know.noInformationIcloud',
                              { n: formatNumber(library.without_information) },
                              library.without_information,
                          )
                        : t(
                              'import.know.noInformation',
                              { n: formatNumber(library.without_information) },
                              library.without_information,
                          )
                "
                :description="
                    view.incomplete
                        ? t('import.know.noInformationMissing')
                        : t('import.know.noInformationHint')
                "
            >
                <Button
                    variant="text"
                    data-action="look-without-information"
                    @click="look('without_information')"
                    >{{ t('import.know.look') }}</Button
                >
            </SettingsRow>
            <SettingsRow
                v-if="library.lone_information"
                icon="info"
                :label="
                    t(
                        'import.know.lone',
                        { n: formatNumber(library.lone_information) },
                        library.lone_information,
                    )
                "
                :description="
                    icloud
                        ? t('import.know.loneHintIcloud')
                        : t('import.know.loneHint')
                "
            />
            <SettingsRow
                v-if="library.unsure_in_albums"
                icon="info"
                :label="
                    t(
                        'import.know.unsureInAlbums',
                        { n: formatNumber(library.unsure_in_albums) },
                        library.unsure_in_albums,
                    )
                "
                :description="t('import.know.unsureInAlbumsHint')"
            />
            <SettingsRow
                v-if="library.unreadable_information"
                icon="info"
                :label="
                    icloud
                        ? t(
                              'import.know.unreadableIcloud',
                              {
                                  n: formatNumber(
                                      library.unreadable_information,
                                  ),
                              },
                              library.unreadable_information,
                          )
                        : t(
                              'import.know.unreadable',
                              {
                                  n: formatNumber(
                                      library.unreadable_information,
                                  ),
                              },
                              library.unreadable_information,
                          )
                "
                :description="
                    icloud
                        ? t('import.know.unreadableHintIcloud')
                        : t('import.know.unreadableHint')
                "
            />
            <SettingsRow
                v-if="library.trashed"
                icon="delete"
                :label="
                    t(
                        'import.know.trashed',
                        { n: formatNumber(library.trashed) },
                        library.trashed,
                    )
                "
                :description="t('import.know.trashedHint')"
            />
            <SettingsRow
                v-if="library.maybe_hidden"
                icon="visibility_off"
                :label="
                    t(
                        'import.know.maybeHidden',
                        { n: formatNumber(library.maybe_hidden) },
                        library.maybe_hidden,
                    )
                "
                :description="t('import.know.maybeHiddenHint')"
            />
            <SettingsRow
                v-if="library.memories"
                icon="auto_awesome"
                :label="
                    t(
                        'import.know.memories',
                        { n: formatNumber(library.memories) },
                        library.memories,
                    )
                "
                :description="t('import.know.memoriesHint')"
            />
        </template>
        <SettingsRow
            icon="folder"
            :label="
                t('import.know.target', {
                    folder: view.target.replace(/^\//, ''),
                })
            "
            :description="
                summary.photos
                    ? t('import.know.targetPhotos')
                    : t('import.know.targetHint')
            "
            class="wrap-anywhere"
        />
    </SettingsSection>

    <SettingsSection
        v-if="!nothing"
        :title="t('import.options.title')"
        data-import-options
    >
        <SettingsRow
            v-for="option in switches"
            :key="option.key"
            :icon="option.icon"
            :label="option.label"
            :description="option.description"
        >
            <Switch
                v-model="options[option.key]"
                :disabled="
                    busy ||
                    (option.key === 'delete_archives' && view.incomplete)
                "
                :aria-label="option.label"
                :data-option="option.key"
            />
        </SettingsRow>
    </SettingsSection>

    <ImportNote v-if="losesInformation" tone="warning">{{
        icloud ? t('import.options.losesIcloud') : t('import.options.loses')
    }}</ImportNote>
    <ImportNote v-if="!fits && room">
        {{
            room.limit === 'quota'
                ? t('import.room.quota', {
                      needed: formatBytes(needed),
                      free: formatBytes(room.free),
                  })
                : t('import.room.disk', {
                      needed: formatBytes(needed),
                      free: formatBytes(room.free),
                  })
        }}
        {{ wouldFitWithout ? t('import.room.deleteHelps') : '' }}
    </ImportNote>
    <ImportNote v-if="error">{{ t(reasonKey(error)) }}</ImportNote>

    <div class="flex flex-wrap items-center justify-end gap-x-2 gap-y-3">
        <p
            v-if="room && fits && room.free !== null"
            class="min-w-0 flex-1 basis-56 px-1 type-body-medium text-on-surface-variant"
            data-import-room
        >
            {{
                t('import.room.fits', {
                    free: formatBytes(room.free),
                    needed: formatBytes(needed),
                })
            }}
        </p>
        <Button
            variant="text"
            :disabled="busy"
            data-action="cancel-import"
            @click="emit('cancel')"
            >{{ nothing ? t('import.found.back') : t('common.cancel') }}</Button
        >
        <Button
            v-if="!nothing"
            :disabled="busy || !fits"
            data-action="start-import"
            @click="emit('start', { ...options })"
        >
            <Icon
                v-if="busy"
                name="progress_activity"
                :size="20"
                class="animate-spin"
            />
            {{ t('import.found.start') }}
        </Button>
    </div>

    <ImportEntriesDialog
        v-model:open="listOpen"
        :import-id="view.id"
        :list="list"
        :title="
            list === 'failed'
                ? t('import.entries.failed')
                : icloud
                  ? t('import.entries.withoutInformationIcloud')
                  : t('import.entries.withoutInformation')
        "
        :description="
            list === 'failed'
                ? t('import.entries.failedHint')
                : icloud
                  ? t('import.entries.withoutInformationHintIcloud')
                  : t('import.entries.withoutInformationHint')
        "
    />
</template>
