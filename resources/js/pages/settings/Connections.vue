<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AndroidAppDownload from '@/components/AndroidAppDownload.vue';
import DavConnectGuide from '@/components/DavConnectGuide.vue';
import Icon from '@/components/Icon.vue';
import ManageAppPasswords from '@/components/ManageAppPasswords.vue';
import ManageDevices from '@/components/ManageDevices.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type {
    AndroidAppRelease,
    AppPassword,
    DavConnection,
} from '@/types/auth';

defineProps<{
    appPasswords: AppPassword[];
    /** Most app passwords one account may have. */
    limit: number;
    /** Longest name accepted, in characters. */
    nameMax: number;
    dav: DavConnection;
    /** The latest published Android app, null when none is published. */
    androidApp: AndroidAppRelease | null;
}>();

const { t } = useI18n();

/**
 * Phones (pairing, the Android app) and computers (app passwords, how to
 * connect over WebDAV) are two tabs; ?tab=webdav opens the second, and the
 * tab shown stays in the address so a reload keeps it.
 */
type Tab = 'phones' | 'webdav';

function initialTab(): Tab {
    return new URLSearchParams(window.location.search).get('tab') === 'webdav'
        ? 'webdav'
        : 'phones';
}

const tab = ref<Tab>(initialTab());

watch(tab, (value) => {
    const url = new URL(window.location.href);

    if (value === 'webdav') {
        url.searchParams.set('tab', 'webdav');
    } else {
        url.searchParams.delete('tab');
    }

    window.history.replaceState(window.history.state, '', url);
});
</script>

<template>
    <Head :title="t('connections.title')" />

    <SettingsHeader
        :title="t('connections.title')"
        :description="t('connections.description')"
    />

    <Tabs v-model="tab" class="-mt-2 grid gap-8">
        <TabsList :aria-label="t('connections.title')">
            <TabsTrigger value="phones" data-connections-tab="phones">
                <Icon name="smartphone" :size="20" />
                {{ t('connections.tabs.phones') }}
            </TabsTrigger>
            <TabsTrigger value="webdav" data-connections-tab="webdav">
                <Icon name="computer" :size="20" />
                {{ t('connections.tabs.webdav') }}
            </TabsTrigger>
        </TabsList>

        <!-- Phones: paired devices, then the app to install on them -->
        <TabsContent value="phones" class="grid gap-8">
            <ManageDevices />

            <AndroidAppDownload :release="androidApp" />
        </TabsContent>

        <!-- WebDAV: one password per client, then how to connect one -->
        <TabsContent value="webdav" class="grid gap-8">
            <ManageAppPasswords
                :app-passwords="appPasswords"
                :limit="limit"
                :name-max="nameMax"
                :dav="dav"
            />

            <DavConnectGuide :dav="dav" />
        </TabsContent>
    </Tabs>
</template>
