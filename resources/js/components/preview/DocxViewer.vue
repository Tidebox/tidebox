<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { useFileBytes } from '@/composables/useFileBytes';
import { DOCX_MAX } from '@/lib/fileKinds';
import '../../../css/prose.css';

/**
 * Word documents (.docx only): converted in the browser by mammoth into
 * plain semantic HTML (headings, paragraphs, lists, tables, emphasis,
 * links, embedded images as data: URIs), sanitised like Markdown (see
 * lib/richHtml.ts) and shown as a page. Layout, fonts, colours, headers
 * and footers are not reproduced, which the viewer says.
 *
 * At most `maxBytes` (DOCX_MAX) are loaded; PreviewBody draws the
 * too-large and error states this viewer reports.
 */
defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        name: string;
        src: string;
        size?: number | null;
        maxBytes?: number;
    }>(),
    {
        size: null,
        maxBytes: DOCX_MAX,
    },
);

const emit = defineEmits<{
    'too-large': [];
    error: [];
}>();

const { t } = useI18n();

const { state, bytes } = useFileBytes(() => ({
    src: props.src,
    size: props.size,
    max: props.maxBytes,
}));

const converting = ref(false);
const html = ref<string | null>(null);
/** mammoth met content it could not convert (shapes, text boxes...). */
const lossy = ref(false);
let disposed = false;
let run = 0;

async function convert(data: Uint8Array) {
    const own = ++run;

    converting.value = true;

    try {
        const [mammothModule, { sanitizeHtml }] = await Promise.all([
            import('mammoth/mammoth.browser.min.js'),
            import('@/lib/richHtml'),
        ]);
        // A UMD bundle: the namespace or its default, by bundler.
        const mammoth =
            mammothModule.default ??
            (mammothModule as unknown as typeof mammothModule.default);
        // mammoth wants an ArrayBuffer of exactly the file.
        const buffer = data.buffer.slice(
            data.byteOffset,
            data.byteOffset + data.byteLength,
        ) as ArrayBuffer;
        const result = await mammoth.convertToHtml(
            { arrayBuffer: buffer },
            {
                convertImage: mammoth.images.dataUri,
                externalFileAccess: false,
            },
        );

        if (disposed || own !== run) {
            return;
        }

        html.value = sanitizeHtml(result.value);
        lossy.value = result.messages.some(
            (message) => message.type === 'warning',
        );
    } catch {
        if (!disposed && own === run) {
            emit('error');
        }
    } finally {
        if (own === run) {
            converting.value = false;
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
            void convert(bytes.value);
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    disposed = true;
});
</script>

<template>
    <div
        class="flex h-full min-h-0 flex-col bg-surface-container-low"
        data-viewer="docx"
        :data-state="html !== null ? 'ready' : state"
    >
        <div
            v-if="html === null"
            class="flex h-full flex-col items-center justify-center gap-3"
            role="status"
            :aria-label="t('common.loading')"
        >
            <Icon
                name="progress_activity"
                :size="40"
                class="animate-spin text-primary"
            />
            <p v-if="converting" class="text-[13px] text-on-surface-variant">
                {{ t('viewer.converting') }}
            </p>
        </div>

        <template v-else>
            <div
                class="flex shrink-0 items-start gap-2 border-b border-outline-variant bg-surface px-3 py-2 text-[12.5px] text-on-surface-variant"
                role="note"
                data-docx-notice
            >
                <Icon name="info" :size="16" class="mt-px shrink-0" />
                <span>{{
                    lossy ? t('viewer.docxLossy') : t('viewer.docxSimplified')
                }}</span>
            </div>
            <div class="min-h-0 flex-1 overflow-auto px-2 py-3 sm:px-6 sm:py-6">
                <p
                    v-if="html.trim() === ''"
                    class="py-10 text-center text-[13.5px] text-on-surface-variant italic"
                    data-docx-empty
                >
                    {{ t('viewer.emptyDocument') }}
                </p>
                <!-- eslint-disable vue/no-v-html -- sanitised by lib/richHtml -->
                <article
                    v-else
                    class="cs-prose mx-auto max-w-[52rem] rounded-xl border border-outline-variant bg-surface-container-lowest px-5 py-6 shadow-sm sm:px-12 sm:py-10"
                    :aria-label="name"
                    v-html="html"
                ></article>
                <!-- eslint-enable vue/no-v-html -->
            </div>
        </template>
    </div>
</template>
