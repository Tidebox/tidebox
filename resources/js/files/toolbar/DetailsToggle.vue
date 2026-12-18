<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

// After the grid / list switch (800), with the shortcuts at the end of the
// toolbar. In every listing: the panel also describes starred items and
// search hits.
export const meta: ExtensionMeta = {
    order: 900,
};
</script>

<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    WIDE_QUERY,
    detailsPanelRemembered,
} from '@/composables/useFileDetails';
import { useFileUi } from '@/composables/useFileUi';

/**
 * Shows or hides the details side panel (files/panels/details.vue). The
 * files page is mounted again in every folder and starts without a panel:
 * on a wide screen this button reopens it when it was open in the folder
 * the owner came from.
 */
const PANEL = 'details';

const { t } = useI18n();
const ui = useFileUi();

const open = computed(() => ui.panel.value === PANEL);
const label = computed(() =>
    open.value ? t('details.hide') : t('details.show'),
);

onMounted(() => {
    const wide =
        typeof window.matchMedia === 'function' &&
        window.matchMedia(WIDE_QUERY).matches;

    if (wide && ui.panel.value === null && detailsPanelRemembered()) {
        ui.openPanel(PANEL);
    }
});
</script>

<template>
    <Button
        variant="ghost"
        size="icon"
        :class="
            open ? 'bg-secondary-container text-on-secondary-container' : ''
        "
        :title="label"
        :aria-label="label"
        :aria-pressed="open"
        data-action="toggle-details"
        @click="ui.togglePanel(PANEL)"
    >
        <Icon name="info" :fill="open" :size="20" />
    </Button>
</template>
