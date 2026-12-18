<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { useCopyText } from '@/composables/useCopyText';
import { useFormat } from '@/composables/useFormat';
import type { AndroidAppRelease } from '@/types/auth';

/**
 * Settings > Connections > Android app: the latest build published with
 * tidebox:app-release, for installing the app by hand the first time.
 * Later versions reach the phone through the app's own updater.
 */
const props = defineProps<{
    release: AndroidAppRelease | null;
}>();

const { t, locale } = useI18n();
const { formatBytes, formatDateTime, formatRelative } = useFormat();
const { copyText, copiedKey } = useCopyText();

/** Notes in the page language, the other language when that one is empty. */
const notes = computed(() => {
    const release = props.release;

    if (!release) {
        return '';
    }

    const preferred =
        locale.value === 'it' ? release.notes.it : release.notes.en;
    const other = locale.value === 'it' ? release.notes.en : release.notes.it;

    return (preferred || other || '').trim();
});
</script>

<template>
    <div class="grid gap-2" data-test="android-app-section">
        <SettingsSection
            :title="t('connections.androidApp.title')"
            :description="t('connections.androidApp.description')"
        >
            <template v-if="release">
                <SettingsRow
                    icon="android"
                    :label="
                        t('connections.androidApp.version', {
                            version: release.version_name,
                        })
                    "
                    data-test="android-app-release"
                >
                    <template #description>
                        <span
                            v-if="release.published_at"
                            :title="formatDateTime(release.published_at)"
                        >
                            {{
                                t('connections.androidApp.published', {
                                    when: formatRelative(release.published_at),
                                })
                            }}
                        </span>
                        <span v-if="release.published_at" aria-hidden="true">
                            ·
                        </span>
                        <span>{{ formatBytes(release.size) }}</span>
                    </template>

                    <Button
                        as-child
                        size="sm"
                        class="max-sm:size-10 max-sm:rounded-[1.25rem] max-sm:px-0 max-sm:ps-0"
                        :title="t('connections.androidApp.download')"
                        data-test="android-app-download"
                    >
                        <a :href="release.download_url" download>
                            <Icon name="download" :size="18" />
                            <span class="max-sm:sr-only">
                                {{ t('connections.androidApp.download') }}
                            </span>
                        </a>
                    </Button>
                </SettingsRow>

                <div
                    v-if="notes"
                    class="grid gap-1 px-5 py-3 sm:ps-[3.75rem]"
                    data-settings-row
                >
                    <p class="type-label-large text-on-surface">
                        {{ t('connections.androidApp.notes') }}
                    </p>
                    <p
                        class="type-body-medium break-words whitespace-pre-line text-on-surface-variant"
                    >
                        {{ notes }}
                    </p>
                </div>

                <SettingsRow
                    icon="verified_user"
                    :label="t('connections.androidApp.checksum')"
                >
                    <template #description>
                        <code
                            class="font-mono text-[0.75rem] leading-5 break-all select-all"
                            >{{ release.sha256 }}</code
                        >
                    </template>

                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="-me-1.5"
                        :aria-label="t('connections.androidApp.copyChecksum')"
                        :title="t('connections.androidApp.copyChecksum')"
                        @click="copyText('sha256', release.sha256)"
                    >
                        <Icon
                            :name="
                                copiedKey === 'sha256'
                                    ? 'check'
                                    : 'content_copy'
                            "
                            :size="20"
                        />
                    </Button>
                </SettingsRow>
            </template>

            <div
                v-else
                class="flex items-center gap-4 px-5 py-4 type-body-medium text-on-surface-variant"
                data-test="android-app-none"
            >
                <Icon name="android" :size="22" class="shrink-0" />
                <p>{{ t('connections.androidApp.none') }}</p>
            </div>
        </SettingsSection>

        <p
            v-if="release"
            class="flex gap-2 px-4 type-body-small text-on-surface-variant"
        >
            <Icon name="info" :size="16" class="mt-px shrink-0" />
            <span>{{ t('connections.androidApp.install') }}</span>
        </p>

        <p class="sr-only" aria-live="polite">
            {{
                copiedKey === 'sha256' ? t('connections.androidApp.copied') : ''
            }}
        </p>
    </div>
</template>
