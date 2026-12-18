<script setup lang="ts">
import { onMounted, onUnmounted } from 'vue';
import { useFileUi } from '@/composables/useFileUi';

/**
 * ui.open('details-sheet'): draws nothing. On a phone the details panel
 * (files/panels/details.vue) covers the whole screen; this entry gives it
 * a place in the overlay stack and in the browser history, so Back, the
 * Android back gesture and Escape close the sheet like any other layer.
 *
 * The panel opens this entry when it appears as a sheet and closes it
 * when the owner closes the panel. Here the other direction is handled:
 * when the entry goes away (Back, Escape), the panel closes; when browser
 * Forward brings the entry back, the panel opens again.
 */
defineProps<{
    payload: Record<string, unknown>;
}>();

defineEmits<{
    close: [];
}>();

const NAME = 'details-sheet';
const PANEL = 'details';

const ui = useFileUi();

onMounted(() => {
    if (ui.panel.value !== PANEL) {
        ui.openPanel(PANEL);
    }
});

onUnmounted(() => {
    // Unmounted because the whole page goes (another folder): the entry is
    // still in the stack and nothing must be touched.
    if (ui.overlays.value.some((entry) => entry.name === NAME)) {
        return;
    }

    if (ui.panel.value === PANEL) {
        ui.closePanel();
    }
});
</script>

<template>
    <div hidden data-details-sheet-marker></div>
</template>
