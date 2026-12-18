<script setup lang="ts">
import { computed } from 'vue';
import { useFileContext } from '@/components/files/context';
import { TOOLBAR_ORDER, toolbarExtensions } from '@/files/registry';

/**
 * The row above the listing: what adds content ("+ New") on the left, how
 * the listing is shown (View menu, details) on the right. Every control is
 * an extension file in files/toolbar, sorted by its order (registry.ts).
 */
const files = useFileContext();

const extensions = computed(() => toolbarExtensions(files.view.value));
const start = computed(() =>
    extensions.value.filter((entry) => entry.order < TOOLBAR_ORDER.split),
);
const end = computed(() =>
    extensions.value.filter((entry) => entry.order >= TOOLBAR_ORDER.split),
);
</script>

<template>
    <div class="flex flex-wrap items-center gap-2" data-files-toolbar>
        <div
            v-if="start.length"
            class="flex items-center gap-2"
            data-toolbar-start
        >
            <component
                :is="entry.component"
                v-for="entry in start"
                :key="entry.name"
            />
        </div>

        <div class="ms-auto flex items-center gap-1" data-toolbar-end>
            <component
                :is="entry.component"
                v-for="entry in end"
                :key="entry.name"
            />
        </div>
    </div>
</template>
