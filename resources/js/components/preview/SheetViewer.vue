<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    ref,
    shallowRef,
    useAttrs,
    watch,
} from 'vue';
import { useI18n } from 'vue-i18n';
import type * as XlsxLib from 'xlsx';
import type { CellObject, Range, WorkBook, WorkSheet } from 'xlsx';
import Icon from '@/components/Icon.vue';
import TextViewer from '@/components/preview/TextViewer.vue';
import { useFileBytes } from '@/composables/useFileBytes';
import { formatBytes, formatNumber } from '@/composables/useFormat';
import { isDelimitedText, SHEET_MAX, TEXT_MAX } from '@/lib/fileKinds';

/**
 * Spreadsheets (xlsx, xls, ods) and delimited text (csv, tsv) as a table.
 *
 * SheetJS is loaded only when such a file is opened and reads at most
 * ROW_LIMIT (+1) rows of every sheet; the table shows at most ROW_LIMIT
 * rows by COL_LIMIT columns with a notice of what was left out. Every cell
 * is printed with text interpolation (never sheet_to_html, never v-html),
 * so a cell holding "<b>x</b>" shows exactly that.
 *
 * CSV and TSV also offer the Source: the text viewer, with the owner's
 * editor when the file is editable. Opening the file in edit mode starts
 * there. After the source was saved, the table reads the file again.
 *
 * Takes the props of every in-memory viewer of PreviewBody plus
 * `maxTextBytes` for the source; any other attribute (edit, saveUrl...)
 * and the saved / dirty listeners go on to the text viewer.
 */
defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        name: string;
        src: string;
        mime?: string | null;
        size?: number | null;
        maxBytes?: number;
        /** Limit of the Source view (the editor's for the owner). */
        maxTextBytes?: number;
        editable?: boolean;
    }>(),
    {
        mime: null,
        size: null,
        maxBytes: SHEET_MAX,
        maxTextBytes: TEXT_MAX,
        editable: false,
    },
);

const emit = defineEmits<{
    'too-large': [];
    error: [];
}>();

const { t } = useI18n();
const attrs = useAttrs();

const ROW_LIMIT = 1000;
const COL_LIMIT = 200;

const delimited = computed(() => isDelimitedText(props.name));
const tsv = computed(() => props.name.toLowerCase().endsWith('.tsv'));

// ── Loading ─────────────────────────────────────────────────────────────────
/** Bumped after the source was saved: the table must not show old bytes. */
const refresh = ref(0);

const { state, bytes } = useFileBytes(() => ({
    // The URL of the content stays the same after the editor saved (the
    // preview keeps it on purpose), so the reload bypasses the cache with
    // a parameter the server ignores.
    src:
        refresh.value === 0
            ? props.src
            : `${props.src}${props.src.includes('?') ? '&' : '?'}fresh=${refresh.value}`,
    size: refresh.value === 0 ? props.size : null,
    max: props.maxBytes,
}));

interface Cell {
    text: string;
    /** Numbers and dates are right-aligned, like in a spreadsheet. */
    numeric: boolean;
    rowspan: number;
    colspan: number;
    /** Covered by a merged cell to its left or above: not drawn. */
    covered: boolean;
}

interface SheetTable {
    /** Column letters of the shown columns. */
    columns: string[];
    /** Row numbers (1-based) of the shown rows. */
    rowNumbers: number[];
    rows: Cell[][];
    totalRows: number;
    totalColumns: number;
}

interface SheetEntry {
    name: string;
    hidden: boolean;
    sheet: WorkSheet;
}

type XlsxModule = typeof XlsxLib;

const parsing = ref(false);
const workbook = shallowRef<{ xlsx: XlsxModule; sheets: SheetEntry[] } | null>(
    null,
);
/** Index of the sheet shown. */
const active = ref(0);
/** Tables built so far, by sheet index (built when a tab is opened). */
const tables = new Map<number, SheetTable>();
/** Records counted in the CSV text (SheetJS stops at the row limit). */
let delimitedRows: number | null = null;
let disposed = false;
let run = 0;

/** UTF-8 (BOM dropped) or, when that is invalid, Windows-1252. */
function decodeText(data: Uint8Array): string {
    const body =
        data.length >= 3 &&
        data[0] === 0xef &&
        data[1] === 0xbb &&
        data[2] === 0xbf
            ? data.subarray(3)
            : data;

    try {
        return new TextDecoder('utf-8', { fatal: true }).decode(body);
    } catch {
        return new TextDecoder('windows-1252').decode(body);
    }
}

/**
 * Records in delimited text: line breaks outside quoted fields (a quote
 * only opens a field it starts, as SheetJS reads it).
 */
function countRecords(text: string): number {
    let records = 0;
    let quoted = false;
    let fieldStart = true;
    let startsWithQuote = false;
    let i = text.startsWith('sep=') ? text.search(/\r\n?|\n/) : 0;

    if (i < 0) {
        return 0;
    }

    if (i > 0) {
        i += text.charCodeAt(i) === 13 && text.charCodeAt(i + 1) === 10 ? 2 : 1;
    }

    const last = text.length;

    for (; i < last; i++) {
        const code = text.charCodeAt(i);

        if (fieldStart) {
            startsWithQuote = code === 0x22;
            fieldStart = false;
        }

        if (code === 0x22) {
            if (startsWithQuote) {
                quoted = !quoted;
            }

            continue;
        }

        if (quoted) {
            continue;
        }

        // , ; tab |: the separators SheetJS guesses from.
        if (code === 0x2c || code === 0x3b || code === 0x09 || code === 0x7c) {
            fieldStart = true;
        } else if (code === 10 || code === 13) {
            if (code === 13 && text.charCodeAt(i + 1) === 10) {
                i++;
            }

            records++;
            fieldStart = true;
        }
    }

    const end = text.charCodeAt(last - 1);

    if (last > 0 && end !== 10 && end !== 13) {
        records++;
    }

    return records;
}

async function parse(data: Uint8Array) {
    const own = ++run;

    parsing.value = true;

    try {
        const xlsx = await import('xlsx');

        // Let the spinner paint: reading a large workbook takes a moment.
        await new Promise((resolve) => window.setTimeout(resolve, 16));

        if (disposed || own !== run) {
            return;
        }

        let book: WorkBook;

        if (delimited.value) {
            const text = decodeText(data);

            // An empty CSV is an empty sheet, not a damaged file.
            if (text.trim() === '') {
                delimitedRows = 0;
                tables.clear();
                workbook.value = {
                    xlsx,
                    sheets: [{ name: props.name, hidden: false, sheet: {} }],
                };
                active.value = 0;

                return;
            }

            delimitedRows = countRecords(text);
            book = xlsx.read(text, {
                type: 'string',
                dense: true,
                // Cells stay the text of the file: no number or date
                // guessing (leading zeros, phone numbers, codes).
                raw: true,
                sheetRows: ROW_LIMIT + 1,
                ...(tsv.value ? { FS: '\t' } : {}),
            });
        } else {
            delimitedRows = null;
            book = xlsx.read(data, {
                type: 'array',
                dense: true,
                cellDates: true,
                cellFormula: false,
                cellHTML: false,
                sheetRows: ROW_LIMIT + 1,
            });
        }

        if (disposed || own !== run) {
            return;
        }

        const meta = book.Workbook?.Sheets ?? [];
        const sheets: SheetEntry[] = [];

        book.SheetNames.forEach((name, index) => {
            const hidden = meta[index]?.Hidden ?? 0;
            const sheet = book.Sheets[name];

            // "Very hidden" sheets are internal to the workbook.
            if (sheet && hidden !== 2) {
                sheets.push({ name, hidden: hidden === 1, sheet });
            }
        });

        if (sheets.length === 0) {
            throw new Error('No sheets');
        }

        tables.clear();
        workbook.value = { xlsx, sheets };

        const firstVisible = sheets.findIndex((entry) => !entry.hidden);

        active.value = Math.min(Math.max(active.value, 0), sheets.length - 1);

        if (refresh.value === 0 || sheets[active.value]?.hidden) {
            active.value = Math.max(firstVisible, 0);
        }
    } catch {
        if (!disposed && own === run) {
            emit('error');
        }
    } finally {
        if (own === run) {
            parsing.value = false;
        }
    }
}

watch(
    state,
    (current) => {
        if (current === 'too-large') {
            emit('too-large');
        } else if (current === 'error') {
            emit('error');
        } else if (current === 'ready' && bytes.value) {
            void parse(bytes.value);
        }
    },
    { immediate: true },
);

// ── Table ───────────────────────────────────────────────────────────────────

function emptyTable(): SheetTable {
    return {
        columns: [],
        rowNumbers: [],
        rows: [],
        totalRows: 0,
        totalColumns: 0,
    };
}

function buildTable(xlsx: XlsxModule, sheet: WorkSheet): SheetTable {
    const ref = sheet['!ref'];

    if (!ref) {
        return emptyTable();
    }

    const range: Range = xlsx.utils.decode_range(ref);
    const full: Range = sheet['!fullref']
        ? xlsx.utils.decode_range(sheet['!fullref'])
        : range;
    const lastRow = Math.min(range.e.r, range.s.r + ROW_LIMIT - 1);
    const lastCol = Math.min(range.e.c, range.s.c + COL_LIMIT - 1);
    const dense = sheet['!data'] as (CellObject | undefined)[][] | undefined;
    const cellAt = (r: number, c: number): CellObject | undefined =>
        dense
            ? dense[r]?.[c]
            : (sheet[xlsx.utils.encode_cell({ r, c })] as
                  | CellObject
                  | undefined);

    const rows: Cell[][] = [];
    let usedRows = 0;
    let usedCols = 0;

    for (let r = range.s.r; r <= lastRow; r++) {
        const row: Cell[] = [];

        for (let c = range.s.c; c <= lastCol; c++) {
            const cell = cellAt(r, c);
            let text = '';

            if (cell && cell.t !== 'z') {
                try {
                    text = xlsx.utils.format_cell(cell);
                } catch {
                    text = cell.v === undefined ? '' : String(cell.v);
                }
            }

            if (text !== '') {
                usedRows = r - range.s.r + 1;
                usedCols = Math.max(usedCols, c - range.s.c + 1);
            }

            row.push({
                text,
                numeric: !!cell && (cell.t === 'n' || cell.t === 'd'),
                rowspan: 1,
                colspan: 1,
                covered: false,
            });
        }

        rows.push(row);
    }

    // Merged cells inside the shown area (clipped to it).
    for (const merge of (sheet['!merges'] ?? []) as Range[]) {
        const top = merge.s.r - range.s.r;
        const left = merge.s.c - range.s.c;
        const bottom = Math.min(merge.e.r - range.s.r, rows.length - 1);
        const right = Math.min(merge.e.c - range.s.c, lastCol - range.s.c);

        if (top < 0 || left < 0 || top > bottom || left > right) {
            continue;
        }

        const anchor = rows[top]?.[left];

        if (!anchor || anchor.covered) {
            continue;
        }

        for (let r = top; r <= bottom; r++) {
            for (let c = left; c <= right; c++) {
                if (r !== top || c !== left) {
                    rows[r][c].covered = true;
                }
            }
        }

        anchor.rowspan = bottom - top + 1;
        anchor.colspan = right - left + 1;
        usedRows = Math.max(usedRows, anchor.text !== '' ? bottom + 1 : 0);
        usedCols = Math.max(usedCols, anchor.text !== '' ? right + 1 : 0);
    }

    // A formatted but empty tail (a whole styled column) is not content.
    const shownRows = rows.slice(0, usedRows).map((row) => {
        const cut = row.slice(0, usedCols);

        // A merge reaching past the cut keeps its anchor inside it.
        for (const cell of cut) {
            if (cell.colspan > 1) {
                cell.colspan = Math.min(cell.colspan, cut.length);
            }
        }

        return cut;
    });

    for (let r = 0; r < shownRows.length; r++) {
        for (const cell of shownRows[r]) {
            if (cell.rowspan > 1) {
                cell.rowspan = Math.min(cell.rowspan, shownRows.length - r);
            }
        }
    }

    const columns: string[] = [];

    for (let c = 0; c < usedCols; c++) {
        columns.push(xlsx.utils.encode_col(range.s.c + c));
    }

    return {
        columns,
        rowNumbers: shownRows.map((_, index) => range.s.r + index + 1),
        rows: shownRows,
        totalRows:
            delimitedRows !== null
                ? Math.max(delimitedRows, shownRows.length)
                : full.e.r - full.s.r + 1,
        totalColumns: full.e.c - full.s.c + 1,
    };
}

const sheets = computed(() => workbook.value?.sheets ?? []);

const table = computed<SheetTable | null>(() => {
    const book = workbook.value;
    const entry = book?.sheets[active.value];

    if (!book || !entry) {
        return null;
    }

    let built = tables.get(active.value);

    if (!built) {
        try {
            built = buildTable(book.xlsx, entry.sheet);
        } catch {
            built = emptyTable();
        }

        tables.set(active.value, built);
    }

    return built;
});

const rowsCut = computed(
    () => !!table.value && table.value.totalRows > ROW_LIMIT,
);
const colsCut = computed(
    () => !!table.value && table.value.totalColumns > COL_LIMIT,
);

const scroller = ref<HTMLElement | null>(null);

function selectSheet(index: number) {
    if (index === active.value) {
        return;
    }

    active.value = index;
    void nextTick(() => scroller.value?.scrollTo({ top: 0, left: 0 }));
}

function onTabKey(event: KeyboardEvent, index: number) {
    const count = sheets.value.length;
    let next: number | null = null;

    if (event.key === 'ArrowRight') {
        next = (index + 1) % count;
    } else if (event.key === 'ArrowLeft') {
        next = (index - 1 + count) % count;
    } else if (event.key === 'Home') {
        next = 0;
    } else if (event.key === 'End') {
        next = count - 1;
    }

    if (next === null) {
        return;
    }

    event.preventDefault();
    selectSheet(next);
    void nextTick(() =>
        document
            .querySelector<HTMLElement>(`[data-sheet-tab="${next}"]`)
            ?.focus(),
    );
}

// ── Source (CSV / TSV) ──────────────────────────────────────────────────────
const startsInSource = delimited.value && !!attrs.edit;
const mode = ref<'table' | 'source'>(startsInSource ? 'source' : 'table');
/** The text viewer is mounted the first time Source is chosen. */
const sourceMounted = ref(startsInSource);
const sourceTooLarge = ref(false);
const sourceFailed = ref(false);
const sourceDirty = ref(false);

function showSource() {
    mode.value = 'source';
    sourceMounted.value = true;
}

function showTable() {
    if (!sourceDirty.value) {
        mode.value = 'table';
    }
}

function onSourceSaved() {
    // The table reads the new content when it is shown again.
    refresh.value++;
}

onBeforeUnmount(() => {
    disposed = true;
});

function toggleClass(active: boolean): string {
    return `flex h-7 items-center gap-1.5 rounded-md px-2.5 text-[12.5px] font-medium transition-colors disabled:pointer-events-none disabled:opacity-40 ${
        active
            ? 'bg-secondary-container text-on-secondary-container'
            : 'text-on-surface-variant hover:bg-surface-container hover:text-on-surface'
    }`;
}
</script>

<template>
    <div
        class="flex h-full min-h-0 flex-col bg-surface-container-lowest"
        data-viewer="sheet"
        :data-state="workbook ? 'ready' : state"
        :data-mode="mode"
    >
        <!-- Toolbar: Table | Source for delimited text -->
        <div
            v-if="delimited"
            class="flex shrink-0 flex-wrap items-center gap-2 border-b border-outline-variant bg-surface px-2 py-1.5 sm:px-3"
        >
            <div
                class="flex shrink-0 rounded-lg border border-outline-variant p-0.5"
                role="group"
                :aria-label="t('viewer.sheetView')"
            >
                <button
                    type="button"
                    :class="toggleClass(mode === 'table')"
                    :aria-pressed="mode === 'table'"
                    :disabled="sourceDirty && mode !== 'table'"
                    :title="sourceDirty ? t('viewer.saveFirst') : undefined"
                    data-action="sheet-table"
                    @click="showTable"
                >
                    <Icon name="table" :size="16" />
                    {{ t('viewer.table') }}
                </button>
                <button
                    type="button"
                    :class="toggleClass(mode === 'source')"
                    :aria-pressed="mode === 'source'"
                    data-action="sheet-source"
                    @click="showSource"
                >
                    <Icon name="code" :size="16" />
                    {{ t('viewer.source') }}
                </button>
            </div>
        </div>

        <!-- Table -->
        <div v-show="mode === 'table'" class="flex min-h-0 flex-1 flex-col">
            <div
                v-if="!table"
                class="flex h-full flex-col items-center justify-center gap-3"
                role="status"
                :aria-label="t('common.loading')"
            >
                <Icon
                    name="progress_activity"
                    :size="40"
                    class="animate-spin text-primary"
                />
                <p v-if="parsing" class="text-[13px] text-on-surface-variant">
                    {{ t('viewer.readingSheet') }}
                </p>
            </div>

            <template v-else>
                <div
                    v-if="rowsCut || colsCut"
                    class="flex shrink-0 items-start gap-2 border-b border-outline-variant bg-secondary-container px-3 py-2 text-[12.5px] text-on-surface"
                    role="note"
                    data-sheet-notice="truncated"
                >
                    <Icon
                        name="info"
                        :size="16"
                        class="mt-px shrink-0 text-primary"
                    />
                    <span>
                        <template v-if="rowsCut">{{
                            t('viewer.firstRows', {
                                shown: formatNumber(ROW_LIMIT),
                                total: formatNumber(table.totalRows),
                            })
                        }}</template>
                        <template v-if="rowsCut && colsCut"> · </template>
                        <template v-if="colsCut">{{
                            t('viewer.firstColumns', {
                                shown: formatNumber(COL_LIMIT),
                                total: formatNumber(table.totalColumns),
                            })
                        }}</template>
                    </span>
                </div>

                <div
                    ref="scroller"
                    class="relative min-h-0 flex-1 overflow-auto"
                    data-sheet-scroller
                >
                    <p
                        v-if="table.rows.length === 0"
                        class="py-12 text-center text-[13.5px] text-on-surface-variant italic"
                        data-sheet-empty
                    >
                        {{ t('viewer.emptySheet') }}
                    </p>
                    <table
                        v-else
                        class="border-separate border-spacing-0 text-[13px] text-on-surface"
                        data-sheet-table
                    >
                        <thead>
                            <tr>
                                <th
                                    class="sticky top-0 left-0 z-20 h-7 min-w-10 border-r border-b border-outline-variant bg-surface-container px-2"
                                    scope="col"
                                >
                                    <span class="sr-only">#</span>
                                </th>
                                <th
                                    v-for="column in table.columns"
                                    :key="column"
                                    class="sticky top-0 z-10 h-7 border-r border-b border-outline-variant bg-surface-container px-2 text-center text-[11.5px] font-medium text-on-surface-variant"
                                    scope="col"
                                >
                                    {{ column }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="(row, r) in table.rows"
                                :key="table.rowNumbers[r]"
                            >
                                <th
                                    class="sticky left-0 z-[5] border-r border-b border-outline-variant bg-surface-container px-2 text-right text-[11.5px] font-medium text-on-surface-variant tabular-nums"
                                    scope="row"
                                >
                                    {{ table.rowNumbers[r] }}
                                </th>
                                <template v-for="(cell, c) in row" :key="c">
                                    <td
                                        v-if="!cell.covered"
                                        :rowspan="
                                            cell.rowspan > 1
                                                ? cell.rowspan
                                                : undefined
                                        "
                                        :colspan="
                                            cell.colspan > 1
                                                ? cell.colspan
                                                : undefined
                                        "
                                        class="max-w-[28rem] overflow-hidden border-r border-b border-outline-variant px-2 py-1 align-top text-ellipsis whitespace-pre"
                                        :class="
                                            cell.numeric
                                                ? 'text-right tabular-nums'
                                                : ''
                                        "
                                        :title="
                                            cell.text.length > 40
                                                ? cell.text
                                                : undefined
                                        "
                                        v-text="cell.text"
                                    ></td>
                                </template>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Sheet tabs -->
                <div
                    v-if="sheets.length > 1"
                    class="flex shrink-0 gap-1 overflow-x-auto border-t border-outline-variant bg-surface px-2 py-1.5"
                    role="tablist"
                    :aria-label="t('viewer.sheetTabs')"
                    data-sheet-tabs
                >
                    <button
                        v-for="(entry, index) in sheets"
                        :key="index"
                        type="button"
                        role="tab"
                        :aria-selected="index === active"
                        :tabindex="index === active ? 0 : -1"
                        :data-sheet-tab="index"
                        class="flex h-8 shrink-0 items-center gap-1 rounded-lg px-3 text-[12.5px] font-medium whitespace-nowrap transition-colors"
                        :class="[
                            index === active
                                ? 'bg-secondary-container text-on-secondary-container'
                                : 'text-on-surface-variant hover:bg-surface-container hover:text-on-surface',
                            entry.hidden ? 'italic' : '',
                        ]"
                        :title="
                            entry.hidden ? t('viewer.hiddenSheet') : undefined
                        "
                        @click="selectSheet(index)"
                        @keydown="onTabKey($event, index)"
                    >
                        <Icon
                            v-if="entry.hidden"
                            name="visibility_off"
                            :size="14"
                        />
                        <span class="max-w-[14rem] truncate">{{
                            entry.name
                        }}</span>
                    </button>
                </div>
            </template>
        </div>

        <!-- Source (CSV / TSV) -->
        <div
            v-if="delimited && sourceMounted"
            v-show="mode === 'source'"
            class="min-h-0 flex-1"
        >
            <div
                v-if="sourceTooLarge || sourceFailed"
                class="flex h-full flex-col items-center justify-center gap-3 p-8 text-center"
                :data-sheet-source="sourceTooLarge ? 'too-large' : 'error'"
            >
                <Icon
                    :name="sourceTooLarge ? 'description' : 'error'"
                    :size="36"
                    class="text-on-surface-variant"
                />
                <p class="text-[14px] font-semibold text-on-surface">
                    {{
                        sourceTooLarge
                            ? t('viewer.sourceTooLarge')
                            : t('viewer.loadFailed')
                    }}
                </p>
                <p
                    v-if="sourceTooLarge"
                    class="max-w-md text-[13px] text-on-surface-variant"
                >
                    {{
                        t('viewer.sourceTooLargeHint', {
                            max: formatBytes(maxTextBytes),
                        })
                    }}
                </p>
            </div>
            <TextViewer
                v-else
                v-bind="attrs"
                :name="name"
                :src="src"
                :mime="mime"
                :size="size"
                :max-bytes="maxTextBytes"
                :editable="editable"
                @too-large="sourceTooLarge = true"
                @error="sourceFailed = true"
                @dirty="sourceDirty = $event"
                @saved="onSourceSaved"
            />
        </div>
    </div>
</template>
