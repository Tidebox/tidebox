<script setup lang="ts">
import axios from 'axios';
import { computed, nextTick, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import ShareConfirmModal from '@/components/sharing/ShareConfirmModal.vue';
import ShareLinkForm from '@/components/sharing/ShareLinkForm.vue';
import SharePeople from '@/components/sharing/SharePeople.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { formatDate, formatDateTime } from '@/composables/useFormat';
import { fileIcon, iconColor } from '@/lib/files';
import { copyText, requestErrorKey, validationErrors } from '@/lib/shares';
import type { FileSharesResponse, ShareLink, SharePayload } from '@/lib/shares';

/**
 * Sharing one file or folder, in two tabs. "Link": the public links, one row each
 * as on the Sharing page (copy at hand; edit, open and revoke in the row
 * menu), and a form for a new one. The shell is drawn here, with the
 * Material dialog tokens, rather than with Dialog: the photo viewer hosts
 * it and handles Escape and focus itself. Opening Share on an item that already
 * has links shows them instead of creating a duplicate.
 *
 * "People": the accounts of this server it is shared with
 * (SharePeople.vue).
 *
 * Emits `changed` after every create, edit or revoke so the page behind
 * can refresh what it shows (shared badges, the Sharing list).
 */
const props = withDefaults(
    defineProps<{
        file: { id: string; name: string; type?: 'file' | 'folder' };
        /** Open this link's editor right away (Edit on the Sharing page). */
        focusShareId?: string | null;
        /** The tab shown first. */
        initialTab?: 'link' | 'people';
    }>(),
    { focusShareId: null, initialTab: 'link' },
);

const emit = defineEmits<{
    close: [];
    changed: [];
}>();

const { t } = useI18n();

const dialog = ref<HTMLElement | null>(null);
const tab = ref<'link' | 'people'>(props.initialTab);

const loading = ref(true);
const loadError = ref<string | null>(null);
const data = ref<FileSharesResponse | null>(null);

/** The new-link form is open. */
const creating = ref(false);
/** Id of the link whose editor is open. */
const editingId = ref<string | null>(null);
/** 'new' or the id of the link a request is running for. */
const busy = ref<string | null>(null);
const serverErrors = ref<Record<string, string>>({});
/** The link created last, highlighted in the list. */
const freshId = ref<string | null>(null);

const confirmRevoke = ref<ShareLink | null>(null);
const revoking = ref(false);

const shares = computed(() => data.value?.shares ?? []);
const isFolder = computed(
    () => (data.value?.file.type ?? props.file.type) === 'folder',
);
const inTrash = computed(() => data.value?.file.is_trashed ?? false);
const displayName = computed(() => data.value?.file.name ?? props.file.name);

// ── Loading ─────────────────────────────────────────────────────────────────
async function load() {
    loading.value = true;
    loadError.value = null;

    try {
        const response = await axios.get<FileSharesResponse>(
            `/files/${encodeURIComponent(props.file.id)}/shares`,
        );

        data.value = response.data;

        if (response.data.shares.length === 0) {
            creating.value = !response.data.file.is_trashed;
        } else if (
            props.focusShareId &&
            response.data.shares.some((s) => s.id === props.focusShareId)
        ) {
            const focusId = props.focusShareId;

            editingId.value = focusId;
            freshId.value = focusId;

            // A file with many links: bring the one being edited into view.
            void nextTick(() => {
                dialog.value
                    ?.querySelector(`[data-share-id="${CSS.escape(focusId)}"]`)
                    ?.scrollIntoView({ block: 'nearest' });
            });
        }
    } catch (error) {
        loadError.value = t(requestErrorKey(error));
    } finally {
        loading.value = false;
    }
}

onMounted(() => {
    void nextTick(() => dialog.value?.focus());
    void load();
});

// ── Helpers ─────────────────────────────────────────────────────────────────
function replaceShare(updated: ShareLink) {
    if (!data.value) {
        return;
    }

    data.value.shares = data.value.shares.map((share) =>
        share.id === updated.id ? updated : share,
    );
}

function dropShare(id: string) {
    if (!data.value) {
        return;
    }

    data.value.shares = data.value.shares.filter((share) => share.id !== id);

    if (editingId.value === id) {
        editingId.value = null;
    }

    if (data.value.shares.length === 0 && !inTrash.value) {
        creating.value = true;
    }
}

/** Handles a failed write; returns true when the form shows the errors. */
function handleFailure(error: unknown, shareId: string | null): boolean {
    const fields = validationErrors(error);

    if (fields) {
        // Problems that belong to no visible field (the item is gone or
        // was moved to the trash meanwhile).
        if (fields.file_id) {
            toast.error(fields.file_id);
        }

        serverErrors.value = fields;

        return true;
    }

    const key = requestErrorKey(error);

    toast.error(t(key));

    // The link was revoked elsewhere: take it off the list.
    if (shareId && key === 'sharing.errors.notFound') {
        dropShare(shareId);
        emit('changed');
    }

    return false;
}

function startCreate() {
    serverErrors.value = {};
    editingId.value = null;
    creating.value = true;
}

function cancelCreate() {
    serverErrors.value = {};

    if (shares.value.length === 0) {
        emit('close');

        return;
    }

    creating.value = false;
}

function toggleEdit(share: ShareLink) {
    serverErrors.value = {};
    creating.value = false;
    editingId.value = editingId.value === share.id ? null : share.id;
}

// ── Writes ──────────────────────────────────────────────────────────────────
async function create(payload: SharePayload) {
    if (busy.value) {
        return;
    }

    busy.value = 'new';
    serverErrors.value = {};

    try {
        const response = await axios.post<{ share: ShareLink }>('/shares', {
            file_id: props.file.id,
            ...payload,
        });
        const share = response.data.share;

        if (data.value) {
            data.value.shares = [share, ...data.value.shares];
        }

        creating.value = false;
        freshId.value = share.id;
        toast.success(t('sharing.linkCreated'));
        emit('changed');
    } catch (error) {
        handleFailure(error, null);
    } finally {
        busy.value = null;
    }
}

async function save(share: ShareLink, payload: SharePayload) {
    if (busy.value) {
        return;
    }

    // Nothing was changed: just close the editor.
    if (Object.keys(payload).length === 0) {
        editingId.value = null;

        return;
    }

    busy.value = share.id;
    serverErrors.value = {};

    try {
        const response = await axios.patch<{ share: ShareLink }>(
            `/shares/${encodeURIComponent(share.id)}`,
            payload,
        );

        replaceShare(response.data.share);
        editingId.value = null;
        toast.success(t('sharing.linkUpdated'));
        emit('changed');
    } catch (error) {
        handleFailure(error, share.id);
    } finally {
        busy.value = null;
    }
}

async function revoke() {
    const share = confirmRevoke.value;

    if (!share || revoking.value) {
        return;
    }

    revoking.value = true;

    try {
        await axios.delete(`/shares/${encodeURIComponent(share.id)}`);
        dropShare(share.id);
        toast.success(t('sharing.linkRevoked'));
        emit('changed');
    } catch (error) {
        handleFailure(error, share.id);
    } finally {
        revoking.value = false;
        confirmRevoke.value = null;
    }
}

async function copy(share: ShareLink) {
    if (await copyText(share.url)) {
        toast.success(t('sharing.copied'));
    } else {
        toast.error(t('sharing.copyFailed'));
    }
}

const itemIcon = computed(() => {
    const source = {
        type: (data.value?.file.type ?? props.file.type ?? 'file') as
            | 'file'
            | 'folder',
        name: displayName.value,
        mime_type: null,
        is_image: false,
    };

    return { name: fileIcon(source), color: iconColor(source) };
});

/** One line: what it allows · until when · how much it was used. */
function summary(share: ShareLink): string {
    const parts = [t(`sharing.permissions.${share.permission}`)];

    if (share.expires_at) {
        parts.push(
            share.is_expired
                ? t('sharing.expiredOn', { date: formatDate(share.expires_at) })
                : t('sharing.expiresOn', {
                      date: formatDateTime(share.expires_at),
                  }),
        );
    } else {
        parts.push(t('sharing.neverExpires'));
    }

    parts.push(
        share.permission === 'upload'
            ? t('sharing.uploadsCount', share.uploads_count ?? 0)
            : t('sharing.accessCount', share.access_count),
    );

    return parts.join(' · ');
}

function permissionIcon(share: ShareLink): string {
    return share.permission === 'download'
        ? 'download'
        : share.permission === 'upload'
          ? 'upload'
          : 'visibility';
}
</script>

<template>
    <div
        class="fixed inset-0 z-210 flex animate-in items-center justify-center bg-scrim-modal p-3 fade-in-0 sm:p-4"
        data-overlay="share"
        @click.self="emit('close')"
    >
        <div
            ref="dialog"
            class="flex max-h-full w-full max-w-[35rem] animate-in flex-col overflow-hidden rounded-dialog bg-surface-container-high text-on-surface shadow-elevation-3 duration-(--cs-duration-medium2) ease-spatial-fast fade-in-0 outline-none zoom-in-90"
            role="dialog"
            aria-modal="true"
            tabindex="-1"
            :aria-label="t('sharing.createTitle', { name: displayName })"
        >
            <!-- Header -->
            <div
                class="flex shrink-0 items-center gap-3 px-4 pt-5 pb-4 sm:px-6 sm:pt-6"
            >
                <span
                    class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-surface-container-highest"
                >
                    <Icon
                        :name="itemIcon.name"
                        :size="22"
                        :class="itemIcon.color"
                    />
                </span>
                <div class="min-w-0 flex-1">
                    <h2 class="type-headline-small text-on-surface">
                        {{ t('sharing.shareTitle') }}
                    </h2>
                    <p
                        class="truncate type-body-medium text-on-surface-variant"
                        :title="displayName"
                    >
                        {{ displayName }}
                        <template v-if="shares.length > 0">
                            · {{ t('sharing.linksSubtitle', shares.length) }}
                        </template>
                    </p>
                </div>
                <Button
                    variant="ghost"
                    size="icon"
                    class="shrink-0"
                    :title="t('common.close')"
                    :aria-label="t('common.close')"
                    data-action="close"
                    @click="emit('close')"
                >
                    <Icon name="close" :size="22" />
                </Button>
            </div>

            <Tabs v-model="tab" class="flex min-h-0 flex-1 flex-col">
                <TabsList class="shrink-0 px-4 sm:px-6">
                    <TabsTrigger value="link" data-share-tab="link">
                        <Icon name="link" :size="20" />
                        {{ t('sharing.tabs.link') }}
                    </TabsTrigger>
                    <TabsTrigger value="people" data-share-tab="people">
                        <Icon name="group" :size="20" />
                        {{ t('sharing.tabs.people') }}
                    </TabsTrigger>
                </TabsList>

                <TabsContent
                    value="people"
                    class="min-h-0 flex-1 overflow-y-auto px-4 pt-4 pb-5 sm:px-6 sm:pb-6"
                >
                    <SharePeople
                        :file-id="file.id"
                        :file-name="displayName"
                        :in-trash="inTrash"
                        @changed="emit('changed')"
                    />
                </TabsContent>

                <TabsContent
                    value="link"
                    class="min-h-0 flex-1 overflow-y-auto px-4 pt-4 pb-5 sm:px-6 sm:pb-6"
                >
                    <!-- Loading -->
                    <div
                        v-if="loading"
                        class="flex items-center justify-center gap-2 py-10 type-body-medium text-on-surface-variant"
                        role="status"
                    >
                        <Icon
                            name="progress_activity"
                            :size="20"
                            class="animate-spin"
                        />
                        {{ t('common.loading') }}
                    </div>

                    <!-- Failed to load -->
                    <div
                        v-else-if="loadError"
                        class="flex flex-col items-center gap-3 py-8 text-center"
                    >
                        <Icon name="error" :size="32" class="text-error" />
                        <p class="type-body-large text-on-surface">
                            {{ t('sharing.loadFailed') }}
                        </p>
                        <p class="type-body-small text-on-surface-variant">
                            {{ loadError }}
                        </p>
                        <Button variant="tonal" @click="load">
                            <Icon name="refresh" :size="18" />
                            {{ t('sharing.retry') }}
                        </Button>
                    </div>

                    <template v-else>
                        <!-- Item in the trash -->
                        <div
                            v-if="inTrash"
                            class="mb-4 flex gap-2 rounded-2xl bg-surface-container px-4 py-3 type-body-small text-on-surface-variant"
                            data-notice="in-trash"
                        >
                            <Icon name="delete" :size="18" class="shrink-0" />
                            <span>{{ t('sharing.inTrashNotice') }}</span>
                        </div>

                        <!-- Existing links -->
                        <ul
                            v-if="shares.length > 0"
                            class="overflow-hidden rounded-3xl bg-surface-container-low [&>li+li]:border-t [&>li+li]:border-outline-variant/60"
                            data-share-list
                        >
                            <li
                                v-for="share in shares"
                                :key="share.id"
                                class="transition-colors"
                                :class="
                                    freshId === share.id
                                        ? 'bg-secondary-container/40'
                                        : ''
                                "
                                :data-share-id="share.id"
                            >
                                <div
                                    class="flex items-center gap-3 py-2.5 ps-4 pe-2"
                                >
                                    <Icon
                                        :name="permissionIcon(share)"
                                        :size="20"
                                        class="shrink-0"
                                        :class="
                                            share.is_expired || inTrash
                                                ? 'text-on-surface-variant'
                                                : 'text-primary'
                                        "
                                    />
                                    <div class="min-w-0 flex-1">
                                        <p
                                            class="flex min-w-0 items-center gap-1.5 type-label-large text-on-surface"
                                        >
                                            <span
                                                class="truncate"
                                                :title="share.url"
                                                data-share-link
                                                >{{
                                                    share.url.replace(
                                                        /^https?:\/\//,
                                                        '',
                                                    )
                                                }}</span
                                            >
                                            <Icon
                                                v-if="share.has_password"
                                                name="lock"
                                                :size="15"
                                                class="shrink-0 text-on-surface-variant"
                                                role="img"
                                                aria-hidden="false"
                                                :aria-label="
                                                    t('sharing.protected')
                                                "
                                                data-chip="protected"
                                            />
                                        </p>
                                        <p
                                            class="line-clamp-2 type-body-small"
                                            :class="
                                                share.is_expired
                                                    ? 'text-error'
                                                    : 'text-on-surface-variant'
                                            "
                                            :title="
                                                share.created_at
                                                    ? t('sharing.createdOn', {
                                                          date: formatDate(
                                                              share.created_at,
                                                          ),
                                                      })
                                                    : undefined
                                            "
                                        >
                                            {{ summary(share) }}
                                        </p>
                                    </div>
                                    <Button
                                        variant="tonal"
                                        size="sm"
                                        class="shrink-0"
                                        :aria-label="t('sharing.copyLink')"
                                        data-action="copy-link"
                                        @click="copy(share)"
                                    >
                                        <Icon name="content_copy" :size="18" />
                                        <span class="hidden sm:inline">{{
                                            t('sharing.copy')
                                        }}</span>
                                    </Button>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger as-child>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                class="shrink-0"
                                                :title="t('sharing.more')"
                                                :aria-label="t('sharing.more')"
                                                data-action="share-menu"
                                            >
                                                <Icon
                                                    name="more_vert"
                                                    :size="20"
                                                />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="end"
                                            class="z-230 min-w-52"
                                        >
                                            <DropdownMenuItem
                                                data-action="edit-link"
                                                @select="toggleEdit(share)"
                                            >
                                                <Icon name="edit" :size="20" />
                                                {{
                                                    editingId === share.id
                                                        ? t(
                                                              'sharing.closeEditor',
                                                          )
                                                        : t('sharing.edit')
                                                }}
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                v-if="!inTrash"
                                                as-child
                                            >
                                                <a
                                                    :href="share.url"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                >
                                                    <Icon
                                                        name="open_in_new"
                                                        :size="20"
                                                    />
                                                    {{ t('sharing.openLink') }}
                                                </a>
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                variant="destructive"
                                                data-action="revoke-link"
                                                @select="confirmRevoke = share"
                                            >
                                                <Icon
                                                    name="link_off"
                                                    :size="20"
                                                />
                                                {{ t('sharing.revoke') }}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </div>

                                <!-- Editor -->
                                <div
                                    v-if="editingId === share.id"
                                    class="border-t border-outline-variant/60 p-4"
                                >
                                    <ShareLinkForm
                                        :key="`${share.id}-${share.updated_at}`"
                                        mode="edit"
                                        :share="share"
                                        :is-folder="isFolder"
                                        :upload-available="
                                            data?.upload_available ?? false
                                        "
                                        :busy="busy === share.id"
                                        :server-errors="serverErrors"
                                        @submit="save(share, $event)"
                                        @cancel="editingId = null"
                                    />
                                </div>
                            </li>
                        </ul>

                        <!-- New link -->
                        <template v-if="!inTrash">
                            <section
                                v-if="creating"
                                :class="{ 'mt-6': shares.length > 0 }"
                                data-section="new-link"
                            >
                                <h3
                                    v-if="shares.length > 0"
                                    class="mb-3 type-title-small text-primary"
                                >
                                    {{ t('sharing.newLink') }}
                                </h3>
                                <ShareLinkForm
                                    mode="create"
                                    :is-folder="isFolder"
                                    :upload-available="
                                        data?.upload_available ?? false
                                    "
                                    :busy="busy === 'new'"
                                    :server-errors="serverErrors"
                                    @submit="create"
                                    @cancel="cancelCreate"
                                />
                            </section>
                            <Button
                                v-else
                                variant="outlined"
                                class="mt-4 w-full"
                                data-action="new-link"
                                @click="startCreate"
                            >
                                <Icon name="add_link" :size="18" />
                                {{ t('sharing.newLink') }}
                            </Button>
                        </template>
                    </template>
                </TabsContent>
            </Tabs>
        </div>

        <ShareConfirmModal
            v-if="confirmRevoke"
            :title="t('sharing.revokeTitle')"
            :message="t('sharing.revokeMessage', { name: displayName })"
            :confirm-label="t('sharing.revokeShort')"
            :busy="revoking"
            @confirm="revoke"
            @cancel="confirmRevoke = null"
        />
    </div>
</template>
