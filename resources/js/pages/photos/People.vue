<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    hideMany,
    merge as mergeRoute,
    show as personShow,
    update as personUpdate,
} from '@/actions/App/Http/Controllers/Photos/PeopleController';
import Icon from '@/components/Icon.vue';
import PersonAvatar from '@/components/photos/people/PersonAvatar.vue';
import PersonNameDialog from '@/components/photos/people/PersonNameDialog.vue';
import PersonPickerDialog from '@/components/photos/people/PersonPickerDialog.vue';
import PhotosTabs from '@/components/photos/PhotosTabs.vue';
import type { Person } from '@/components/photos/types';
import { intelligence } from '@/routes/settings';

/**
 * The People tab of Photos (ML task "faces"): the people found in the
 * photos as round faces, named people first, then the ones still without
 * a name (from 3 photos). A face opens the person; "Add a name" names it
 * here. Select mode merges or hides several people at once. Hidden people
 * are listed apart, on request.
 */
const props = defineProps<{
    /** The owner switched faces on in Settings > Intelligence. */
    enabled: boolean;
    /** The ML service is configured on this server. */
    service: boolean;
    /** This installation allows the faces task (TIDEBOX_ML_TASKS). */
    allowed: boolean;
    people: Person[];
}>();

const { t } = useI18n();

type Filter = 'all' | 'named' | 'unnamed';

const filter = ref<Filter>('all');
const showHidden = ref(false);

const visible = computed(() => props.people.filter((p) => !p.hidden));
const hidden = computed(() => props.people.filter((p) => p.hidden));
const named = computed(() => visible.value.filter((p) => p.name !== null));
const unnamed = computed(() => visible.value.filter((p) => p.name === null));

const sections = computed(() => {
    const list: Array<{ key: string; title: string; people: Person[] }> = [];

    if (filter.value !== 'unnamed' && named.value.length) {
        list.push({
            key: 'named',
            title: t('people.named'),
            people: named.value,
        });
    }

    if (filter.value !== 'named' && unnamed.value.length) {
        list.push({
            key: 'unnamed',
            title: t('people.unnamed'),
            people: unnamed.value,
        });
    }

    if (showHidden.value && hidden.value.length) {
        list.push({
            key: 'hidden',
            title: t('people.hiddenTitle'),
            people: hidden.value,
        });
    }

    return list;
});

// ── Selection ───────────────────────────────────────────────────────────

const selecting = ref(false);
const selected = ref<Set<number>>(new Set());

const selectedPeople = computed(() =>
    props.people.filter((p) => selected.value.has(p.id)),
);

/** Every selected person is hidden: the action is "show again". */
const allHidden = computed(
    () =>
        selectedPeople.value.length > 0 &&
        selectedPeople.value.every((p) => p.hidden),
);

function toggle(person: Person): void {
    const next = new Set(selected.value);

    if (next.has(person.id)) {
        next.delete(person.id);
    } else {
        next.add(person.id);
    }

    selected.value = next;
}

function stopSelecting(): void {
    selecting.value = false;
    selected.value = new Set();
}

// People that left the list leave the selection.
watch(
    () => props.people,
    (people) => {
        const present = new Set(people.map((p) => p.id));
        const kept = [...selected.value].filter((id) => present.has(id));

        if (kept.length !== selected.value.size) {
            selected.value = new Set(kept);
        }
    },
);

// Bound in the capture phase: Inertia's Link replaces an onClick passed to
// it, and skips its visit when the default was already prevented.
function onPerson(person: Person, event: MouseEvent): void {
    if (selecting.value) {
        event.preventDefault();
        toggle(person);
    }
}

// ── Actions ─────────────────────────────────────────────────────────────

const busy = ref(false);
const naming = ref<Person | null>(null);
const merging = ref(false);

function done(message: string): () => void {
    return () => toast.success(message);
}

function failed(): void {
    toast.error(t('people.saveError'));
}

function saveName(name: string): void {
    const person = naming.value;

    if (!person || busy.value) {
        return;
    }

    busy.value = true;
    router.patch(
        personUpdate.url(person.id),
        { name },
        {
            preserveScroll: true,
            only: ['people'],
            onSuccess: () => {
                naming.value = null;
                toast.success(t('people.person.renamed'));
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
}

/** Merges `others` into `into`, from the name dialog or the selection. */
function mergeInto(into: Person, others: Person[]): void {
    if (busy.value) {
        return;
    }

    busy.value = true;
    router.post(
        mergeRoute.url(),
        { into: into.id, people: others.map((p) => p.id) },
        {
            preserveScroll: true,
            only: ['people'],
            onSuccess: () => {
                naming.value = null;
                merging.value = false;
                stopSelecting();
                done(
                    into.name
                        ? t('people.merged', { name: into.name })
                        : t('people.mergedUnnamed'),
                )();
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
}

function mergeSelected(into: Person | null): void {
    if (!into) {
        return;
    }

    mergeInto(
        into,
        selectedPeople.value.filter((p) => p.id !== into.id),
    );
}

function setHidden(hide: boolean): void {
    const ids = [...selected.value];

    if (!ids.length || busy.value) {
        return;
    }

    busy.value = true;
    router.post(
        hideMany.url(),
        { people: ids, hidden: hide },
        {
            preserveScroll: true,
            only: ['people'],
            onSuccess: () => {
                stopSelecting();
                toast.success(
                    hide
                        ? t('people.hiddenDone', ids.length)
                        : t('people.shownDone', ids.length),
                );
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
}

/** The person a merge keeps by default: a named one, else the largest. */
const mergeDefault = computed<number | null>(() => {
    const list = [...selectedPeople.value].sort(
        (a, b) =>
            Number(b.name !== null) - Number(a.name !== null) ||
            b.photos - a.photos,
    );

    return list[0]?.id ?? null;
});

const subtitle = computed(() => {
    const parts = [t('people.count', visible.value.length)];

    if (unnamed.value.length) {
        parts.push(t('people.unnamedCount', unnamed.value.length));
    }

    return parts.join(' · ');
});

const chip =
    'flex h-9 shrink-0 items-center gap-1.5 rounded-full border px-3.5 type-label-large transition-colors';
const chipOn =
    'border-transparent bg-secondary-container text-on-secondary-container';
const chipOff =
    'border-outline-variant text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface';
</script>

<template>
    <Head :title="t('people.title')" />

    <PersonNameDialog
        v-if="naming"
        :cover-url="naming.cover_url"
        :initial="naming.name"
        :busy="busy"
        :others="people.filter((p) => p.id !== naming?.id)"
        @submit="saveName"
        @merge="(other) => naming && mergeInto(other, [naming])"
        @close="naming = null"
    />

    <PersonPickerDialog
        v-if="merging"
        :title="t('people.mergeTitle', selectedPeople.length)"
        :description="t('people.mergeText')"
        :confirm-label="t('people.mergeConfirm')"
        :people="selectedPeople"
        :initial="mergeDefault"
        :busy="busy"
        no-search
        @pick="mergeSelected"
        @close="merging = false"
    />

    <div class="p-4 sm:p-6 md:p-8">
        <div class="mb-4 min-w-0">
            <h1 class="truncate type-headline-medium text-on-surface">
                {{ t('photos.title') }}
            </h1>
            <p
                v-if="enabled && people.length"
                class="mt-0.5 type-body-medium text-on-surface-variant"
                data-people-count
            >
                {{ subtitle }}
            </p>
        </div>

        <PhotosTabs active="people" />

        <!-- Faces switched off: what it does, where to switch it on. -->
        <div
            v-if="!enabled"
            class="flex flex-col items-center justify-center rounded-3xl bg-surface-container-low p-10 text-center sm:p-16"
            data-people-off
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="face" :size="32" />
            </div>
            <h3 class="mb-2 type-title-large text-on-surface">
                {{ t('people.off.title') }}
            </h3>
            <p class="mb-5 max-w-md type-body-medium text-on-surface-variant">
                {{
                    !allowed
                        ? t('people.off.notAllowed')
                        : service
                          ? t('people.off.text')
                          : t('people.off.noService')
                }}
            </p>
            <Link
                v-if="allowed"
                :href="intelligence.url()"
                class="flex h-10 items-center gap-2 rounded-full bg-primary px-6 type-label-large text-on-primary transition-shadow hover:shadow-elevation-1 focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none"
            >
                <Icon name="settings" :size="18" />
                {{ t('people.off.action') }}
            </Link>
        </div>

        <!-- On, nobody yet: the analysis is still going. -->
        <div
            v-else-if="!people.length"
            class="flex flex-col items-center justify-center rounded-3xl bg-surface-container-low p-10 text-center sm:p-16"
            data-people-empty
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="hourglass_top" :size="32" />
            </div>
            <h3 class="mb-2 type-title-large text-on-surface">
                {{ t('people.empty.title') }}
            </h3>
            <p class="max-w-md type-body-medium text-on-surface-variant">
                {{ t('people.empty.text') }}
            </p>
            <Link
                :href="intelligence.url()"
                class="mt-4 flex h-10 items-center gap-1.5 rounded-full px-3 type-label-large text-primary transition-colors hover:bg-primary/8"
            >
                {{ t('people.empty.progress') }}
                <Icon name="chevron_right" :size="18" />
            </Link>
        </div>

        <template v-else>
            <!-- Filters, select mode -->
            <div
                v-if="!selecting"
                class="mb-2 flex flex-wrap items-center gap-2"
            >
                <nav
                    class="-ms-4 scrollbar-none flex min-w-0 flex-1 gap-2 overflow-x-auto ps-4 sm:ms-0 sm:ps-0"
                    :aria-label="t('people.filters.label')"
                >
                    <button
                        v-for="f in ['all', 'named', 'unnamed'] as const"
                        :key="f"
                        type="button"
                        :class="[chip, filter === f ? chipOn : chipOff]"
                        :aria-pressed="filter === f"
                        :data-people-filter="f"
                        @click="filter = f"
                    >
                        <Icon v-if="filter === f" name="check" :size="18" />
                        {{ t(`people.filters.${f}`) }}
                    </button>
                </nav>
                <button
                    type="button"
                    class="flex h-10 shrink-0 items-center gap-1.5 rounded-full px-3 type-label-large text-primary transition-colors hover:bg-primary/8"
                    data-people-select
                    @click="selecting = true"
                >
                    <Icon name="checklist" :size="20" />
                    {{ t('people.select') }}
                </button>
            </div>

            <!-- Bulk action bar -->
            <div
                v-else
                class="sticky top-2 z-20 mb-2 flex flex-wrap items-center gap-1 rounded-full bg-secondary-container py-1.5 ps-5 pe-1.5 text-on-secondary-container shadow-elevation-1"
                data-people-selection
            >
                <span class="type-label-large">{{
                    selected.size
                        ? t('people.selected', selected.size)
                        : t('people.selectHint')
                }}</span>
                <div class="flex-1"></div>
                <button
                    v-if="selected.size >= 2"
                    type="button"
                    class="flex h-9 items-center gap-1.5 rounded-full px-3 type-label-large transition-colors hover:bg-on-secondary-container/8 disabled:opacity-50"
                    :disabled="busy"
                    data-people-merge
                    @click="merging = true"
                >
                    <Icon name="join" :size="18" />
                    {{ t('people.merge') }}
                </button>
                <button
                    v-if="selected.size"
                    type="button"
                    class="flex h-9 items-center gap-1.5 rounded-full px-3 type-label-large transition-colors hover:bg-on-secondary-container/8 disabled:opacity-50"
                    :disabled="busy"
                    data-people-hide
                    @click="setHidden(!allHidden)"
                >
                    <Icon
                        :name="allHidden ? 'visibility' : 'visibility_off'"
                        :size="18"
                    />
                    {{ allHidden ? t('people.unhide') : t('people.hide') }}
                </button>
                <button
                    type="button"
                    class="flex size-9 items-center justify-center rounded-full transition-colors hover:bg-on-secondary-container/8"
                    :title="t('people.clearSelection')"
                    :aria-label="t('people.clearSelection')"
                    @click="stopSelecting"
                >
                    <Icon name="close" :size="20" />
                </button>
            </div>

            <section
                v-for="section in sections"
                :key="section.key"
                class="pt-4"
                :data-people-section="section.key"
            >
                <header class="mb-3 flex items-baseline gap-2">
                    <h2 class="type-title-medium text-on-surface">
                        {{ section.title }}
                    </h2>
                    <span class="type-body-small text-on-surface-variant">{{
                        section.people.length
                    }}</span>
                </header>

                <ul
                    class="grid grid-cols-3 gap-x-2 gap-y-4 sm:grid-cols-[repeat(auto-fill,minmax(112px,1fr))] sm:gap-x-3 sm:gap-y-5"
                >
                    <li
                        v-for="person in section.people"
                        :key="person.id"
                        class="min-w-0 text-center"
                        :data-person-id="person.id"
                    >
                        <Link
                            :href="personShow.url(person.id)"
                            class="group block rounded-3xl p-1 outline-none focus-visible:ring-2 focus-visible:ring-primary"
                            :aria-pressed="
                                selecting ? selected.has(person.id) : undefined
                            "
                            @click.capture="onPerson(person, $event)"
                        >
                            <span
                                class="relative block transition-transform duration-200 group-hover:scale-[1.03]"
                                :class="[
                                    section.key === 'hidden'
                                        ? 'opacity-60'
                                        : '',
                                    selecting && selected.has(person.id)
                                        ? 'scale-90 group-hover:scale-90'
                                        : '',
                                ]"
                            >
                                <PersonAvatar
                                    :url="person.cover_url"
                                    :class="
                                        selecting && selected.has(person.id)
                                            ? 'ring-4 ring-primary'
                                            : ''
                                    "
                                />
                                <span
                                    v-if="selecting"
                                    class="absolute start-1 top-1 flex size-6 items-center justify-center rounded-full border-2"
                                    :class="
                                        selected.has(person.id)
                                            ? 'border-primary bg-primary text-on-primary'
                                            : 'border-on-media bg-media/30'
                                    "
                                    aria-hidden="true"
                                >
                                    <Icon
                                        v-if="selected.has(person.id)"
                                        name="check"
                                        :size="16"
                                    />
                                </span>
                            </span>
                            <span
                                v-if="person.name"
                                class="mt-2 block truncate type-title-small text-on-surface"
                                :title="person.name"
                                >{{ person.name }}</span
                            >
                            <span
                                v-else
                                class="mt-2 block truncate type-title-small text-on-surface-variant"
                                >{{ t('people.unnamedOne') }}</span
                            >
                            <span
                                class="block type-body-small text-on-surface-variant"
                                >{{ t('people.photos', person.photos) }}</span
                            >
                        </Link>
                        <button
                            v-if="!person.name && !selecting"
                            type="button"
                            class="mx-auto mt-0.5 flex h-8 items-center rounded-full px-3 type-label-medium text-primary transition-colors hover:bg-primary/8"
                            data-person-add-name
                            @click="naming = person"
                        >
                            {{ t('people.addName') }}
                        </button>
                    </li>
                </ul>
            </section>

            <p
                v-if="!sections.length"
                class="py-10 text-center type-body-medium text-on-surface-variant"
            >
                {{ t('people.noneInFilter') }}
            </p>

            <p
                v-if="hidden.length"
                class="mt-8 flex flex-wrap items-center gap-1.5 type-body-medium text-on-surface-variant"
                data-people-hidden
            >
                <Icon name="visibility_off" :size="18" />
                {{ t('people.hiddenCount', hidden.length) }} ·
                <button
                    type="button"
                    class="rounded-md font-medium text-primary underline-offset-2 hover:underline"
                    @click="showHidden = !showHidden"
                >
                    {{
                        showHidden
                            ? t('people.hideHidden')
                            : t('people.showHidden')
                    }}
                </button>
            </p>
        </template>
    </div>
</template>
