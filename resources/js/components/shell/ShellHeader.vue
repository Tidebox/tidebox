<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import HeaderSearch from '@/components/shell/HeaderSearch.vue';
import LiveActivity from '@/components/shell/LiveActivity.vue';
import { Button } from '@/components/ui/button';

defineProps<{
    /** Whether the off-canvas sidebar is open (small screens). */
    sidebarOpen: boolean;
}>();

const emit = defineEmits<{ toggleSidebar: [] }>();

const { t } = useI18n();
</script>

<template>
    <!-- On the shell's frame, without a border: exactly 4rem tall (below the
         top safe-area inset of an installed app), which the files page's
         sticky details card counts on (pages/files/Index.vue). -->
    <header
        class="box-content flex h-16 shrink-0 items-center gap-3 px-4 pt-[env(safe-area-inset-top)] sm:px-6 lg:ps-4"
    >
        <!-- Menu toggle (below lg the sidebar is off-canvas) -->
        <Button
            variant="ghost"
            size="icon"
            class="-ml-2 lg:hidden"
            aria-controls="shell-sidebar"
            :aria-expanded="sidebarOpen"
            :aria-label="
                sidebarOpen ? t('shell.sidebar.close') : t('shell.sidebar.open')
            "
            :title="
                sidebarOpen ? t('shell.sidebar.close') : t('shell.sidebar.open')
            "
            data-shell="menu-toggle"
            @click="emit('toggleSidebar')"
        >
            <Icon name="menu" />
        </Button>

        <!-- Places itself: it decides at which widths it is visible. -->
        <HeaderSearch />

        <div class="ml-auto flex shrink-0 items-center gap-1">
            <!-- Uploads of the other devices; shows itself only then. -->
            <LiveActivity />
        </div>
    </header>
</template>
