<script setup lang="ts">
import { computed } from 'vue';
import { useFileUi } from '@/composables/useFileUi';
import { overlayComponent } from '@/files/registry';

/**
 * Renders the open overlays of the files page (see useFileUi), bottom to
 * top. Each one is a file under resources/js/files/overlays that receives
 * `payload` and emits `close`; its root must be a single element, which is
 * what the enter / leave transition animates.
 */
const ui = useFileUi();

const layers = computed(() =>
    ui.overlays.value.flatMap((entry) => {
        const component = overlayComponent(entry.name);

        return component ? [{ entry, component }] : [];
    }),
);
</script>

<template>
    <Teleport to="body">
        <TransitionGroup name="preview">
            <component
                :is="layer.component"
                v-for="layer in layers"
                :key="layer.entry.uid"
                :payload="layer.entry.payload"
                @close="ui.close()"
            />
        </TransitionGroup>
    </Teleport>
</template>
