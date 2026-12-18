<script setup lang="ts">
import { refDebounced } from '@vueuse/core';
import axios from 'axios';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import ShareConfirmModal from '@/components/sharing/ShareConfirmModal.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { personInitial, requestErrorKey, validationErrors } from '@/lib/shares';
import type { PersonCandidate, PersonGrant } from '@/lib/shares';

/**
 * The "People" tab of the share dialog: the accounts of this server an
 * item is shared with, each with "Can view" or "Can edit", and a search
 * to add one more. Only the owner sees it (the server refuses everyone
 * else). Emits `changed` after every add, change or removal.
 */
const props = defineProps<{
    fileId: string;
    fileName: string;
    inTrash: boolean;
}>();

const emit = defineEmits<{
    changed: [];
}>();

type Permission = PersonGrant['permission'];

const PERMISSIONS: { value: Permission; icon: string }[] = [
    { value: 'view', icon: 'visibility' },
    { value: 'edit', icon: 'edit' },
];

const { t } = useI18n();

const loading = ref(true);
const loadError = ref<string | null>(null);
const grants = ref<PersonGrant[]>([]);

const query = ref('');
const debouncedQuery = refDebounced(query, 250);
const candidates = ref<PersonCandidate[]>([]);
const searching = ref(false);
const searched = ref(false);
const permission = ref<Permission>('view');

/** 'new' or the id of the grant a request is running for. */
const busy = ref<string | null>(null);
const confirmRemove = ref<PersonGrant | null>(null);

const grantedIds = computed(
    () => new Set(grants.value.map((grant) => grant.user.id)),
);
const offered = computed(() =>
    candidates.value.filter((person) => !grantedIds.value.has(person.id)),
);

/** Why nobody is offered: no other account, all have access, no match. */
const emptyKey = computed(() => {
    const typed = query.value.trim() !== '';

    if (candidates.value.length > 0) {
        return typed
            ? 'sharing.people.alreadyMatching'
            : 'sharing.people.alreadyAll';
    }

    return typed ? 'sharing.people.noMatches' : 'sharing.people.noOthers';
});

async function load() {
    loading.value = true;
    loadError.value = null;

    try {
        const response = await axios.get<{ grants: PersonGrant[] }>(
            `/files/${encodeURIComponent(props.fileId)}/people`,
        );

        grants.value = response.data.grants;
    } catch (error) {
        loadError.value = t(requestErrorKey(error));
    } finally {
        loading.value = false;
    }
}

// The search asks the server as the user types (names and e-mail
// addresses of the active accounts, at most 20).
let searchSeq = 0;

async function search(q: string) {
    const seq = ++searchSeq;

    searching.value = true;

    try {
        const response = await axios.get<{ users: PersonCandidate[] }>(
            '/sharing/people',
            { params: { q } },
        );

        if (seq === searchSeq) {
            candidates.value = response.data.users;
            searched.value = true;
        }
    } catch (error) {
        if (seq === searchSeq) {
            toast.error(t(requestErrorKey(error)));
        }
    } finally {
        if (seq === searchSeq) {
            searching.value = false;
        }
    }
}

watch(debouncedQuery, (q) => {
    void search(q.trim());
});

onMounted(() => {
    void load();
    void search('');
});

function failed(error: unknown) {
    const fields = validationErrors(error);

    if (fields) {
        toast.error(
            fields.user_id ??
                fields.permission ??
                fields.file ??
                t('sharing.errors.generic'),
        );

        return;
    }

    toast.error(t(requestErrorKey(error)));
}

async function add(person: PersonCandidate) {
    if (busy.value) {
        return;
    }

    busy.value = 'new';

    try {
        const response = await axios.post<{ grant: PersonGrant }>(
            `/files/${encodeURIComponent(props.fileId)}/people`,
            { user_id: person.id, permission: permission.value },
        );

        grants.value = [
            ...grants.value.filter(
                (grant) => grant.id !== response.data.grant.id,
            ),
            response.data.grant,
        ];
        query.value = '';
        toast.success(t('sharing.people.added', { name: person.name }));
        emit('changed');
    } catch (error) {
        failed(error);
    } finally {
        busy.value = null;
    }
}

async function change(grant: PersonGrant, value: Permission) {
    if (busy.value || grant.permission === value) {
        return;
    }

    busy.value = grant.id;

    try {
        const response = await axios.patch<{ grant: PersonGrant }>(
            `/files/${encodeURIComponent(props.fileId)}/people/${encodeURIComponent(grant.id)}`,
            { permission: value },
        );

        grants.value = grants.value.map((row) =>
            row.id === grant.id ? response.data.grant : row,
        );
        toast.success(t('sharing.people.changed'));
        emit('changed');
    } catch (error) {
        failed(error);
    } finally {
        busy.value = null;
    }
}

async function remove() {
    const grant = confirmRemove.value;

    if (!grant || busy.value) {
        return;
    }

    busy.value = grant.id;

    try {
        await axios.delete(
            `/files/${encodeURIComponent(props.fileId)}/people/${encodeURIComponent(grant.id)}`,
        );
        grants.value = grants.value.filter((row) => row.id !== grant.id);
        toast.success(t('sharing.people.removed', { name: grant.user.name }));
        emit('changed');
    } catch (error) {
        failed(error);
    } finally {
        busy.value = null;
        confirmRemove.value = null;
    }
}
</script>

<template>
    <div class="grid gap-5" data-section="people">
        <!-- Loading -->
        <div
            v-if="loading"
            class="flex items-center justify-center gap-2 py-8 type-body-medium text-on-surface-variant"
            role="status"
        >
            <Icon name="progress_activity" :size="20" class="animate-spin" />
            {{ t('common.loading') }}
        </div>

        <!-- Failed to load -->
        <div
            v-else-if="loadError"
            class="flex flex-col items-center gap-3 py-6 text-center"
        >
            <Icon name="error" :size="32" class="text-error" />
            <p class="type-body-large text-on-surface">
                {{ t('sharing.people.loadFailed') }}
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
            <!-- Add someone -->
            <section v-if="!inTrash" class="grid gap-3" data-section="add">
                <p class="type-body-small text-on-surface-variant">
                    {{ t('sharing.people.hint') }}
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative min-w-0 flex-1 basis-56">
                        <Icon
                            name="person_search"
                            :size="20"
                            class="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-on-surface-variant"
                        />
                        <Input
                            v-model="query"
                            type="search"
                            class="ps-10"
                            :placeholder="t('sharing.people.searchPlaceholder')"
                            :aria-label="t('sharing.people.searchPlaceholder')"
                            autocomplete="off"
                            data-input="people-search"
                        />
                    </div>
                    <div
                        class="flex shrink-0 rounded-full border border-outline-variant p-0.5"
                        role="radiogroup"
                        :aria-label="t('sharing.permission')"
                    >
                        <button
                            v-for="option in PERMISSIONS"
                            :key="option.value"
                            type="button"
                            role="radio"
                            class="flex h-9 items-center gap-1.5 rounded-full px-3 type-label-large transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                            :class="
                                permission === option.value
                                    ? 'bg-secondary-container text-on-secondary-container'
                                    : 'text-on-surface-variant hover:bg-on-surface/8'
                            "
                            :aria-checked="permission === option.value"
                            :data-permission="option.value"
                            @click="permission = option.value"
                        >
                            <Icon :name="option.icon" :size="18" />
                            {{
                                t(`sharing.people.permissions.${option.value}`)
                            }}
                        </button>
                    </div>
                </div>

                <ul
                    v-if="offered.length > 0"
                    class="max-h-56 overflow-y-auto rounded-2xl bg-surface-container-low"
                    data-list="candidates"
                >
                    <li v-for="person in offered" :key="person.id">
                        <button
                            type="button"
                            class="flex w-full items-center gap-3 px-3 py-2 text-start transition-colors hover:bg-on-surface/8 focus-visible:bg-on-surface/8 focus-visible:outline-none disabled:opacity-60"
                            :disabled="busy !== null"
                            :data-candidate="person.id"
                            @click="add(person)"
                        >
                            <span
                                class="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary-container type-title-small text-on-primary-container"
                                aria-hidden="true"
                                >{{
                                    personInitial(person.name, person.email)
                                }}</span
                            >
                            <span class="min-w-0 flex-1">
                                <span
                                    class="block truncate type-label-large text-on-surface"
                                    >{{ person.name }}</span
                                >
                                <span
                                    class="block truncate type-body-small text-on-surface-variant"
                                    >{{ person.email }}</span
                                >
                            </span>
                            <Icon
                                name="person_add"
                                :size="20"
                                class="shrink-0 text-primary"
                            />
                        </button>
                    </li>
                </ul>
                <p
                    v-else-if="searched && !searching"
                    class="px-1 type-body-small text-on-surface-variant"
                    data-empty="candidates"
                >
                    {{ t(emptyKey) }}
                </p>
            </section>

            <div
                v-else
                class="flex gap-2 rounded-2xl bg-surface-container px-4 py-3 type-body-small text-on-surface-variant"
                data-notice="in-trash"
            >
                <Icon name="delete" :size="18" class="shrink-0" />
                <span>{{ t('sharing.people.inTrashNotice') }}</span>
            </div>

            <!-- People with access -->
            <section class="grid gap-2" data-section="granted">
                <h3 class="px-1 type-title-small text-primary">
                    {{ t('sharing.people.withAccess', grants.length) }}
                </h3>
                <p
                    v-if="grants.length === 0"
                    class="px-1 type-body-small text-on-surface-variant"
                >
                    {{ t('sharing.people.none') }}
                </p>
                <ul
                    v-else
                    class="overflow-hidden rounded-3xl bg-surface-container-low [&>li+li]:border-t [&>li+li]:border-outline-variant/60"
                    data-list="grants"
                >
                    <li
                        v-for="grant in grants"
                        :key="grant.id"
                        class="flex items-center gap-3 py-2.5 ps-4 pe-2"
                        :data-grant-id="grant.id"
                    >
                        <span
                            class="flex size-9 shrink-0 items-center justify-center rounded-full type-title-small"
                            :class="
                                grant.user.active
                                    ? 'bg-primary-container text-on-primary-container'
                                    : 'bg-surface-container-highest text-on-surface-variant'
                            "
                            aria-hidden="true"
                            >{{
                                personInitial(grant.user.name, grant.user.email)
                            }}</span
                        >
                        <div class="min-w-0 flex-1">
                            <p
                                class="truncate type-label-large text-on-surface"
                            >
                                {{ grant.user.name }}
                            </p>
                            <p
                                class="truncate type-body-small text-on-surface-variant"
                            >
                                {{
                                    grant.user.active
                                        ? grant.user.email
                                        : t('sharing.people.inactive')
                                }}
                            </p>
                        </div>
                        <DropdownMenu>
                            <DropdownMenuTrigger as-child>
                                <Button
                                    variant="tonal"
                                    size="sm"
                                    class="shrink-0"
                                    :disabled="busy === grant.id"
                                    data-action="grant-menu"
                                >
                                    {{
                                        t(
                                            `sharing.people.permissions.${grant.permission}`,
                                        )
                                    }}
                                    <Icon name="arrow_drop_down" :size="18" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                class="z-230 min-w-52"
                            >
                                <DropdownMenuItem
                                    v-for="option in PERMISSIONS"
                                    :key="option.value"
                                    :data-permission="option.value"
                                    @select="change(grant, option.value)"
                                >
                                    <Icon
                                        :name="
                                            grant.permission === option.value
                                                ? 'check'
                                                : option.icon
                                        "
                                        :size="20"
                                    />
                                    {{
                                        t(
                                            `sharing.people.permissions.${option.value}`,
                                        )
                                    }}
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    variant="destructive"
                                    data-action="remove-grant"
                                    @select="confirmRemove = grant"
                                >
                                    <Icon name="person_remove" :size="20" />
                                    {{ t('sharing.people.remove') }}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </li>
                </ul>
                <p class="px-1 type-body-small text-on-surface-variant">
                    {{ t('sharing.people.editHint') }}
                </p>
            </section>
        </template>

        <ShareConfirmModal
            v-if="confirmRemove"
            :title="t('sharing.people.removeTitle')"
            :message="
                t('sharing.people.removeMessage', {
                    name: confirmRemove.user.name,
                    item: fileName,
                })
            "
            :confirm-label="t('sharing.people.remove')"
            :busy="busy === confirmRemove.id"
            @confirm="remove"
            @cancel="confirmRemove = null"
        />
    </div>
</template>
