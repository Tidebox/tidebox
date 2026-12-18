<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { nextTick, onUnmounted, ref, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import ShellHeader from '@/components/shell/ShellHeader.vue';
import ShellSidebar from '@/components/shell/ShellSidebar.vue';
import { Toaster } from '@/components/ui/sonner';
import UploadPanel from '@/components/UploadPanel.vue';
import { playPageEnter } from '@/lib/motion';
import { useFlashToasts } from '@/shell/flash';
import { useLiveRefresh } from '@/shell/liveRefresh';
import { rememberPage } from '@/shell/settingsReturn';

// The frame of every signed-in page. Its parts live in components/shell;
// sidebar entries come from resources/js/shell/nav/*.ts.
const { t } = useI18n();

// Off-canvas sidebar (below lg).
const sidebarOpen = ref(false);

// Target of the "skip to content" link (no hash in the URL: the address
// belongs to Inertia and to the overlay history of the pages).
const main = useTemplateRef<HTMLElement>('main');

// Messages flashed by the server become toasts in the <Toaster /> below.
useFlashToasts();

// What other devices change in the listing on screen appears by itself
// (the polling is started by the activity pill in the header).
useLiveRefresh();

// A move to another page (not a sort, a filter or a reload of the same one)
// lets the new content rise in gently.
let lastPath = window.location.pathname;
const stopNavigate = router.on('navigate', (event) => {
    const path = new URL(event.detail.page.url, window.location.origin)
        .pathname;

    // Where the settings modal goes back to when it is closed.
    rememberPage(event.detail.page.url);

    if (path === lastPath) {
        return;
    }

    lastPath = path;
    void nextTick(() => playPageEnter(main.value?.firstElementChild));
});

onUnmounted(stopNavigate);
</script>

<template>
    <a
        href="#shell-main"
        class="sr-only z-300 rounded-lg bg-primary px-4 py-2 text-[14px] font-medium text-on-primary focus:not-sr-only focus:fixed focus:top-3 focus:left-3"
        @click.prevent="main?.focus()"
    >
        {{ t('shell.skipToContent') }}
    </a>

    <!-- The shell fills the viewport exactly; only <main> scrolls. Both the
         shell and <main> are positioned (`relative`) on purpose: an
         absolutely positioned descendant without a positioned ancestor
         (every `sr-only` label, for one) takes the viewport as containing
         block, escapes the overflow clipping, and stretches the document
         by its static position down the page: the window then scrolled
         into empty background below the shell. -->
    <div
        class="relative flex h-dvh overflow-hidden bg-surface-container-lowest font-sans text-on-background antialiased"
    >
        <ShellSidebar v-model:open="sidebarOpen" />

        <div class="flex min-w-0 flex-1 flex-col overflow-hidden">
            <ShellHeader
                :sidebar-open="sidebarOpen"
                @toggle-sidebar="sidebarOpen = !sidebarOpen"
            />

            <!-- The page scrolls here, not in the window: `scroll-region`
                 makes Inertia reset it on navigation and restore it on
                 Back / Forward. -->
            <main
                id="shell-main"
                ref="main"
                scroll-region
                tabindex="-1"
                class="relative flex-1 overflow-y-auto outline-none"
            >
                <slot />
            </main>
        </div>
    </div>

    <!-- The upload queue lives above the pages: it survives navigation. -->
    <UploadPanel />

    <Toaster
        position="bottom-center"
        :container-aria-label="t('shell.toasts.label')"
    />
</template>
