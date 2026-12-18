<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { useMediaQuery } from '@vueuse/core';
import axios from 'axios';
import {
    computed,
    defineAsyncComponent,
    defineComponent,
    h,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import type { Component } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import CodeEditor from '@/components/preview/CodeEditor.vue';
import { useCloseGuard } from '@/composables/useFileUi';
import { formatBytes } from '@/composables/useFormat';
import { isMarkdown, TEXT_MAX } from '@/lib/fileKinds';
import type { FileItem } from '@/lib/files';

// Rendered markdown (and its styles, marked and DOMPurify) is only
// downloaded when a preview is first shown.
/** Offline, or a deploy replaced the chunk: says so; Source still works. */
const MarkdownUnavailable: Component = defineComponent({
    setup() {
        const { t } = useI18n();

        return () =>
            h(
                'p',
                {
                    class: 'px-6 py-10 text-center text-[13.5px] text-on-surface-variant',
                    'data-markdown-state': 'error',
                },
                t('viewer.markdownFailed'),
            );
    },
});

const MarkdownPreview = defineAsyncComponent(
    (): Promise<Component> =>
        import('@/components/preview/MarkdownPreview.vue')
            .then((module) => module.default as Component)
            .catch(() => MarkdownUnavailable),
);

/**
 * Text and code: shown highlighted in CodeMirror, read-only by default.
 * Takes the props every in-memory viewer of PreviewBody takes and reports
 * `too-large` and `error` to it; PreviewBody draws those two states, this
 * viewer draws loading, the content and its own notices.
 *
 * Reading (single rule): at most `maxBytes` are loaded (TEXT_MAX on public
 * pages; the owner's preview passes the editor limit, so whatever can be
 * edited can also be opened). The bytes are decoded as strict UTF-8; a BOM
 * is remembered and written back on save; a NUL byte means binary; any
 * other invalid UTF-8 is shown as Windows-1252 and stays read-only, so the
 * editor never rewrites bytes it did not understand.
 *
 * Editing (owner, `editable` and a `saveUrl`): Edit, then Save / Discard,
 * Ctrl/Cmd+S. The save sends the exact bytes (same line separator, BOM
 * kept) with If-Match; a 409 asks Overwrite / Reload / Cancel, a 419 gets a
 * fresh XSRF cookie and is retried once, a 401 keeps the text and offers it
 * as a download. Unsaved changes are guarded on close, Escape, Back,
 * previous / next (the close guard of FilePreview), on Inertia navigation
 * and on closing the tab.
 *
 * Markdown is shown rendered (Preview) with a switch to the highlighted
 * Source. While editing, a wide screen shows the editor and a live preview
 * side by side (refreshed 150 ms after typing stops); a narrow one switches
 * between them. The editor stays mounted in every mode, so its undo
 * history and unsaved changes are never lost by a switch.
 */
const props = withDefaults(
    defineProps<{
        name: string;
        src: string;
        mime?: string | null;
        /** Size when known: a larger file is refused without a request. */
        size?: number | null;
        maxBytes?: number;
        /** The owner may change the file. */
        editable?: boolean;
        /** Start in edit mode. */
        edit?: boolean;
        /** PUT target of a save; editing is offered only with one. */
        saveUrl?: string | null;
        /** Cheap authenticated GET, used to renew the XSRF cookie. */
        stateUrl?: string | null;
        /** ETag of the content as listed; the response's own wins. */
        etag?: string | null;
    }>(),
    {
        mime: null,
        size: null,
        maxBytes: TEXT_MAX,
        editable: false,
        edit: false,
        saveUrl: null,
        stateUrl: null,
        etag: null,
    },
);

const emit = defineEmits<{
    'too-large': [];
    error: [];
    /** New content is stored; the file as the server now has it. */
    saved: [file: FileItem];
    /** Unsaved changes appeared or went away. */
    dirty: [dirty: boolean];
}>();

const { t } = useI18n();
const page = usePage();

type LoadState = 'loading' | 'ready' | 'binary' | 'too-large' | 'error';

interface Loaded {
    text: string;
    /** The file starts with a UTF-8 byte order mark. */
    bom: boolean;
    /** "\n", "\r\n" or "\r". */
    separator: string;
    /** Not UTF-8: decoded as Windows-1252, read-only. */
    legacy: boolean;
    etag: string | null;
}

type ErrorKey =
    | 'too_large'
    | 'invalid_encoding'
    | 'not_editable'
    | 'quota_exceeded'
    | 'forbidden'
    | 'not_found'
    | 'storage_unavailable'
    | 'write_failed'
    | 'network'
    | 'unknown';

const KNOWN_ERRORS: ErrorKey[] = [
    'too_large',
    'invalid_encoding',
    'not_editable',
    'quota_exceeded',
    'storage_unavailable',
    'write_failed',
];

const BOM = [0xef, 0xbb, 0xbf];

// ── Loading ─────────────────────────────────────────────────────────────────
const state = ref<LoadState>('loading');
const loaded = shallowRef<Loaded | null>(null);
/** Bumped to mount the editor again with `loaded.text`. */
const generation = ref(0);
let controller: AbortController | null = null;

function detectSeparator(text: string): string {
    let crlf = 0;
    let lf = 0;
    let cr = 0;

    for (let i = 0; i < text.length; i++) {
        const code = text.charCodeAt(i);

        if (code === 13) {
            if (text.charCodeAt(i + 1) === 10) {
                crlf++;
                i++;
            } else {
                cr++;
            }
        } else if (code === 10) {
            lf++;
        }
    }

    if (crlf > 0 && crlf >= lf && crlf >= cr) {
        return '\r\n';
    }

    return cr > lf ? '\r' : '\n';
}

function decode(bytes: Uint8Array, etag: string | null): Loaded | null {
    const bom =
        bytes.length >= 3 &&
        bytes[0] === BOM[0] &&
        bytes[1] === BOM[1] &&
        bytes[2] === BOM[2];
    const body = bom ? bytes.subarray(3) : bytes;

    if (body.includes(0)) {
        return null;
    }

    let text: string;
    let legacy = false;

    try {
        text = new TextDecoder('utf-8', {
            fatal: true,
            ignoreBOM: true,
        }).decode(body);
    } catch {
        text = new TextDecoder('windows-1252').decode(body);
        legacy = true;
    }

    return { text, bom, separator: detectSeparator(text), legacy, etag };
}

/** Reads the body, giving up (null) once more than `max` bytes arrived. */
async function readCapped(
    response: Response,
    max: number,
    own: AbortController,
): Promise<Uint8Array | null> {
    if (!response.body) {
        const buffer = new Uint8Array(await response.arrayBuffer());

        return buffer.byteLength > max ? null : buffer;
    }

    const reader = response.body.getReader();
    const chunks: Uint8Array[] = [];
    let received = 0;

    for (;;) {
        const { done, value } = await reader.read();

        if (done) {
            break;
        }

        received += value.byteLength;

        if (received > max) {
            own.abort();

            return null;
        }

        chunks.push(value);
    }

    const out = new Uint8Array(received);
    let offset = 0;

    for (const chunk of chunks) {
        out.set(chunk, offset);
        offset += chunk.byteLength;
    }

    return out;
}

/**
 * Loads the content. `fresh` bypasses the HTTP cache (Reload after a
 * conflict); otherwise the browser revalidates with the ETag.
 */
async function load(fresh = false): Promise<boolean> {
    controller?.abort();
    controller = null;

    if (typeof props.size === 'number' && props.size > props.maxBytes) {
        state.value = 'too-large';

        return false;
    }

    const own = new AbortController();

    controller = own;
    state.value = 'loading';

    try {
        const response = await fetch(props.src, {
            signal: own.signal,
            credentials: 'same-origin',
            cache: fresh ? 'no-store' : 'no-cache',
        });

        // A redirect means the session ended and this is the sign-in page,
        // not the file: never show that as the content.
        if (!response.ok || response.redirected) {
            throw new Error(`HTTP ${response.status}`);
        }

        const declared = Number(response.headers.get('Content-Length'));

        if (Number.isFinite(declared) && declared > props.maxBytes) {
            own.abort();

            if (controller === own) {
                state.value = 'too-large';
            }

            return false;
        }

        const bytes = await readCapped(response, props.maxBytes, own);

        if (controller !== own) {
            return false;
        }

        if (bytes === null) {
            state.value = 'too-large';

            return false;
        }

        const result = decode(
            bytes,
            response.headers.get('ETag') ?? props.etag ?? null,
        );

        if (!result) {
            loaded.value = null;
            state.value = 'binary';

            return false;
        }

        loaded.value = result;
        editorReady.value = false;
        generation.value++;
        state.value = 'ready';

        return true;
    } catch {
        // An aborted request belongs to a source that is no longer shown:
        // whoever aborted it owns the state now.
        if (controller === own && !own.signal.aborted) {
            state.value = 'error';
        }

        return false;
    }
}

watch(
    state,
    (current) => {
        if (current === 'too-large') {
            emit('too-large');
        } else if (current === 'error') {
            emit('error');
        }
    },
    { immediate: true },
);

// ── Editor ──────────────────────────────────────────────────────────────────
type EditorHandle = InstanceType<typeof CodeEditor>;

const editor = ref<EditorHandle | null>(null);
const editorReady = ref(false);
const editorFailed = ref(false);
const editing = ref(false);
const dirty = ref(false);
const saving = ref(false);
const justSaved = ref(false);
const saveError = ref<string | null>(null);
const sessionExpired = ref(false);
const conflict = ref<{ etag: string | null } | null>(null);
let savedTimer: number | undefined;

const saveLimit = computed(
    () =>
        (page.props as { limits?: { editorMaxBytes?: number } }).limits
            ?.editorMaxBytes ?? props.maxBytes,
);

const canEdit = computed(
    () =>
        props.editable &&
        !!props.saveUrl &&
        state.value === 'ready' &&
        loaded.value !== null &&
        !loaded.value.legacy &&
        !editorFailed.value,
);

const isProse = computed(() => {
    const dot = props.name.lastIndexOf('.');
    const ext = dot > 0 ? props.name.slice(dot + 1).toLowerCase() : '';

    return ['', 'txt', 'text', 'md', 'markdown', 'log', 'rst', 'adoc'].includes(
        ext,
    );
});

const WRAP_KEY = 'cloudspace.editor.wrap';

function readWrap(prose: boolean): boolean {
    try {
        const stored = window.localStorage.getItem(
            `${WRAP_KEY}.${prose ? 'prose' : 'code'}`,
        );

        if (stored === '1' || stored === '0') {
            return stored === '1';
        }
    } catch {
        // Storage blocked: the default below.
    }

    return prose;
}

const wrap = ref(readWrap(isProse.value));

function toggleWrap() {
    wrap.value = !wrap.value;

    try {
        window.localStorage.setItem(
            `${WRAP_KEY}.${isProse.value ? 'prose' : 'code'}`,
            wrap.value ? '1' : '0',
        );
    } catch {
        // Remembered for this file only.
    }
}

const lineEnding = computed(() => {
    switch (loaded.value?.separator) {
        case '\r\n':
            return 'CRLF';
        case '\r':
            return 'CR';
        default:
            return 'LF';
    }
});

const encodingLabel = computed(() => {
    if (!loaded.value) {
        return '';
    }

    if (loaded.value.legacy) {
        return 'Windows-1252';
    }

    return loaded.value.bom ? 'UTF-8 BOM' : 'UTF-8';
});

// ── Markdown ────────────────────────────────────────────────────────────────
const markdown = computed(() => isMarkdown(props.name));
const wide = useMediaQuery('(min-width: 1024px)');
/** What a markdown file shows when editor and preview are not side by side. */
const mdMode = ref<'preview' | 'source'>('preview');
const splitView = computed(() => markdown.value && editing.value && wide.value);
const showEditor = computed(
    () => !markdown.value || splitView.value || mdMode.value === 'source',
);
const showPreview = computed(
    () => markdown.value && (splitView.value || mdMode.value === 'preview'),
);
/** Mounted (and its libraries loaded) the first time it is shown. */
const previewMounted = ref(false);
/** The text the preview renders: the file, or the editor's while editing. */
const previewSource = ref('');
let previewTimer: number | undefined;

function refreshPreview() {
    window.clearTimeout(previewTimer);

    const snapshot = editor.value?.snapshot();

    if (snapshot) {
        previewSource.value = snapshot.text;
    }
}

// A new text (loaded, reloaded, saved) or the editor mounted again with
// the saved one (Discard): the preview follows it at once.
watch(
    [loaded, generation],
    () => {
        window.clearTimeout(previewTimer);
        previewSource.value = loaded.value?.text ?? '';
    },
    { immediate: true },
);

watch(
    showPreview,
    (shown) => {
        if (!shown) {
            return;
        }

        previewMounted.value = true;

        // Typed while the preview was hidden (narrow screen).
        if (editing.value || dirty.value) {
            refreshPreview();
        }
    },
    { immediate: true },
);

function onEditorChange() {
    if (!showPreview.value) {
        return;
    }

    window.clearTimeout(previewTimer);
    previewTimer = window.setTimeout(refreshPreview, 150);
}

/** `edit` asks for edit mode once, when the text first appears. */
let autoEdit = props.edit;

function onEditorReady() {
    editorReady.value = true;

    if (autoEdit && canEdit.value) {
        autoEdit = false;
        startEdit();
    } else if (editing.value) {
        // Mounted again (Reload, Discard) while editing.
        void nextTick(() => editor.value?.focus());
    }
}

function onEditorFailed() {
    editorFailed.value = true;
    editing.value = false;
}

function onDirty(value: boolean) {
    dirty.value = value;

    if (value) {
        justSaved.value = false;
    }
}

function startEdit() {
    if (!canEdit.value) {
        return;
    }

    editing.value = true;
    saveError.value = null;

    // A narrow screen has room for one pane: the editor.
    if (markdown.value && !wide.value) {
        mdMode.value = 'source';
    }

    void nextTick(() => editor.value?.focus());
}

watch(
    () => props.edit,
    (edit) => {
        if (!edit) {
            return;
        }

        if (editorReady.value) {
            startEdit();
        } else {
            autoEdit = true;
        }
    },
);

watch(dirty, (value) => emit('dirty', value));

/** The bytes to store for a text: BOM (if the file had one) + UTF-8. */
function encode(text: string): Uint8Array<ArrayBuffer> {
    const body = new TextEncoder().encode(text);

    if (!loaded.value?.bom) {
        return body;
    }

    const out = new Uint8Array(body.byteLength + BOM.length);

    out.set(BOM, 0);
    out.set(body, BOM.length);

    return out;
}

interface SaveResponse {
    file: FileItem;
    etag: string;
    outcome: string;
}

/** A GET through the web middleware hands out a new XSRF-TOKEN cookie. */
async function refreshXsrf(): Promise<void> {
    try {
        await axios.get(props.stateUrl ?? window.location.pathname, {
            headers: { Accept: 'application/json' },
        });
    } catch {
        // A 401 here still carried the cookie; the retry tells the rest.
    }
}

async function put(
    body: Uint8Array<ArrayBuffer>,
    ifMatch: string | null,
    keepVersion: boolean,
) {
    const send = () =>
        axios.put<SaveResponse>(
            props.saveUrl as string,
            new Blob([body], { type: 'application/octet-stream' }),
            {
                headers: {
                    'Content-Type': 'application/octet-stream',
                    Accept: 'application/json',
                    ...(ifMatch ? { 'If-Match': ifMatch } : {}),
                    // The replaced content was saved elsewhere: never let
                    // this save coalesce it away.
                    ...(keepVersion ? { 'X-Keep-Version': '1' } : {}),
                },
            },
        );

    try {
        return await send();
    } catch (error) {
        if (axios.isAxiosError(error) && error.response?.status === 419) {
            await refreshXsrf();

            return await send();
        }

        throw error;
    }
}

function errorKey(error: unknown): ErrorKey | 'conflict' | 'session' {
    if (!axios.isAxiosError(error)) {
        return 'unknown';
    }

    const response = error.response;

    if (!response) {
        return 'network';
    }

    if (response.status === 401 || response.status === 419) {
        return 'session';
    }

    if (response.status === 409) {
        return 'conflict';
    }

    const code = (response.data as { code?: unknown } | undefined)?.code;

    if (typeof code === 'string' && (KNOWN_ERRORS as string[]).includes(code)) {
        return code as ErrorKey;
    }

    switch (response.status) {
        case 413:
            return 'too_large';
        case 403:
            return 'forbidden';
        case 404:
            return 'not_found';
        default:
            return 'unknown';
    }
}

function errorMessage(key: ErrorKey): string {
    return key === 'too_large'
        ? t('editor.errors.too_large', { max: formatBytes(saveLimit.value) })
        : t(`editor.errors.${key}`);
}

/**
 * Stores what the editor holds. `ifMatch` overrides the ETag the content
 * was loaded with (Overwrite after a conflict). Resolves true when stored.
 */
async function save(ifMatch?: string): Promise<boolean> {
    if (!editing.value || saving.value || !editor.value || !props.saveUrl) {
        return false;
    }

    // Nothing new to store (Ctrl+S on a saved text).
    if (!dirty.value && ifMatch === undefined) {
        return true;
    }

    const snapshot = editor.value.snapshot();

    if (!snapshot || !loaded.value) {
        return false;
    }

    const body = encode(snapshot.text);

    saveError.value = null;

    if (body.byteLength > saveLimit.value) {
        saveError.value = errorMessage('too_large');

        return false;
    }

    saving.value = true;

    try {
        const response = await put(
            body,
            ifMatch ?? loaded.value.etag,
            ifMatch !== undefined,
        );
        const data = response.data;

        // Anything but our JSON (a sign-in page after a redirect) is not a
        // confirmation that the text was stored.
        if (!data || typeof data !== 'object' || !data.file || !data.etag) {
            sessionExpired.value = true;

            return false;
        }

        loaded.value = {
            ...loaded.value,
            text: snapshot.text,
            etag: data.etag,
        };
        editor.value?.markSaved(snapshot.doc);
        sessionExpired.value = false;
        conflict.value = null;
        justSaved.value = true;
        window.clearTimeout(savedTimer);
        savedTimer = window.setTimeout(() => {
            justSaved.value = false;
        }, 4000);
        emit('saved', data.file);

        return true;
    } catch (error) {
        const key = errorKey(error);

        if (key === 'session') {
            sessionExpired.value = true;
        } else if (key === 'conflict') {
            const etag = axios.isAxiosError(error)
                ? (error.response?.data as { etag?: unknown } | undefined)?.etag
                : null;

            conflict.value = { etag: typeof etag === 'string' ? etag : null };
            void nextTick(() => conflictPrimary.value?.focus());
        } else {
            saveError.value = errorMessage(key);
        }

        return false;
    } finally {
        saving.value = false;
    }
}

// ── Leaving and discarding ─────────────────────────────────────────────────
/** Confirmation dialogs drawn by this viewer. */
const prompt = ref<'leave' | 'discard' | null>(null);
let promptResolve: ((value: boolean) => void) | null = null;
const promptPrimary = ref<HTMLButtonElement | null>(null);
const conflictPrimary = ref<HTMLButtonElement | null>(null);

function ask(kind: 'leave' | 'discard'): Promise<boolean> {
    promptResolve?.(false);

    return new Promise((resolve) => {
        promptResolve = resolve;
        prompt.value = kind;
        void nextTick(() => promptPrimary.value?.focus());
    });
}

function answer(value: boolean) {
    const resolve = promptResolve;

    promptResolve = null;
    prompt.value = null;
    resolve?.(value);
}

/** Leave prompt: Save, then go when it worked. */
async function saveAndLeave() {
    const resolve = promptResolve;

    promptResolve = null;
    prompt.value = null;
    resolve?.(await save());
}

/** The close guard: asked before the preview closes or changes file. */
function guard(): Promise<boolean> {
    return dirty.value ? ask('leave') : Promise.resolve(true);
}

const setCloseGuard = useCloseGuard();

watch(dirty, (value) => setCloseGuard(value ? guard : null));

/** Back to the last saved text, read-only. */
async function discard() {
    if (dirty.value && !(await ask('discard'))) {
        return;
    }

    editing.value = false;
    dirty.value = false;
    saveError.value = null;
    sessionExpired.value = false;
    editorReady.value = false;
    generation.value++;
}

/** Stop editing without changes. */
function done() {
    if (dirty.value) {
        void discard();

        return;
    }

    editing.value = false;
    saveError.value = null;
}

// Conflict dialog
async function overwrite() {
    const etag = conflict.value?.etag ?? '*';

    conflict.value = null;
    await save(etag);
}

async function reloadFromServer() {
    conflict.value = null;
    dirty.value = false;
    saveError.value = null;

    const keepEditing = editing.value;

    if ((await load(true)) && keepEditing && canEdit.value) {
        editing.value = true;
    }
}

/** The current text as a file on the device (session expired, conflict). */
function downloadChanges() {
    const snapshot = editor.value?.snapshot();

    if (!snapshot) {
        return;
    }

    const url = URL.createObjectURL(
        new Blob([encode(snapshot.text)], { type: 'application/octet-stream' }),
    );
    const link = document.createElement('a');

    link.href = url;
    link.download = props.name;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 30_000);
}

// Inertia visits to another page and closing the tab, while dirty.
const removeBeforeVisit = router.on('before', (event) => {
    if (!dirty.value) {
        return;
    }

    const visit = event.detail.visit;

    if (
        visit.prefetch ||
        visit.method !== 'get' ||
        visit.only.length > 0 ||
        visit.except.length > 0
    ) {
        return;
    }

    if (
        visit.url.pathname === window.location.pathname &&
        visit.preserveState === true
    ) {
        return;
    }

    if (!window.confirm(t('editor.leaveConfirm'))) {
        return false;
    }
});

function onBeforeUnload(event: BeforeUnloadEvent) {
    if (dirty.value) {
        event.preventDefault();
        // Older browsers need a value to show their dialog.
        event.returnValue = '';
    }
}

function onKeydown(event: KeyboardEvent) {
    if (
        !editing.value ||
        event.defaultPrevented ||
        event.altKey ||
        !(event.ctrlKey || event.metaKey) ||
        event.key.toLowerCase() !== 's'
    ) {
        return;
    }

    event.preventDefault();
    void save();
}

onMounted(() => {
    window.addEventListener('beforeunload', onBeforeUnload);
    document.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    controller?.abort();
    controller = null;
    removeBeforeVisit();
    window.removeEventListener('beforeunload', onBeforeUnload);
    document.removeEventListener('keydown', onKeydown);
    window.clearTimeout(savedTimer);
    window.clearTimeout(previewTimer);
    promptResolve?.(false);
    promptResolve = null;
    setCloseGuard(null);
});

// Loaded once everything above exists; again when the file changes.
watch(
    () => props.src,
    () => void load(),
    { immediate: true },
);

const statusText = computed(() => {
    if (saving.value) {
        return t('editor.saving');
    }

    if (dirty.value) {
        return t('editor.unsavedChanges');
    }

    if (justSaved.value) {
        return t('editor.saved');
    }

    return '';
});

const btn =
    'flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-2.5 text-[13px] font-medium transition-colors disabled:pointer-events-none disabled:opacity-40';
const btnGhost = `${btn} text-on-surface-variant hover:bg-surface-container hover:text-on-surface`;
const btnOutline = `${btn} border border-outline-variant text-on-surface hover:bg-surface-container`;
const btnPrimary = `${btn} bg-primary text-on-primary shadow-sm hover:opacity-90`;

function mdToggle(active: boolean): string {
    return `flex h-7 items-center gap-1.5 rounded-md px-2.5 text-[12.5px] font-medium transition-colors ${
        active
            ? 'bg-secondary-container text-on-secondary-container'
            : 'text-on-surface-variant hover:bg-surface-container hover:text-on-surface'
    }`;
}
</script>

<template>
    <div
        class="relative flex h-full min-h-0 flex-col bg-surface-container-lowest"
        data-viewer="text"
        :data-state="state"
        :data-editing="editing ? 'true' : 'false'"
        :data-dirty="dirty ? 'true' : 'false'"
    >
        <div
            v-if="state === 'loading'"
            class="flex h-full items-center justify-center"
            role="status"
            :aria-label="t('common.loading')"
        >
            <Icon
                name="progress_activity"
                :size="40"
                class="animate-spin text-primary"
            />
        </div>

        <div
            v-else-if="state === 'binary'"
            class="flex h-full flex-col items-center justify-center gap-3 p-8 text-center"
            data-text-notice="binary"
        >
            <Icon
                name="data_object"
                :size="40"
                class="text-on-surface-variant"
            />
            <p class="text-[15px] font-semibold text-on-surface">
                {{ t('editor.binaryTitle') }}
            </p>
            <p class="max-w-md text-[13px] text-on-surface-variant">
                {{ t('editor.binaryHint') }}
            </p>
        </div>

        <template v-else-if="state === 'ready' && loaded">
            <!-- Toolbar: stays in view on a phone (Save included). -->
            <div
                class="flex shrink-0 flex-wrap items-center gap-1.5 border-b border-outline-variant bg-surface px-2 py-1.5 sm:px-3"
                data-editor-toolbar
            >
                <div
                    v-if="markdown && !splitView"
                    class="flex shrink-0 rounded-lg border border-outline-variant p-0.5"
                    role="group"
                    :aria-label="t('viewer.markdownView')"
                    data-markdown-toggle
                >
                    <button
                        type="button"
                        :class="mdToggle(mdMode === 'preview')"
                        :aria-pressed="mdMode === 'preview'"
                        data-action="markdown-preview"
                        @click="mdMode = 'preview'"
                    >
                        <Icon name="visibility" :size="16" />
                        {{ t('viewer.preview') }}
                    </button>
                    <button
                        type="button"
                        :class="mdToggle(mdMode === 'source')"
                        :aria-pressed="mdMode === 'source'"
                        data-action="markdown-source"
                        @click="mdMode = 'source'"
                    >
                        <Icon name="code" :size="16" />
                        {{ t('viewer.source') }}
                    </button>
                </div>
                <span
                    class="hidden px-1 text-[11px] font-medium tracking-wide text-on-surface-variant sm:inline"
                    data-text-format
                >
                    {{ encodingLabel }} · {{ lineEnding }}
                </span>
                <button
                    v-if="showEditor"
                    type="button"
                    :class="btnGhost"
                    :aria-pressed="wrap"
                    :title="t('editor.wrap')"
                    :aria-label="t('editor.wrap')"
                    data-action="toggle-wrap"
                    @click="toggleWrap"
                >
                    <Icon
                        name="wrap_text"
                        :size="18"
                        :class="wrap ? 'text-primary' : ''"
                    />
                </button>

                <div class="min-w-0 flex-1"></div>

                <span
                    v-if="editing && statusText"
                    class="flex min-w-0 items-center gap-1.5 truncate text-[12px] text-on-surface-variant"
                    role="status"
                    data-editor-status
                >
                    <span
                        v-if="dirty"
                        class="h-2 w-2 shrink-0 rounded-full bg-primary"
                        aria-hidden="true"
                        data-dirty-dot
                    ></span>
                    <Icon
                        v-else-if="justSaved && !saving"
                        name="check"
                        :size="15"
                        class="text-primary"
                    />
                    <span class="truncate">{{ statusText }}</span>
                </span>

                <template v-if="editing">
                    <button
                        type="button"
                        :class="btnGhost"
                        :disabled="saving"
                        data-action="discard"
                        @click="dirty ? discard() : done()"
                    >
                        <Icon :name="dirty ? 'undo' : 'done'" :size="17" />
                        <span class="max-sm:sr-only">{{
                            dirty ? t('editor.discard') : t('common.done')
                        }}</span>
                    </button>
                    <button
                        type="button"
                        :class="btnPrimary"
                        :disabled="saving || !dirty"
                        :title="t('editor.saveShortcut')"
                        data-action="save"
                        @click="save()"
                    >
                        <Icon
                            :name="saving ? 'progress_activity' : 'save'"
                            :size="17"
                            :class="saving ? 'animate-spin' : ''"
                        />
                        {{ t('common.save') }}
                    </button>
                </template>
                <button
                    v-else-if="canEdit"
                    type="button"
                    :class="btnOutline"
                    :disabled="!editorReady"
                    data-action="edit"
                    @click="startEdit"
                >
                    <Icon name="edit" :size="17" />
                    {{ t('editor.edit') }}
                </button>
            </div>

            <!-- Notices -->
            <div
                v-if="loaded.legacy"
                class="flex shrink-0 items-start gap-2 border-b border-outline-variant bg-secondary-container px-3 py-2 text-[12.5px] text-on-surface"
                role="note"
                data-text-notice="legacy-encoding"
            >
                <Icon
                    name="info"
                    :size="17"
                    class="mt-px shrink-0 text-primary"
                />
                <span>{{ t('editor.legacyEncoding') }}</span>
            </div>
            <div
                v-if="editorFailed"
                class="flex shrink-0 items-start gap-2 border-b border-outline-variant bg-surface-container px-3 py-2 text-[12.5px] text-on-surface"
                role="note"
                data-text-notice="editor-unavailable"
            >
                <Icon name="info" :size="17" class="mt-px shrink-0" />
                <span>{{ t('editor.editorUnavailable') }}</span>
            </div>
            <div
                v-if="sessionExpired"
                class="flex shrink-0 flex-wrap items-center gap-2 border-b border-outline-variant bg-error-container px-3 py-2 text-[12.5px] text-on-error-container"
                role="alert"
                data-text-notice="session-expired"
            >
                <Icon name="lock_clock" :size="17" class="shrink-0" />
                <span class="min-w-0 flex-1">{{
                    t('editor.sessionExpired')
                }}</span>
                <button
                    type="button"
                    class="rounded-lg border border-current/30 px-2.5 py-1 text-[12.5px] font-medium hover:bg-on-surface/8"
                    data-action="download-changes"
                    @click="downloadChanges"
                >
                    {{ t('editor.downloadChanges') }}
                </button>
            </div>
            <div
                v-if="saveError"
                class="flex shrink-0 items-start gap-2 border-b border-outline-variant bg-error-container px-3 py-2 text-[12.5px] text-on-error-container"
                role="alert"
                data-text-notice="save-error"
            >
                <Icon name="error" :size="17" class="mt-px shrink-0" />
                <span class="min-w-0 flex-1">{{ saveError }}</span>
                <button
                    type="button"
                    class="shrink-0 rounded-lg px-1.5 py-0.5 hover:bg-on-surface/8"
                    :aria-label="t('common.close')"
                    @click="saveError = null"
                >
                    <Icon name="close" :size="15" />
                </button>
            </div>

            <!-- Content: the editor (always mounted) and, for markdown, the
                 rendered preview beside it or instead of it. -->
            <div class="flex min-h-0 flex-1">
                <div
                    v-show="showEditor"
                    class="relative min-h-0 min-w-0 flex-1"
                    :class="splitView ? 'border-r border-outline-variant' : ''"
                    data-text-pane="source"
                >
                    <pre
                        v-if="editorFailed"
                        class="h-full overflow-auto p-6 font-mono text-[13px] leading-relaxed [tab-size:4] text-on-surface"
                        >{{ loaded.text }}</pre
                    >
                    <template v-else>
                        <CodeEditor
                            :key="generation"
                            ref="editor"
                            :doc="loaded.text"
                            :filename="name"
                            :read-only="!editing"
                            :wrap="wrap"
                            :line-separator="loaded.separator"
                            :placeholder="t('viewer.emptyFile')"
                            :label="name"
                            class="absolute inset-0"
                            @ready="onEditorReady"
                            @failed="onEditorFailed"
                            @dirty="onDirty"
                            @save="save()"
                            @change="onEditorChange"
                        />
                        <div
                            v-if="!editorReady"
                            class="absolute inset-0 flex items-center justify-center bg-surface-container-lowest"
                            role="status"
                            :aria-label="t('common.loading')"
                        >
                            <Icon
                                name="progress_activity"
                                :size="36"
                                class="animate-spin text-primary"
                            />
                        </div>
                    </template>
                </div>
                <div
                    v-if="markdown && previewMounted"
                    v-show="showPreview"
                    class="min-h-0 min-w-0 flex-1 overflow-auto bg-surface-container-lowest"
                    data-text-pane="preview"
                >
                    <MarkdownPreview :source="previewSource" />
                </div>
            </div>
        </template>

        <!-- Unsaved changes: leave or discard -->
        <div
            v-if="prompt"
            class="fixed inset-0 z-260 flex items-center justify-center bg-scrim-modal p-4"
            data-editor-dialog="unsaved"
            @keydown.esc.stop.prevent="answer(false)"
            @click.self="answer(false)"
        >
            <div
                class="w-full max-w-md rounded-2xl border border-outline-variant bg-surface-container-lowest p-5 shadow-2xl"
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="editor-prompt-title"
            >
                <p
                    id="editor-prompt-title"
                    class="text-[16px] font-semibold text-on-surface"
                >
                    {{ t('editor.unsavedTitle') }}
                </p>
                <p class="mt-1.5 text-[13.5px] text-on-surface-variant">
                    {{
                        prompt === 'leave'
                            ? t('editor.leaveBody', { name })
                            : t('editor.discardBody')
                    }}
                </p>
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button
                        type="button"
                        :class="btnGhost"
                        data-action="keep-editing"
                        @click="answer(false)"
                    >
                        {{ t('editor.keepEditing') }}
                    </button>
                    <button
                        type="button"
                        :class="`${btnOutline} text-error`"
                        data-action="discard-changes"
                        @click="answer(true)"
                    >
                        {{ t('editor.discard') }}
                    </button>
                    <button
                        v-if="prompt === 'leave'"
                        ref="promptPrimary"
                        type="button"
                        :class="btnPrimary"
                        data-action="save-and-close"
                        @click="saveAndLeave"
                    >
                        {{ t('editor.saveAndClose') }}
                    </button>
                    <button
                        v-else
                        ref="promptPrimary"
                        type="button"
                        :class="btnPrimary"
                        data-action="keep-editing-primary"
                        @click="answer(false)"
                    >
                        {{ t('editor.keepEditing') }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Conflict: the file changed elsewhere -->
        <div
            v-if="conflict"
            class="fixed inset-0 z-260 flex items-center justify-center bg-scrim-modal p-4"
            data-editor-dialog="conflict"
            @keydown.esc.stop.prevent="conflict = null"
            @click.self="conflict = null"
        >
            <div
                class="w-full max-w-md rounded-2xl border border-outline-variant bg-surface-container-lowest p-5 shadow-2xl"
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="editor-conflict-title"
            >
                <div class="flex items-start gap-3">
                    <Icon
                        name="sync_problem"
                        :size="24"
                        class="mt-0.5 shrink-0 text-error"
                    />
                    <div class="min-w-0">
                        <p
                            id="editor-conflict-title"
                            class="text-[16px] font-semibold text-on-surface"
                        >
                            {{ t('editor.conflictTitle') }}
                        </p>
                        <p class="mt-1.5 text-[13.5px] text-on-surface-variant">
                            {{ t('editor.conflictBody') }}
                        </p>
                        <ul
                            class="mt-3 space-y-1 text-[12.5px] text-on-surface-variant"
                        >
                            <li>
                                <strong class="text-on-surface">{{
                                    t('editor.overwrite')
                                }}</strong>
                                - {{ t('editor.overwriteHint') }}
                            </li>
                            <li>
                                <strong class="text-on-surface">{{
                                    t('editor.reload')
                                }}</strong>
                                - {{ t('editor.reloadHint') }}
                            </li>
                        </ul>
                        <button
                            type="button"
                            class="mt-3 flex items-center gap-1.5 text-[12.5px] font-medium text-primary hover:underline"
                            data-action="download-changes"
                            @click="downloadChanges"
                        >
                            <Icon name="download" :size="15" />
                            {{ t('editor.downloadChanges') }}
                        </button>
                    </div>
                </div>
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button
                        type="button"
                        :class="btnGhost"
                        data-action="conflict-cancel"
                        @click="conflict = null"
                    >
                        {{ t('common.cancel') }}
                    </button>
                    <button
                        type="button"
                        :class="btnOutline"
                        data-action="conflict-reload"
                        @click="reloadFromServer"
                    >
                        {{ t('editor.reload') }}
                    </button>
                    <button
                        ref="conflictPrimary"
                        type="button"
                        :class="btnPrimary"
                        data-action="conflict-overwrite"
                        @click="overwrite"
                    >
                        {{ t('editor.overwrite') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
