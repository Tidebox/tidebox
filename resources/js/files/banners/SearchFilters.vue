<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 50,
    views: ['search'],
};
</script>

<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import type { AcceptableValue } from 'reka-ui';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { RangeCalendar } from '@/components/ui/calendar';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectSeparator,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { chipClass } from '@/components/ui/select/styles';

/**
 * Filters and order of the search view: type, modification date (a preset
 * or a custom range), size, starred only, and the sort the server applies
 * (the client never re-sorts search results). Every change loads the
 * search again with the new parameters; the words typed in the header
 * search are kept.
 */
type SearchSort = 'name' | 'newest' | 'oldest' | 'largest';

interface SearchFilters {
    type: string | null;
    date: string | null;
    from: string | null;
    to: string | null;
    size: string | null;
    starred: boolean;
    sort: SearchSort;
}

const TYPES = [
    'folder',
    'image',
    'video',
    'audio',
    'pdf',
    'document',
    'archive',
    'text',
] as const;
const DATES = ['today', 'week', 'month', 'year'] as const;
const SIZES = ['small', 'medium', 'large', 'huge'] as const;
const SORTS: SearchSort[] = ['name', 'newest', 'oldest', 'largest'];

// A menu item cannot carry an empty value: "any" stands for no filter.
const ANY = 'any';

const EMPTY: SearchFilters = {
    type: null,
    date: null,
    from: null,
    to: null,
    size: null,
    starred: false,
    sort: 'name',
};

const { t, locale } = useI18n();
const page = usePage();

const filters = computed<SearchFilters>(() => ({
    ...EMPTY,
    ...((page.props.filters as Partial<SearchFilters> | undefined) ?? {}),
}));
const query = computed(() =>
    typeof page.props.query === 'string' ? page.props.query : '',
);

const hasFilter = computed(
    () =>
        filters.value.type !== null ||
        filters.value.date !== null ||
        filters.value.from !== null ||
        filters.value.to !== null ||
        filters.value.size !== null ||
        filters.value.starred,
);

// "Custom range…" shows the range chip; it stays while a range is applied
// or the user is still picking the dates.
const customOpen = ref(false);
const rangeOpen = ref(false);
const draftFrom = ref<string | null>(null);
const draftTo = ref<string | null>(null);

watch(
    filters,
    (current) => {
        draftFrom.value = current.from;
        draftTo.value = current.to;

        if (current.from !== null || current.to !== null) {
            customOpen.value = true;
        } else if (current.date !== null) {
            customOpen.value = false;
        }
    },
    { immediate: true },
);

const dateChoice = computed(() => {
    if (customOpen.value) {
        return 'custom';
    }

    return filters.value.date ?? ANY;
});

const loading = ref(false);

function visit(next: SearchFilters): void {
    const data: Record<string, string> = {};

    if (query.value !== '') {
        data.q = query.value;
    }

    if (next.type) {
        data.type = next.type;
    }

    if (next.date) {
        data.date = next.date;
    }

    if (next.from) {
        data.from = next.from;
    }

    if (next.to) {
        data.to = next.to;
    }

    if (next.size) {
        data.size = next.size;
    }

    if (next.starred) {
        data.starred = '1';
    }

    // The default order is left out of the URL, unless it is all that is
    // left (without words or filters /search would go back to the files).
    if (next.sort !== 'name' || Object.keys(data).length === 0) {
        data.sort = next.sort;
    }

    router.get('/search', data, {
        preserveState: true,
        replace: true,
        onStart: () => {
            loading.value = true;
        },
        onFinish: () => {
            loading.value = false;
        },
    });
}

function apply(change: Partial<SearchFilters>): void {
    visit({ ...filters.value, ...change });
}

function choice(value: AcceptableValue): string | null {
    return typeof value === 'string' && value !== ANY ? value : null;
}

function onType(value: AcceptableValue): void {
    apply({ type: choice(value) });
}

function onSize(value: AcceptableValue): void {
    apply({ size: choice(value) });
}

function onSort(value: AcceptableValue): void {
    const sort = choice(value) as SearchSort | null;

    apply({ sort: sort !== null && SORTS.includes(sort) ? sort : 'name' });
}

function onDate(value: AcceptableValue): void {
    const picked = choice(value);

    if (picked === 'custom') {
        // Nothing to load until a date is picked: the calendar opens as
        // soon as the menu has closed (see onDateMenuClosed).
        customOpen.value = true;
        rangeNext = true;

        return;
    }

    customOpen.value = false;
    apply({ date: picked, from: null, to: null });
}

let rangeNext = false;

// The menu would give the focus back to its chip, which would close the
// calendar at once: open the calendar instead.
function onDateMenuClosed(event: Event): void {
    if (rangeNext) {
        rangeNext = false;
        event.preventDefault();
        rangeOpen.value = true;
    }
}

// The calendar edits a draft; the search loads when the range is complete,
// or when the calendar closes with only a start (an open-ended range).
function onRangeStart(from: string | null): void {
    draftFrom.value = from;
    draftTo.value = null;
}

function onRangeChange(range: {
    from: string | null;
    to: string | null;
}): void {
    draftFrom.value = range.from;
    draftTo.value = range.to;

    if (range.from !== null && range.to !== null) {
        rangeOpen.value = false;
        onRange();
    }
}

function onRangeOpen(open: boolean): void {
    rangeOpen.value = open;

    if (!open) {
        onRange();
    }
}

function clearRange(): void {
    draftFrom.value = null;
    draftTo.value = null;
    rangeOpen.value = false;
    onRange();
}

function onRange(): void {
    const from = draftFrom.value;
    const to = draftTo.value;

    if (from === filters.value.from && to === filters.value.to) {
        return;
    }

    apply({ date: null, from, to });
}

// "YYYY-MM-DD" as a local day (new Date('YYYY-MM-DD') would be UTC).
function localDay(value: string): Date {
    const [year, month, day] = value.split('-').map(Number);

    return new Date(year, month - 1, day);
}

const rangeLabel = computed(() => {
    const { from, to } = filters.value;
    const format = new Intl.DateTimeFormat(
        locale.value === 'it' ? 'it-IT' : 'en-US',
        { dateStyle: 'medium' },
    );

    if (from !== null && to !== null) {
        return format.formatRange(localDay(from), localDay(to));
    }

    if (from !== null) {
        return `${t('search.date.from')} ${format.format(localDay(from))}`;
    }

    if (to !== null) {
        return `${t('search.date.to')} ${format.format(localDay(to))}`;
    }

    return t('search.date.pick');
});

function clearAll(): void {
    customOpen.value = false;

    // Only filters were searched for: nothing is left to search.
    if (query.value === '' && filters.value.sort === 'name') {
        router.get('/files');

        return;
    }

    visit({ ...EMPTY, sort: filters.value.sort });
}

const rangeActive = computed(
    () => filters.value.from !== null || filters.value.to !== null,
);
</script>

<template>
    <div
        class="mb-4 flex flex-wrap items-center gap-2"
        role="group"
        :aria-label="t('search.filters.label')"
        :aria-busy="loading"
        data-banner="search-filters"
    >
        <Select :model-value="filters.type ?? ANY" @update:model-value="onType">
            <SelectTrigger
                variant="chip"
                :active="filters.type !== null"
                :aria-label="t('search.type.label')"
                data-filter="type"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem :value="ANY">{{ t('search.type.any') }}</SelectItem>
                <SelectItem v-for="kind in TYPES" :key="kind" :value="kind">
                    {{ t(`search.type.${kind}`) }}
                </SelectItem>
            </SelectContent>
        </Select>

        <Select :model-value="dateChoice" @update:model-value="onDate">
            <SelectTrigger
                variant="chip"
                :active="dateChoice !== ANY"
                :aria-label="t('search.date.label')"
                data-filter="date"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent @close-auto-focus="onDateMenuClosed">
                <SelectItem :value="ANY">{{ t('search.date.any') }}</SelectItem>
                <SelectItem
                    v-for="preset in DATES"
                    :key="preset"
                    :value="preset"
                >
                    {{ t(`search.date.${preset}`) }}
                </SelectItem>
                <SelectSeparator />
                <SelectItem value="custom">
                    {{ t('search.date.custom') }}
                </SelectItem>
            </SelectContent>
        </Select>

        <Popover v-if="customOpen" :open="rangeOpen" @update:open="onRangeOpen">
            <PopoverTrigger as-child>
                <button
                    type="button"
                    :class="chipClass(rangeActive)"
                    :aria-label="t('search.date.custom')"
                    data-filter="range"
                >
                    <Icon name="calendar_month" :size="18" />
                    {{ rangeLabel }}
                </button>
            </PopoverTrigger>
            <PopoverContent align="start" class="w-auto p-3">
                <RangeCalendar
                    :from="draftFrom"
                    :to="draftTo"
                    :label="t('search.date.custom')"
                    @start="onRangeStart"
                    @change="onRangeChange"
                />
                <div class="flex justify-end gap-1 pt-2">
                    <Button
                        variant="text"
                        size="sm"
                        data-action="clear-range"
                        @click="clearRange"
                    >
                        {{ t('search.date.clearRange') }}
                    </Button>
                    <Button
                        variant="text"
                        size="sm"
                        @click="onRangeOpen(false)"
                    >
                        {{ t('common.done') }}
                    </Button>
                </div>
            </PopoverContent>
        </Popover>

        <Select :model-value="filters.size ?? ANY" @update:model-value="onSize">
            <SelectTrigger
                variant="chip"
                :active="filters.size !== null"
                :aria-label="t('search.size.label')"
                data-filter="size"
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem :value="ANY">{{ t('search.size.any') }}</SelectItem>
                <SelectItem
                    v-for="bucket in SIZES"
                    :key="bucket"
                    :value="bucket"
                >
                    {{ t(`search.size.${bucket}`) }}
                </SelectItem>
            </SelectContent>
        </Select>

        <button
            type="button"
            :class="chipClass(filters.starred)"
            :aria-pressed="filters.starred"
            data-filter="starred"
            @click="apply({ starred: !filters.starred })"
        >
            <Icon name="star" :fill="filters.starred" :size="18" />
            {{ t('search.starred') }}
        </button>

        <button
            v-if="hasFilter"
            type="button"
            class="flex h-9 items-center gap-1 rounded-full px-3 type-label-large text-primary transition-colors hover:bg-surface-container-low focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
            data-action="clear-filters"
            @click="clearAll"
        >
            <Icon name="close" :size="18" />
            {{ t('search.filters.clear') }}
        </button>

        <div class="ml-auto flex items-center gap-2">
            <span
                id="search-sort-label"
                class="type-label-large text-on-surface-variant max-sm:sr-only"
                >{{ t('search.sort.label') }}</span
            >
            <Select :model-value="filters.sort" @update:model-value="onSort">
                <SelectTrigger
                    variant="chip"
                    aria-labelledby="search-sort-label"
                    data-filter="sort"
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent align="end">
                    <SelectItem v-for="sort in SORTS" :key="sort" :value="sort">
                        {{ t(`search.sort.${sort}`) }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>
    </div>
</template>
