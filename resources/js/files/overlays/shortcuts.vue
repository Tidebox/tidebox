<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { isApplePlatform } from '@/composables/useFileKeyboard';

/**
 * ui.open('shortcuts'): the keyboard shortcuts of the files page and of the
 * preview. Opened with "?" (see useFileKeyboard) or the keyboard button of
 * the toolbar; Escape, "?" again, the close button or a click outside
 * closes it.
 */
defineProps<{
    payload: Record<string, unknown>;
}>();

const emit = defineEmits<{
    close: [];
}>();

const { t } = useI18n();

const dialog = ref<HTMLElement | null>(null);

const apple = isApplePlatform();

/**
 * One way to press a shortcut: the keys pressed together. Each entry is a
 * vue-i18n key under shortcuts.keys or a literal glyph.
 */
type Combo = string[];

interface Row {
    /** Alternatives, drawn with "or" between them. */
    combos: Combo[];
    labelKey: string;
}

interface Group {
    titleKey: string;
    rows: Row[];
}

const command = apple ? '⌘' : 'shortcuts.keys.ctrl';

const groups = computed<Group[]>(() => [
    {
        titleKey: 'shortcuts.groups.move',
        rows: [
            { combos: [['↑'], ['↓']], labelKey: 'shortcuts.items.upDown' },
            {
                combos: [['←'], ['→']],
                labelKey: 'shortcuts.items.leftRight',
            },
            {
                combos: [['shortcuts.keys.home'], ['shortcuts.keys.end']],
                labelKey: 'shortcuts.items.homeEnd',
            },
        ],
    },
    {
        titleKey: 'shortcuts.groups.select',
        rows: [
            {
                combos: [['shortcuts.keys.space']],
                labelKey: 'shortcuts.items.toggle',
            },
            {
                combos: [
                    ['shortcuts.keys.shift', '↑'],
                    ['shortcuts.keys.shift', '↓'],
                ],
                labelKey: 'shortcuts.items.extend',
            },
            { combos: [[command, 'A']], labelKey: 'shortcuts.items.selectAll' },
            {
                combos: [['shortcuts.keys.esc']],
                labelKey: 'shortcuts.items.clear',
            },
        ],
    },
    {
        titleKey: 'shortcuts.groups.act',
        rows: [
            {
                combos: [['shortcuts.keys.enter']],
                labelKey: 'shortcuts.items.open',
            },
            { combos: [['F2']], labelKey: 'shortcuts.items.rename' },
            {
                combos: apple
                    ? [['⌘', '⌫'], ['shortcuts.keys.delete']]
                    : [['shortcuts.keys.delete']],
                labelKey: 'shortcuts.items.trash',
            },
        ],
    },
    {
        titleKey: 'shortcuts.groups.preview',
        rows: [
            {
                combos: [['←'], ['→']],
                labelKey: 'shortcuts.items.previewNav',
            },
            {
                combos: [[command, 'S']],
                labelKey: 'shortcuts.items.save',
            },
            {
                combos: [['shortcuts.keys.esc']],
                labelKey: 'shortcuts.items.previewClose',
            },
        ],
    },
    {
        titleKey: 'shortcuts.groups.everywhere',
        rows: [
            { combos: [['/']], labelKey: 'shortcuts.items.search' },
            { combos: [['?']], labelKey: 'shortcuts.items.help' },
        ],
    },
]);

function keyLabel(key: string): string {
    return key.startsWith('shortcuts.') ? t(key) : key;
}

onMounted(() => {
    // Keys reach the dialog, not a control behind it.
    dialog.value?.focus({ preventScroll: true });
});
</script>

<template>
    <div
        class="fixed inset-0 z-210 flex items-center justify-center bg-scrim-modal p-3 backdrop-blur-sm sm:p-4"
        data-overlay="shortcuts"
        @click.self="emit('close')"
    >
        <div
            ref="dialog"
            class="flex max-h-full w-full max-w-2xl flex-col overflow-hidden rounded-2xl border border-outline-variant bg-surface-container-lowest shadow-2xl outline-none"
            role="dialog"
            aria-modal="true"
            aria-labelledby="shortcuts-title"
            tabindex="-1"
        >
            <!-- Header -->
            <div
                class="flex shrink-0 items-center gap-3 border-b border-outline-variant px-4 py-3.5 sm:px-5"
            >
                <Icon
                    name="keyboard"
                    :size="22"
                    class="shrink-0 text-primary"
                />
                <div class="min-w-0 flex-1">
                    <h2
                        id="shortcuts-title"
                        class="text-[15px] font-semibold text-on-surface"
                    >
                        {{ t('shortcuts.title') }}
                    </h2>
                    <p class="text-[12px] text-on-surface-variant">
                        {{ t('shortcuts.hint') }}
                    </p>
                </div>
                <button
                    type="button"
                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl text-on-surface-variant transition-colors hover:bg-surface-container-low hover:text-on-surface"
                    :title="t('shortcuts.close')"
                    :aria-label="t('shortcuts.close')"
                    data-action="close"
                    @click="emit('close')"
                >
                    <Icon name="close" :size="20" />
                </button>
            </div>

            <!-- Body: the groups in two columns from sm up -->
            <div
                class="grid min-h-0 flex-1 gap-x-8 gap-y-5 overflow-y-auto px-4 py-4 sm:grid-cols-2 sm:px-5"
            >
                <section
                    v-for="group in groups"
                    :key="group.titleKey"
                    :data-shortcut-group="group.titleKey.split('.').pop()"
                >
                    <h3
                        class="mb-2 text-[12px] font-semibold tracking-wide text-on-surface-variant uppercase"
                    >
                        {{ t(group.titleKey) }}
                    </h3>
                    <dl class="flex flex-col gap-1.5">
                        <div
                            v-for="row in group.rows"
                            :key="row.labelKey"
                            class="flex items-center justify-between gap-3"
                        >
                            <dt class="min-w-0 text-[13px] text-on-surface">
                                {{ t(row.labelKey) }}
                            </dt>
                            <dd
                                class="flex shrink-0 flex-wrap items-center justify-end gap-1"
                            >
                                <template
                                    v-for="(combo, c) in row.combos"
                                    :key="c"
                                >
                                    <span
                                        v-if="c > 0"
                                        class="px-0.5 text-[11px] text-on-surface-variant"
                                        >{{ t('shortcuts.or') }}</span
                                    >
                                    <span class="flex items-center gap-0.5">
                                        <template
                                            v-for="(key, k) in combo"
                                            :key="k"
                                        >
                                            <span
                                                v-if="k > 0"
                                                class="text-[11px] text-on-surface-variant"
                                                aria-hidden="true"
                                                >+</span
                                            >
                                            <kbd
                                                class="inline-flex min-w-6 items-center justify-center rounded-md border border-outline-variant bg-surface-container-low px-1.5 py-0.5 font-sans text-[12px] leading-5 font-medium text-on-surface shadow-[0_1px_0] shadow-outline-variant"
                                                >{{ keyLabel(key) }}</kbd
                                            >
                                        </template>
                                    </span>
                                </template>
                            </dd>
                        </div>
                    </dl>
                </section>
            </div>
        </div>
    </div>
</template>
