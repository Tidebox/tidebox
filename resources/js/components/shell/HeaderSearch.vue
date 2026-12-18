<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

// The search field of the header, at every width: on a phone it takes the
// room between the menu button and the account button. It owns its
// responsive wrapper: the header only gives it a flex slot.
const { t } = useI18n();
const page = usePage();

// Pages whose `q` parameter is a file search.
const SEARCH_PATHS = ['/files', '/search'];

// Filters and order of the results page, kept when other words are
// searched for from there (see files/banners/SearchFilters.vue).
const KEPT_ON_SEARCH = [
    'type',
    'date',
    'from',
    'to',
    'size',
    'starred',
    'sort',
];

function parse(url: string): URL | null {
    try {
        return new URL(url, 'http://localhost');
    } catch {
        return null;
    }
}

function queryFromUrl(url: string): string {
    const parsed = parse(url);

    return parsed && SEARCH_PATHS.includes(parsed.pathname)
        ? (parsed.searchParams.get('q') ?? '')
        : '';
}

// The field mirrors the URL: a reloaded or shared search link shows its
// query, and leaving the results empties the field.
const query = ref('');
const input = ref<HTMLInputElement | null>(null);
const focused = ref(false);

watch(
    () => page.url,
    (url) => {
        query.value = queryFromUrl(url);
    },
    { immediate: true },
);

/** The filters of the results on screen, when the page is the search. */
function currentFilters(): Record<string, string> {
    const parsed = parse(page.url);
    const kept: Record<string, string> = {};

    if (!parsed || parsed.pathname !== '/search') {
        return kept;
    }

    for (const name of KEPT_ON_SEARCH) {
        const value = parsed.searchParams.get(name);

        if (value !== null && value !== '') {
            kept[name] = value;
        }
    }

    return kept;
}

function submit(): void {
    const q = query.value.trim();
    const filters = currentFilters();

    // On a phone the keyboard would stay over the results.
    input.value?.blur();

    // Nothing typed and no search on screen: nothing to do.
    if (q === '' && queryFromUrl(page.url) === '') {
        return;
    }

    if (q !== '') {
        router.get('/search', { ...filters, q });

        return;
    }

    // An emptied field: the filters alone are still a search (the server
    // sends a request without any back to the files).
    router.get(Object.keys(filters).length > 0 ? '/search' : '/files', filters);
}

// ── Quick filters (the "Filters" button in the field) ───────────────────────
// Each one opens the results page with that filter added to what is already
// there and the words typed so far; the results page has the full set.
const TYPE_FILTERS = [
    { value: 'folder', icon: 'folder' },
    { value: 'image', icon: 'image' },
    { value: 'video', icon: 'movie' },
    { value: 'audio', icon: 'music_note' },
    { value: 'pdf', icon: 'picture_as_pdf' },
    { value: 'document', icon: 'description' },
    { value: 'archive', icon: 'folder_zip' },
    { value: 'text', icon: 'article' },
] as const;
const DATE_FILTERS = ['today', 'week', 'month', 'year'] as const;

/** How many filters the results on screen use (the badge on the button). */
const activeFilters = computed(
    () =>
        Object.keys(currentFilters()).filter((name) => name !== 'sort').length,
);

function applyFilter(name: string, value: string): void {
    const q = query.value.trim();
    const filters: Record<string, string> = {
        ...currentFilters(),
        [name]: value,
    };

    // A preset date replaces a custom range.
    if (name === 'date') {
        delete filters.from;
        delete filters.to;
    }

    router.get('/search', q === '' ? filters : { ...filters, q });
}

function clear(): void {
    query.value = '';
    input.value?.focus();
}

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

// "/" jumps to the search field, as on most sites, unless the user is
// typing somewhere or a dialog is open.
function onKeydown(event: KeyboardEvent): void {
    if (
        event.key !== '/' ||
        event.defaultPrevented ||
        event.ctrlKey ||
        event.metaKey ||
        event.altKey ||
        event.isComposing ||
        isTyping(event.target) ||
        isTyping(document.activeElement) ||
        document.querySelector('[role="dialog"], [aria-modal="true"]') !== null
    ) {
        return;
    }

    event.preventDefault();
    input.value?.focus();
    input.value?.select();
}

function onInputKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && !event.isComposing) {
        // Leaves the field; the page's own Escape handling is not needed.
        event.stopPropagation();
        input.value?.blur();
    }
}

onMounted(() => document.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));
</script>

<template>
    <form
        role="search"
        class="min-w-0 flex-1"
        data-shell="search"
        @submit.prevent="submit"
    >
        <!-- A filled field (no outline), the filters inside it on the right -->
        <div
            class="flex h-12 w-full items-center gap-1 rounded-full bg-surface-container-high ps-4 pe-1.5 transition-colors has-[input:focus]:bg-surface-container-highest has-[input:focus]:ring-2 has-[input:focus]:ring-primary/60 lg:max-w-2xl"
        >
            <Icon
                name="search"
                :size="22"
                class="pointer-events-none shrink-0 text-on-surface-variant"
            />
            <input
                ref="input"
                v-model="query"
                type="search"
                name="q"
                enterkeyhint="search"
                autocomplete="off"
                autocapitalize="off"
                spellcheck="false"
                maxlength="200"
                aria-keyshortcuts="/"
                :aria-label="t('shell.search.label')"
                :placeholder="t('shell.search.placeholder')"
                class="h-full min-w-0 flex-1 bg-transparent ps-2 type-body-large text-on-surface outline-none placeholder:text-on-surface-variant [&::-webkit-search-cancel-button]:appearance-none [&::-webkit-search-decoration]:appearance-none"
                @keydown="onInputKeydown"
                @focus="focused = true"
                @blur="focused = false"
            />
            <button
                v-if="query !== ''"
                type="button"
                class="flex size-9 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :title="t('search.header.clear')"
                :aria-label="t('search.header.clear')"
                data-action="clear-search"
                @click="clear"
            >
                <Icon name="close" :size="20" />
            </button>
            <kbd
                v-else-if="!focused"
                class="pointer-events-none me-1 hidden shrink-0 rounded-md border border-outline-variant px-1.5 font-sans text-[11px] leading-5 text-on-surface-variant pointer-fine:lg:block"
                :title="t('search.header.shortcut')"
                aria-hidden="true"
                >/</kbd
            >

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <button
                        type="button"
                        class="flex h-9 shrink-0 items-center gap-1.5 rounded-full px-2.5 type-label-large transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none sm:px-3"
                        :class="
                            activeFilters
                                ? 'bg-secondary-container text-on-secondary-container'
                                : 'text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface'
                        "
                        :title="t('search.filters.label')"
                        :aria-label="t('search.filters.label')"
                        data-action="search-filters"
                    >
                        <Icon name="tune" :size="20" />
                        <span class="max-sm:hidden">{{
                            t('shell.search.filters')
                        }}</span>
                        <span
                            v-if="activeFilters"
                            class="flex size-5 items-center justify-center rounded-full bg-primary type-label-small text-on-primary"
                            >{{ activeFilters }}</span
                        >
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="w-80">
                    <DropdownMenuLabel>{{
                        t('search.type.label')
                    }}</DropdownMenuLabel>
                    <div class="grid grid-cols-2 gap-0.5">
                        <DropdownMenuItem
                            v-for="filter in TYPE_FILTERS"
                            :key="filter.value"
                            :data-search-type="filter.value"
                            @select="applyFilter('type', filter.value)"
                        >
                            <Icon :name="filter.icon" :size="20" />
                            <span class="truncate">{{
                                t(`search.type.${filter.value}`)
                            }}</span>
                        </DropdownMenuItem>
                    </div>
                    <DropdownMenuSeparator />
                    <DropdownMenuLabel>{{
                        t('search.date.label')
                    }}</DropdownMenuLabel>
                    <DropdownMenuItem
                        v-for="preset in DATE_FILTERS"
                        :key="preset"
                        :data-search-date="preset"
                        @select="applyFilter('date', preset)"
                    >
                        <Icon name="calendar_today" :size="20" />
                        {{ t(`search.date.${preset}`) }}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        data-search-starred
                        @select="applyFilter('starred', '1')"
                    >
                        <Icon name="star" :size="20" />
                        {{ t('search.starred') }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    </form>
</template>
