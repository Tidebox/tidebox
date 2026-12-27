<script setup lang="ts">
import axios from 'axios';
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { entries as entriesRoute } from '@/actions/App/Http/Controllers/Settings/ImportsController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { failureCode, reasonKey } from './reasons';
import type { EntryList, ListedEntry } from './types';

/**
 * The files behind a number: which ones were not imported and why, or
 * which photos came without information.
 */
const props = defineProps<{
    importId: string;
    list: EntryList;
    title: string;
    description: string;
}>();

const open = defineModel<boolean>('open', { default: false });

const { t } = useI18n();

const items = ref<ListedEntry[]>([]);
const more = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);
/** Counts the openings: an answer for an earlier one is dropped. */
let opening = 0;

async function load(): Promise<void> {
    const mine = opening;

    busy.value = true;
    error.value = null;

    try {
        const { data } = await axios.get<{
            items: ListedEntry[];
            more: boolean;
        }>(
            entriesRoute.url(props.importId, {
                query: { list: props.list, offset: items.value.length },
            }),
        );

        if (mine === opening) {
            items.value = [...items.value, ...data.items];
            more.value = data.more;
        }
    } catch (failure) {
        if (mine === opening) {
            error.value = failureCode(failure);
        }
    } finally {
        if (mine === opening) {
            busy.value = false;
        }
    }
}

watch(
    open,
    (isOpen) => {
        opening++;

        if (isOpen) {
            items.value = [];
            more.value = false;
            void load();
        }
    },
    { immediate: true },
);

function folderOf(path: string): string {
    return path.split('/').slice(0, -1).join(' / ');
}

function nameOf(path: string): string {
    return path.split('/').pop() ?? path;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="flex max-h-[min(44rem,calc(100dvh-4rem))] flex-col sm:max-w-[36rem]"
            data-import-entries
            :data-list="list"
        >
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>
            <div
                class="-mx-2 min-h-24 flex-1 overflow-y-auto px-2"
                tabindex="0"
                role="group"
                :aria-label="title"
                :aria-busy="busy"
            >
                <ul class="grid gap-3">
                    <li v-for="item in items" :key="item.id" class="grid">
                        <span
                            class="type-body-large wrap-anywhere text-on-surface"
                            >{{ nameOf(item.path) }}</span
                        >
                        <span
                            v-if="list === 'failed'"
                            class="type-body-medium text-on-surface"
                            >{{ t(reasonKey(item.code)) }}</span
                        >
                        <span
                            class="type-body-small wrap-anywhere text-on-surface-variant"
                            >{{
                                [folderOf(item.path), item.archive]
                                    .filter((part) => part !== '')
                                    .join(' · ')
                            }}</span
                        >
                    </li>
                </ul>
                <p
                    v-if="busy"
                    class="py-3 type-body-medium text-on-surface-variant"
                    role="status"
                >
                    {{ t('common.loading') }}
                </p>
                <p
                    v-else-if="error"
                    class="py-3 type-body-medium text-error"
                    role="alert"
                >
                    {{ t(reasonKey(error)) }}
                </p>
                <p
                    v-else-if="items.length === 0"
                    class="py-3 type-body-medium text-on-surface-variant"
                >
                    {{ t('import.entries.gone') }}
                </p>
                <Button
                    v-if="(more || error) && !busy"
                    variant="text"
                    class="mt-2"
                    data-action="more-entries"
                    @click="load"
                >
                    {{
                        error
                            ? t('import.entries.retry')
                            : t('import.entries.more')
                    }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>
