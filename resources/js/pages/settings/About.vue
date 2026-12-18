<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { useCopyText } from '@/composables/useCopyText';

type ChangeType =
    | 'added'
    | 'changed'
    | 'deprecated'
    | 'removed'
    | 'fixed'
    | 'security';

type Release = {
    /** "Unreleased" or a SemVer number. */
    version: string;
    date: string | null;
    summary: string | null;
    groups: { type: ChangeType; entries: string[] }[];
};

const props = defineProps<{
    /** The running version (the VERSION file). */
    version: string;
    /** CHANGELOG.md, newest first (App\Support\Changelog). */
    releases: Release[];
}>();

const { t, d } = useI18n();

// ── What's new ──────────────────────────────────────────────────────────────
// One fold per release; the newest is open.
const open = ref(new Set(props.releases.slice(0, 1).map((r) => r.version)));

function toggle(version: string): void {
    const next = new Set(open.value);

    if (!next.delete(version)) {
        next.add(version);
    }

    open.value = next;
}

function releaseLabel(release: Release): string {
    return release.version === 'Unreleased'
        ? t('settings.about.unreleased')
        : t('settings.about.versionPill', { version: release.version });
}

function releaseDate(release: Release): string {
    if (release.version === 'Unreleased') {
        return t('settings.about.unreleasedHint');
    }

    return release.date
        ? d(new Date(`${release.date}T12:00:00`), { dateStyle: 'long' })
        : '';
}

const GROUP_ICONS: Record<ChangeType, string> = {
    added: 'add_circle',
    changed: 'autorenew',
    deprecated: 'schedule',
    removed: 'remove_circle',
    fixed: 'build',
    security: 'shield',
};

/** `code` spans of an entry: odd parts are code. */
function segments(entry: string): string[] {
    return entry.split('`');
}
const { copyText } = useCopyText();

async function copyVersion(version: string): Promise<void> {
    if (await copyText('version', `Tidebox ${version}`)) {
        toast.success(t('settings.about.copied'));
    }
}

const AUTHOR = 'Francesco Sisti';
const GITHUB = 'https://github.com/FrancescoSisti';
const GITHUB_LABEL = 'github.com/FrancescoSisti';
</script>

<template>
    <Head :title="t('settings.about.title')" />

    <!-- The app: icon, name, version -->
    <section
        class="grid justify-items-center gap-3 rounded-3xl bg-surface-container-low px-6 py-8 text-center"
        data-settings-about
    >
        <img
            src="/favicon.svg"
            alt=""
            width="72"
            height="72"
            class="size-18 rounded-2xl"
            draggable="false"
        />
        <div>
            <h1 class="type-headline-small text-on-surface">Tidebox</h1>
            <p class="mt-1 type-body-medium text-on-surface-variant">
                {{ t('settings.about.tagline') }}
            </p>
        </div>
        <span
            class="rounded-full bg-secondary-container px-3 py-1 type-label-large text-on-secondary-container"
            data-version
        >
            {{ t('settings.about.versionPill', { version }) }}
        </span>
    </section>

    <SettingsSection
        v-if="releases.length > 0"
        :title="t('settings.about.changelog')"
        :description="t('settings.about.changelogHint')"
        data-changelog
    >
        <div
            v-for="release in releases"
            :key="release.version"
            data-settings-row
        >
            <button
                type="button"
                class="flex w-full items-center gap-4 px-5 py-3.5 text-start transition-colors hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none focus-visible:ring-inset"
                :aria-expanded="open.has(release.version)"
                :data-release="release.version"
                @click="toggle(release.version)"
            >
                <span
                    class="flex size-10 shrink-0 items-center justify-center rounded-full"
                    :class="
                        release.version === 'Unreleased'
                            ? 'bg-tertiary-container text-on-tertiary-container'
                            : 'bg-secondary-container text-on-secondary-container'
                    "
                    aria-hidden="true"
                >
                    <Icon
                        :name="
                            release.version === 'Unreleased'
                                ? 'construction'
                                : 'new_releases'
                        "
                        :size="20"
                    />
                </span>
                <span class="min-w-0 flex-1">
                    <span
                        class="flex flex-wrap items-center gap-2 type-title-medium text-on-surface"
                    >
                        {{ releaseLabel(release) }}
                        <span
                            v-if="release.version === version"
                            class="rounded-full bg-primary-container px-2 py-0.5 type-label-small text-on-primary-container"
                        >
                            {{ t('settings.about.current') }}
                        </span>
                    </span>
                    <span
                        class="block type-body-medium text-on-surface-variant"
                    >
                        {{ releaseDate(release) }}
                    </span>
                </span>
                <Icon
                    name="expand_more"
                    :size="22"
                    class="shrink-0 text-on-surface-variant transition-transform duration-200"
                    :class="{ 'rotate-180': open.has(release.version) }"
                />
            </button>

            <div
                v-if="open.has(release.version)"
                class="grid gap-5 px-5 pt-1 pb-5 sm:ps-[4.75rem]"
            >
                <p
                    v-if="release.summary"
                    class="type-body-medium text-on-surface-variant"
                >
                    {{ release.summary }}
                </p>
                <section
                    v-for="group in release.groups"
                    :key="group.type"
                    class="grid gap-2"
                >
                    <h3
                        class="flex items-center gap-1.5 type-label-large text-primary"
                    >
                        <Icon :name="GROUP_ICONS[group.type]" :size="18" />
                        {{ t(`settings.about.groups.${group.type}`) }}
                    </h3>
                    <ul class="grid gap-2">
                        <li
                            v-for="(entry, i) in group.entries"
                            :key="i"
                            class="relative ps-4 type-body-medium text-on-surface before:absolute before:start-0 before:top-[0.6em] before:size-1.5 before:rounded-full before:bg-outline"
                        >
                            <template
                                v-for="(part, j) in segments(entry)"
                                :key="j"
                            >
                                <code
                                    v-if="j % 2 === 1"
                                    class="rounded-md bg-surface-container-highest px-1 py-px font-mono text-[0.85em]"
                                    >{{ part }}</code
                                >
                                <template v-else>{{ part }}</template>
                            </template>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </SettingsSection>

    <SettingsSection :title="t('settings.about.credits')">
        <SettingsRow
            icon="person"
            :label="t('settings.about.madeBy', { name: AUTHOR })"
            :description="t('settings.about.madeByHint')"
        />
        <SettingsRow
            icon="code"
            :label="t('settings.about.github')"
            :description="GITHUB_LABEL"
            :href="GITHUB"
            external
            data-link="github"
        />
    </SettingsSection>

    <SettingsSection :title="t('settings.about.details')">
        <SettingsRow
            icon="info"
            :label="t('settings.about.version')"
            :description="version"
        >
            <Button
                variant="ghost"
                size="icon"
                :title="t('settings.about.copyVersion')"
                :aria-label="t('settings.about.copyVersion')"
                @click="copyVersion(version)"
            >
                <Icon name="content_copy" :size="20" />
            </Button>
        </SettingsRow>
        <SettingsRow
            icon="dns"
            :label="t('settings.about.selfHosted')"
            :description="t('settings.about.selfHostedHint')"
        />
    </SettingsSection>
</template>
