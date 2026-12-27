<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios, { isAxiosError } from 'axios';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import {
    destroy as destroyRoute,
    resume as resumeRoute,
    show as showRoute,
    start as startRoute,
    stop as stopRoute,
} from '@/actions/App/Http/Controllers/Settings/ImportsController';
import ImportAtWork from '@/components/import/ImportAtWork.vue';
import ImportChecked from '@/components/import/ImportChecked.vue';
import ImportResult from '@/components/import/ImportResult.vue';
import ImportSetup from '@/components/import/ImportSetup.vue';
import { failureCode } from '@/components/import/reasons';
import type {
    Archive,
    ImportDraft,
    ImportOptions,
    ImportView,
    PastImport,
} from '@/components/import/types';

/**
 * Settings > Import (docs/import.md): bring photos and files from the
 * archives of another service. Choose and upload them, see what they hold,
 * then the server stores it; the page only follows, and can be closed.
 */
const props = defineProps<{
    current: ImportView | null;
    past: PastImport[];
    waiting: Archive[];
    folder: string | null;
}>();

const { t } = useI18n();

/**
 * How an import went is shown for a day to whoever comes back to the page,
 * unless they have closed it here already ("New import"). Kept is the end
 * of the last one closed: those before it do not come back either.
 */
const CLOSED = 'tidebox.import.closed';

function closedUntil(): string {
    try {
        return localStorage.getItem(CLOSED) ?? '';
    } catch {
        return '';
    }
}

function unlessClosed(current: ImportView | null): ImportView | null {
    if (current?.status !== 'done' && current?.status !== 'failed') {
        return current;
    }

    return (current.finished_at ?? '') <= closedUntil() ? null : current;
}

/** The import on screen; null for the first step. */
const view = shallowRef<ImportView | null>(unlessClosed(props.current));
const busy = ref(false);
const error = ref<string | null>(null);

const atWork = computed(
    () => view.value?.status === 'checking' || view.value?.status === 'running',
);
const over = computed(
    () => view.value?.status === 'done' || view.value?.status === 'failed',
);

// ── Following the work ──────────────────────────────────────────────────────

let timer: ReturnType<typeof setTimeout> | undefined;
let gone = false;
/** Counts what was asked for here: the answer to an older poll is dropped. */
let asked = 0;

function schedule(delay = 1500): void {
    clearTimeout(timer);

    if (!gone && atWork.value) {
        timer = setTimeout(poll, delay);
    }
}

async function poll(): Promise<void> {
    const id = view.value?.id;
    const mine = asked;

    if (!id) {
        return;
    }

    try {
        const { data } = await axios.get<ImportView>(showRoute.url(id));

        if (!gone && mine === asked) {
            take(data);
        }
    } catch (failure) {
        if (gone || mine !== asked) {
            return;
        }

        if (isAxiosError(failure) && failure.response?.status === 404) {
            // Cancelled from another tab.
            reset();
        } else if (failureCode(failure) === 'signed_out') {
            error.value = 'signed_out';
        } else {
            schedule(5000);
        }
    }
}

const top = ref<HTMLElement | null>(null);

/** Another step: from its beginning, also for who does not see the page. */
async function toTop(): Promise<void> {
    await nextTick();
    top.value?.closest('[data-settings-page]')?.scrollTo({ top: 0 });

    // The button that was pressed is gone, and the focus fell back on the
    // window around the page. Anywhere else it stays.
    if (document.activeElement?.contains(top.value)) {
        const title = top.value?.querySelector('h1');

        title?.setAttribute('tabindex', '-1');
        title?.classList.add('outline-none');
        title?.focus({ preventScroll: true });
    }
}

function take(next: ImportView | null): void {
    const before = view.value;
    view.value = next;

    if (before?.status !== next?.status) {
        void toTop();

        // It came to its end while somebody was looking.
        if (over.value && before?.id === next?.id) {
            router.reload({ only: ['past', 'waiting', 'storage'] });
        }
    }

    schedule();
}

/** What the first step begins with. */
const draft = shallowRef<ImportDraft | null>(null);

/** Back to the first step, with the archives of an import that did not begin. */
function reset(): void {
    const from = view.value;

    draft.value =
        from && from.started_at === null
            ? {
                  source: from.source,
                  archives: from.archives.flatMap((archive) =>
                      archive.file && archive.status !== 'failed'
                          ? [
                                {
                                    id: archive.file,
                                    name: archive.name,
                                    size: archive.size,
                                    folder: '',
                                    modified_at: null,
                                },
                            ]
                          : [],
                  ),
              }
            : null;
    asked++;
    error.value = null;
    take(null);
    router.reload({ only: ['past', 'waiting', 'folder', 'storage'] });
}

// Another tab began one: the server refused ours and the page asked again.
watch(
    () => props.current,
    (current) => {
        if (
            view.value === null &&
            current !== null &&
            current.status !== 'done' &&
            current.status !== 'failed'
        ) {
            take(current);
        }
    },
);

const SEEN = 'import-seen';

onMounted(() => {
    schedule();

    // Back and Forward bring back the page as it was when it was left: by
    // now that import may be over, or another one at work.
    if (router.restore(SEEN) !== true) {
        router.remember(true, SEEN);

        return;
    }

    const mine = asked;

    router.reload({
        only: ['current', 'past', 'waiting', 'folder'],
        onSuccess: () => {
            if (!gone && mine === asked) {
                take(unlessClosed(props.current));
            }
        },
    });
});
onBeforeUnmount(() => {
    gone = true;
    clearTimeout(timer);
});

// ── What the person asks for ────────────────────────────────────────────────

async function act(
    request: () => Promise<{ data: ImportView }>,
): Promise<void> {
    if (busy.value) {
        return;
    }

    busy.value = true;
    error.value = null;
    asked++;
    clearTimeout(timer);

    try {
        take((await request()).data);
    } catch (failure) {
        const code = failureCode(failure);

        error.value = code;

        // Something changed meanwhile (another tab, the end of the work).
        if (
            code === 'state' ||
            (isAxiosError(failure) && failure.response?.status === 404)
        ) {
            asked++;
            await poll();
        }

        if (code !== 'signed_out') {
            schedule();
        }
    } finally {
        busy.value = false;
    }
}

/** Done with the result: it stays among the past imports. */
function again(): void {
    const end = view.value?.finished_at ?? '';

    try {
        // An older one was looked up among the past ones: nothing new to keep.
        if (end > closedUntil()) {
            localStorage.setItem(CLOSED, end);
        }
    } catch {
        // No storage: it shows again at the next visit.
    }

    reset();
}

function start(options: ImportOptions): void {
    const id = view.value!.id;
    void act(() => axios.post<ImportView>(startRoute.url(id), options));
}

function stop(): void {
    const id = view.value!.id;
    void act(() => axios.post<ImportView>(stopRoute.url(id)));
}

function resume(): void {
    const id = view.value!.id;
    void act(() => axios.post<ImportView>(resumeRoute.url(id)));
}

function look(id: string): void {
    void act(() => axios.get<ImportView>(showRoute.url(id)));
}

async function drop(): Promise<void> {
    if (busy.value || !view.value) {
        return;
    }

    busy.value = true;
    error.value = null;
    asked++;
    clearTimeout(timer);

    try {
        await axios.delete(destroyRoute.url(view.value.id));
        reset();
    } catch (failure) {
        if (isAxiosError(failure) && failure.response?.status === 404) {
            reset();
        } else {
            error.value = failureCode(failure);
            schedule();
        }
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Head :title="t('import.title')" />

    <div ref="top" class="grid gap-8" data-page="import">
        <ImportSetup
            v-if="view === null"
            :waiting="waiting"
            :folder="folder"
            :past="past"
            :draft="draft"
            :error="error"
            @created="take"
            @look="look"
        />
        <ImportChecked
            v-else-if="view.status === 'ready'"
            :key="view.id"
            :view="view"
            :busy="busy"
            :error="error"
            @start="start"
            @cancel="drop"
        />
        <ImportResult v-else-if="over" :view="view" @again="again" />
        <ImportAtWork
            v-else
            :view="view"
            :busy="busy"
            :error="error"
            @stop="stop"
            @resume="resume"
            @drop="drop"
        />
    </div>
</template>
