<script setup lang="ts">
import type { Compartment, Extension, Text } from '@codemirror/state';
import type { EditorView } from '@codemirror/view';
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import '../../../css/syntax.css';

/**
 * CodeMirror 6 around one text: highlighted by the language its file name
 * suggests, read-only or editable, with or without line wrapping.
 *
 * Nothing of CodeMirror is in the page bundle: the editor and each
 * language grammar are loaded with import() when the component mounts.
 * Until then (and if that fails, `failed`) the parent shows what it likes.
 *
 * The text round-trips byte for byte: the parent passes the line separator
 * the file uses, CodeMirror splits and joins with exactly that one (other
 * line breaks stay in the text as characters), and pasted or dropped text
 * is converted to it. `snapshot()` reads the content with
 * state.sliceDoc().
 *
 * Remount it (with a :key) to load another text.
 */
const props = withDefaults(
    defineProps<{
        doc: string;
        /** Picks the language (LanguageDescription.matchFilename). */
        filename: string;
        readOnly?: boolean;
        wrap?: boolean;
        /** "\n", "\r\n" or "\r". */
        lineSeparator?: string;
        /** Shown while the document is empty and editable. */
        placeholder?: string;
        /** Accessible name of the text area. */
        label?: string;
    }>(),
    {
        readOnly: true,
        wrap: false,
        lineSeparator: '\n',
        placeholder: '',
        label: '',
    },
);

const emit = defineEmits<{
    ready: [];
    failed: [];
    /** The text differs (or no longer differs) from the last saved one. */
    dirty: [dirty: boolean];
    /** Ctrl/Cmd+S inside the editor. */
    save: [];
    /** The text changed (typing, paste, undo); read it with snapshot(). */
    change: [];
}>();

interface EditorSnapshot {
    /** Opaque: hand it back to markSaved(). */
    doc: Text;
    text: string;
}

const host = ref<HTMLElement | null>(null);
const view = shallowRef<EditorView | null>(null);

let disposed = false;
let baseline: Text | null = null;
let dirty = false;
let readOnlyCompartment: Compartment | null = null;
let wrapCompartment: Compartment | null = null;
let readOnlyExtension: ((readOnly: boolean) => Extension) | null = null;
let wrapExtension: ((wrap: boolean) => Extension) | null = null;

function setDirty(value: boolean) {
    if (value !== dirty) {
        dirty = value;
        emit('dirty', value);
    }
}

onMounted(async () => {
    try {
        const [
            { basicSetup },
            { Compartment: CompartmentClass, EditorState, Prec },
            viewModule,
            { indentWithTab },
            languageModule,
            { languages },
            { tags },
        ] = await Promise.all([
            import('codemirror'),
            import('@codemirror/state'),
            import('@codemirror/view'),
            import('@codemirror/commands'),
            import('@codemirror/language'),
            import('@codemirror/language-data'),
            import('@lezer/highlight'),
        ]);

        if (disposed || !host.value) {
            return;
        }

        const { EditorView: View, keymap, placeholder } = viewModule;
        const { HighlightStyle, LanguageDescription, syntaxHighlighting } =
            languageModule;
        const separator = props.lineSeparator || '\n';

        readOnlyCompartment = new CompartmentClass();
        wrapCompartment = new CompartmentClass();
        const languageCompartment = new CompartmentClass();

        readOnlyExtension = (readOnly) => [
            EditorState.readOnly.of(readOnly),
            View.editable.of(!readOnly),
        ];
        wrapExtension = (wrap) => (wrap ? View.lineWrapping : []);

        const v = (name: string) => `var(--cs-syntax-${name})`;
        const highlight = HighlightStyle.define([
            {
                tag: [tags.keyword, tags.modifier, tags.operatorKeyword],
                color: v('keyword'),
            },
            {
                tag: [tags.controlKeyword, tags.moduleKeyword],
                color: v('control'),
            },
            {
                tag: [tags.string, tags.special(tags.string), tags.character],
                color: v('string'),
            },
            {
                tag: [tags.number, tags.integer, tags.float],
                color: v('number'),
            },
            {
                tag: [
                    tags.bool,
                    tags.null,
                    tags.atom,
                    tags.self,
                    tags.constant(tags.variableName),
                    tags.standard(tags.variableName),
                ],
                color: v('constant'),
            },
            {
                tag: [
                    tags.comment,
                    tags.lineComment,
                    tags.blockComment,
                    tags.docComment,
                ],
                color: v('comment'),
                fontStyle: 'italic',
            },
            {
                tag: [
                    tags.function(tags.variableName),
                    tags.function(tags.propertyName),
                    tags.macroName,
                ],
                color: v('function'),
            },
            { tag: tags.variableName, color: v('variable') },
            {
                tag: [
                    tags.definition(tags.variableName),
                    tags.definition(tags.propertyName),
                    tags.labelName,
                ],
                color: v('definition'),
            },
            {
                tag: [tags.typeName, tags.className, tags.namespace],
                color: v('type'),
            },
            { tag: tags.propertyName, color: v('property') },
            { tag: [tags.operator], color: v('operator') },
            {
                tag: [
                    tags.punctuation,
                    tags.separator,
                    tags.bracket,
                    tags.angleBracket,
                ],
                color: v('punctuation'),
            },
            { tag: tags.tagName, color: v('tag') },
            { tag: tags.attributeName, color: v('attribute') },
            { tag: tags.attributeValue, color: v('string') },
            {
                tag: tags.heading,
                color: v('heading'),
                fontWeight: '700',
            },
            { tag: [tags.link, tags.url], color: v('link') },
            { tag: tags.link, textDecoration: 'underline' },
            {
                tag: [
                    tags.meta,
                    tags.documentMeta,
                    tags.annotation,
                    tags.processingInstruction,
                ],
                color: v('meta'),
            },
            { tag: [tags.regexp, tags.escape], color: v('regexp') },
            { tag: tags.invalid, color: v('invalid') },
            { tag: tags.inserted, color: v('inserted') },
            { tag: tags.deleted, color: v('deleted') },
            { tag: tags.emphasis, fontStyle: 'italic' },
            { tag: tags.strong, fontWeight: '700' },
            { tag: tags.strikethrough, textDecoration: 'line-through' },
            { tag: [tags.quote, tags.monospace], color: v('constant') },
        ]);

        // Colours of the app (light and dark through its CSS variables).
        const theme = View.theme({
            '&': {
                height: '100%',
                color: 'var(--color-on-surface)',
                backgroundColor: 'var(--color-surface-container-lowest)',
                fontSize: '13px',
            },
            '&.cm-focused': { outline: 'none' },
            '.cm-scroller': {
                fontFamily:
                    'ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace',
                lineHeight: '1.6',
            },
            '.cm-content': {
                caretColor: 'var(--color-primary)',
                padding: '12px 0',
            },
            '.cm-line': { padding: '0 16px 0 8px' },
            '.cm-cursor, .cm-dropCursor': {
                borderLeftColor: 'var(--color-primary)',
                borderLeftWidth: '2px',
            },
            '&.cm-focused > .cm-scroller > .cm-selectionLayer .cm-selectionBackground, .cm-selectionBackground, .cm-content ::selection':
                { backgroundColor: v('selection') },
            '.cm-activeLine': { backgroundColor: v('active-line') },
            '.cm-gutters': {
                backgroundColor: 'var(--color-surface-container-low)',
                color: 'var(--color-on-surface-variant)',
                borderRight: '1px solid var(--color-outline-variant)',
            },
            '.cm-activeLineGutter': {
                backgroundColor: 'var(--color-surface-container)',
                color: 'var(--color-on-surface)',
            },
            '.cm-selectionMatch, .cm-searchMatch': {
                backgroundColor: v('match'),
            },
            '.cm-searchMatch.cm-searchMatch-selected': {
                backgroundColor: v('selection'),
                outline: `1px solid ${v('match')}`,
            },
            '.cm-matchingBracket, .cm-nonmatchingBracket': {
                backgroundColor: v('match'),
                outline: 'none',
            },
            '.cm-foldPlaceholder': {
                backgroundColor: 'var(--color-surface-container-high)',
                border: '1px solid var(--color-outline-variant)',
                color: 'var(--color-on-surface-variant)',
            },
            '.cm-panels': {
                backgroundColor: 'var(--color-surface-container-low)',
                color: 'var(--color-on-surface)',
            },
            '.cm-panels.cm-panels-top': {
                borderBottom: '1px solid var(--color-outline-variant)',
            },
            '.cm-panels.cm-panels-bottom': {
                borderTop: '1px solid var(--color-outline-variant)',
            },
            '.cm-panel input, .cm-panel button': {
                color: 'var(--color-on-surface)',
            },
            '.cm-textfield': {
                backgroundColor: 'var(--color-surface-container-lowest)',
                border: '1px solid var(--color-outline-variant)',
                borderRadius: '6px',
            },
            '.cm-button': {
                backgroundImage: 'none',
                backgroundColor: 'var(--color-surface-container)',
                border: '1px solid var(--color-outline-variant)',
                borderRadius: '6px',
            },
            '.cm-tooltip': {
                backgroundColor: 'var(--color-surface-container-lowest)',
                color: 'var(--color-on-surface)',
                border: '1px solid var(--color-outline-variant)',
                borderRadius: '8px',
            },
            '.cm-tooltip-autocomplete ul li[aria-selected]': {
                backgroundColor: 'var(--color-secondary-container)',
                color: 'var(--color-on-surface)',
            },
            '.cm-placeholder': {
                color: 'var(--color-on-surface-variant)',
                fontStyle: 'italic',
            },
            '.cm-specialChar': { color: v('invalid') },
        });

        const state = EditorState.create({
            doc: props.doc,
            extensions: [
                // Before the document is split: only this separator.
                EditorState.lineSeparator.of(separator),
                basicSetup,
                Prec.highest(
                    keymap.of([
                        {
                            key: 'Mod-s',
                            preventDefault: true,
                            run: () => {
                                emit('save');

                                return true;
                            },
                        },
                    ]),
                ),
                keymap.of([indentWithTab]),
                // Pasted and dropped text follows the file's line endings.
                View.clipboardInputFilter.of((text) =>
                    text.replace(/\r\n?|\n/g, separator),
                ),
                theme,
                syntaxHighlighting(highlight),
                readOnlyCompartment.of(readOnlyExtension(props.readOnly)),
                wrapCompartment.of(wrapExtension(props.wrap)),
                languageCompartment.of([]),
                props.placeholder ? placeholder(props.placeholder) : [],
                View.contentAttributes.of(
                    props.label ? { 'aria-label': props.label } : {},
                ),
                View.updateListener.of((update) => {
                    if (update.docChanged && baseline) {
                        setDirty(!update.state.doc.eq(baseline));
                    }

                    if (update.docChanged) {
                        emit('change');
                    }
                }),
            ],
        });

        baseline = state.doc;
        view.value = new View({ state, parent: host.value });
        emit('ready');

        // The grammar comes in its own chunk; the text is usable meanwhile.
        const description = LanguageDescription.matchFilename(
            languages,
            props.filename,
        );

        if (description) {
            try {
                const support = await description.load();

                if (!disposed && view.value) {
                    view.value.dispatch({
                        effects: languageCompartment.reconfigure(support),
                    });
                }
            } catch {
                // No highlighting (offline, say): still a working editor.
            }
        }
    } catch {
        if (!disposed) {
            emit('failed');
        }
    }
});

watch(
    () => props.readOnly,
    (readOnly) => {
        if (view.value && readOnlyCompartment && readOnlyExtension) {
            view.value.dispatch({
                effects: readOnlyCompartment.reconfigure(
                    readOnlyExtension(readOnly),
                ),
            });
        }
    },
);

watch(
    () => props.wrap,
    (wrap) => {
        if (view.value && wrapCompartment && wrapExtension) {
            view.value.dispatch({
                effects: wrapCompartment.reconfigure(wrapExtension(wrap)),
            });
        }
    },
);

onBeforeUnmount(() => {
    disposed = true;
    view.value?.destroy();
    view.value = null;
});

/** The current content, joined with the file's line separator. */
function snapshot(): EditorSnapshot | null {
    const current = view.value;

    if (!current) {
        return null;
    }

    return { doc: current.state.doc, text: current.state.sliceDoc() };
}

/** `doc` (from snapshot()) is what the file holds now. */
function markSaved(doc: Text) {
    baseline = doc;
    setDirty(view.value ? !view.value.state.doc.eq(doc) : false);
}

function focus() {
    view.value?.focus();
}

defineExpose({ snapshot, markSaved, focus });
</script>

<template>
    <div ref="host" class="h-full min-h-0" data-code-editor></div>
</template>
