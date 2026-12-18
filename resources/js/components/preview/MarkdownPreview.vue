<script setup lang="ts">
import { onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import '../../../css/prose.css';

/**
 * Markdown rendered as a document. marked and DOMPurify come in their own
 * chunk (lib/richHtml), loaded the first time a preview is shown; the HTML
 * is sanitised there before it reaches v-html (see richHtml.ts for the
 * rules). The parent decides how often `source` changes (the editor
 * debounces it).
 */
const props = defineProps<{
    source: string;
}>();

const { t } = useI18n();

type Renderer = (source: string) => string;

const renderer = shallowRef<Renderer | null>(null);
const html = ref('');
const failed = ref(false);
let disposed = false;

function render() {
    if (!renderer.value) {
        return;
    }

    try {
        html.value = renderer.value(props.source);
        failed.value = false;
    } catch {
        failed.value = true;
    }
}

import('@/lib/richHtml')
    .then((module) => {
        if (!disposed) {
            renderer.value = module.renderMarkdown;
            render();
        }
    })
    .catch(() => {
        if (!disposed) {
            failed.value = true;
        }
    });

watch(() => props.source, render);

onBeforeUnmount(() => {
    disposed = true;
});
</script>

<template>
    <div class="min-h-full" data-viewer="markdown">
        <div
            v-if="failed"
            class="flex h-full min-h-40 flex-col items-center justify-center gap-2 p-8 text-center"
            data-markdown-state="error"
        >
            <Icon name="error" :size="32" class="text-on-surface-variant" />
            <p class="text-[13.5px] text-on-surface-variant">
                {{ t('viewer.markdownFailed') }}
            </p>
        </div>
        <div
            v-else-if="!renderer"
            class="flex h-full min-h-40 items-center justify-center"
            role="status"
            :aria-label="t('common.loading')"
            data-markdown-state="loading"
        >
            <Icon
                name="progress_activity"
                :size="32"
                class="animate-spin text-primary"
            />
        </div>
        <p
            v-else-if="source.trim() === ''"
            class="px-6 py-8 text-center text-[13.5px] text-on-surface-variant italic"
            data-markdown-state="empty"
        >
            {{ t('viewer.emptyFile') }}
        </p>
        <!-- eslint-disable vue/no-v-html -- sanitised by lib/richHtml -->
        <article
            v-else
            class="cs-prose mx-auto max-w-[52rem] px-5 py-6 sm:px-8 sm:py-8"
            data-markdown-state="ready"
            v-html="html"
        ></article>
        <!-- eslint-enable vue/no-v-html -->
    </div>
</template>
