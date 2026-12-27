<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { index as backups } from '@/actions/App/Http/Controllers/Settings/BackupsController';
import { index as email } from '@/actions/App/Http/Controllers/Settings/EmailController';
import { index as imports } from '@/actions/App/Http/Controllers/Settings/ImportsController';
import { index as intelligence } from '@/actions/App/Http/Controllers/Settings/IntelligenceController';
import { index as storage } from '@/actions/App/Http/Controllers/Settings/StorageController';
import { index as users } from '@/actions/App/Http/Controllers/Settings/UsersController';
import Icon from '@/components/Icon.vue';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAppearance } from '@/composables/useAppearance';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { formatBytes } from '@/composables/useFormat';
import { toUrl } from '@/lib/utils';
import { index as connections } from '@/routes/app-passwords';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { settingsReturnUrl } from '@/shell/settingsReturn';
import type { SharedStorage } from '@/types/shared';

/**
 * The frame of every settings page: a large modal over the app (full
 * screen on a phone). A card of entries on the left (on a phone, a row of
 * chips above the page), each with its icon and a live summary (who you
 * are, whether 2FA is on, the space used, whether the backup is late, the
 * theme), and the page on the right, scrolling on its own. The layout is
 * persistent, so moving between settings pages keeps the modal open;
 * closing it (Escape, the X, the scrim) goes back to the page it was
 * opened from (shell/settingsReturn).
 */
const { t } = useI18n();
const page = usePage();
const { appearance } = useAppearance();
const { isCurrentOrParentUrl } = useCurrentUrl();

const closing = ref(false);

function close(open: boolean): void {
    if (open || closing.value) {
        return;
    }

    closing.value = true;
    router.visit(settingsReturnUrl(), {
        onFinish: () => (closing.value = false),
    });
}

/** Backups are the admins' business only: a dump holds every account. */
const canManageBackups = computed(() => page.props.canManageBackups === true);

const user = computed(() => page.props.auth?.user);

/** Accounts, invites and roles: the admins' business only. */
const canManageUsers = computed(() => user.value?.is_admin === true);
const backupAlert = computed(
    () => page.props.backupAlert as 'failed' | 'stale' | null | undefined,
);
const storageUsed = computed(() => {
    const used = (page.props.storage as SharedStorage | undefined)?.used;

    return typeof used === 'number' ? formatBytes(used) : undefined;
});

// Keys start in the page, not on the first entry of the list (whose focus
// ring then stood out on every page).
const pageRegion = ref<HTMLElement | null>(null);

function onOpenAutoFocus(event: Event): void {
    event.preventDefault();
    pageRegion.value?.focus({ preventScroll: true });
}

type Entry = {
    key: string;
    title: string;
    icon: string;
    href: ReturnType<typeof editProfile> | string;
    summary?: string;
    warn?: boolean;
};

const entries = computed<Entry[]>(() => [
    {
        key: 'profile',
        title: t('settings.profile'),
        icon: 'person',
        href: editProfile(),
        summary: user.value?.name,
    },
    {
        key: 'security',
        title: t('settings.security'),
        icon: 'shield_lock',
        href: editSecurity(),
        summary: user.value?.two_factor_confirmed_at
            ? t('settings.nav.twoFactorOn')
            : t('settings.nav.securityHint'),
    },
    {
        key: 'connections',
        title: t('connections.nav'),
        icon: 'devices',
        href: connections(),
        summary: t('settings.nav.connectionsHint'),
    },
    {
        key: 'storage',
        title: t('storageSettings.nav'),
        icon: 'database',
        href: storage(),
        summary: storageUsed.value
            ? t('settings.nav.storageUsed', { used: storageUsed.value })
            : undefined,
    },
    {
        key: 'import',
        title: t('import.nav'),
        icon: 'move_to_inbox',
        href: imports(),
        summary: t('import.navHint'),
    },
    ...(canManageUsers.value
        ? [
              {
                  key: 'users',
                  title: t('users.nav'),
                  icon: 'group',
                  href: users(),
                  summary: t('users.navHint'),
              },
          ]
        : []),
    ...(canManageBackups.value
        ? [
              {
                  key: 'backups',
                  title: t('backup.nav'),
                  icon: 'cloud_upload',
                  href: backups(),
                  summary:
                      backupAlert.value === 'failed'
                          ? t('backup.alert.chipFailed')
                          : backupAlert.value === 'stale'
                            ? t('backup.alert.chipStale')
                            : t('settings.nav.backupsHint'),
                  warn: !!backupAlert.value,
              },
          ]
        : []),
    ...(canManageUsers.value
        ? [
              {
                  key: 'email',
                  title: t('email.nav'),
                  icon: 'outgoing_mail',
                  href: email(),
                  summary: t('email.navHint'),
              },
          ]
        : []),
    {
        key: 'intelligence',
        title: t('intelligence.nav'),
        icon: 'psychology',
        href: intelligence(),
        summary: t('intelligence.navHint'),
    },
    {
        key: 'appearance',
        title: t('settings.appearance'),
        icon: 'palette',
        href: editAppearance(),
        summary:
            appearance.value === 'dark'
                ? t('settings.themeDark')
                : appearance.value === 'light'
                  ? t('settings.themeLight')
                  : t('settings.themeSystem'),
    },
    {
        key: 'about',
        title: t('settings.about.title'),
        icon: 'info',
        href: '/settings/about',
        summary: t('settings.nav.aboutHint'),
    },
]);
</script>

<template>
    <Dialog :open="true" @update:open="close">
        <DialogContent
            :show-close-button="false"
            class="flex h-[min(52rem,calc(100dvh-3rem))] flex-col gap-0 overflow-hidden bg-surface p-0 max-sm:h-dvh max-sm:max-h-dvh max-sm:max-w-full max-sm:rounded-none sm:max-w-[70rem] lg:flex-row"
            data-settings-modal
            @open-auto-focus="onOpenAutoFocus"
        >
            <!-- Entries: chips on a phone, a card from lg up -->
            <aside
                class="shrink-0 lg:flex lg:w-72 lg:flex-col lg:overflow-y-auto lg:p-3"
                data-settings-nav
            >
                <div
                    class="flex items-center gap-2 px-4 pt-4 pb-2 lg:px-3 lg:pt-2 lg:pb-3"
                >
                    <DialogTitle
                        class="flex-1 type-title-large text-on-surface"
                    >
                        {{ t('settings.title') }}
                    </DialogTitle>
                    <DialogClose
                        class="flex size-10 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none lg:hidden"
                        :aria-label="t('common.close')"
                    >
                        <Icon name="close" :size="22" />
                    </DialogClose>
                </div>
                <DialogDescription class="sr-only">
                    {{ t('settings.description') }}
                </DialogDescription>
                <nav
                    class="scrollbar-none flex gap-2 overflow-x-auto px-4 pb-3 lg:flex-1 lg:flex-col lg:gap-0.5 lg:overflow-visible lg:rounded-3xl lg:bg-surface-container-low lg:p-2"
                    :aria-label="t('settings.title')"
                >
                    <Link
                        v-for="entry in entries"
                        :key="entry.key"
                        :href="entry.href"
                        preserve-scroll
                        class="flex shrink-0 items-center gap-3 rounded-full px-4 py-2 transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none max-lg:h-10 lg:rounded-2xl lg:px-3 lg:py-2.5"
                        :class="
                            isCurrentOrParentUrl(toUrl(entry.href))
                                ? 'bg-secondary-container text-on-secondary-container'
                                : 'text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface max-lg:border max-lg:border-outline-variant'
                        "
                        :aria-current="
                            isCurrentOrParentUrl(toUrl(entry.href))
                                ? 'page'
                                : undefined
                        "
                        :data-settings-nav="entry.key"
                    >
                        <Icon
                            :name="entry.icon"
                            :fill="isCurrentOrParentUrl(toUrl(entry.href))"
                            :size="22"
                            class="shrink-0 max-lg:hidden"
                        />
                        <span class="grid min-w-0">
                            <span class="truncate type-label-large">{{
                                entry.title
                            }}</span>
                            <span
                                v-if="entry.summary"
                                class="hidden truncate type-body-small lg:block"
                                :class="
                                    entry.warn
                                        ? 'text-tertiary'
                                        : 'text-on-surface-variant'
                                "
                                >{{ entry.summary }}</span
                            >
                        </span>
                        <Icon
                            v-if="entry.warn"
                            name="error"
                            fill
                            :size="18"
                            class="ms-auto shrink-0 text-tertiary"
                        />
                    </Link>
                </nav>
            </aside>

            <!-- The page -->
            <div
                ref="pageRegion"
                class="relative min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain outline-none"
                tabindex="-1"
                data-settings-page
            >
                <DialogClose
                    class="absolute end-4 top-4 z-10 flex size-10 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8 hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none max-lg:hidden"
                    :aria-label="t('common.close')"
                    :title="t('common.close')"
                >
                    <Icon name="close" :size="22" />
                </DialogClose>
                <div
                    class="mx-auto grid max-w-3xl gap-8 px-4 pt-2 pb-10 sm:px-6 lg:px-8 lg:pt-7"
                >
                    <slot />
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
