<script setup lang="ts">
import axios from 'axios';
import { onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { archives as archivesRoute } from '@/actions/App/Http/Controllers/Settings/ImportsController';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    keepKeysInDialog,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { formatBytes, formatDate } from '@/composables/useFormat';
import { failureCode, reasonKey } from './reasons';
import type { Archive } from './types';

/** Choose among the ZIP files that are in Tidebox already, wherever they are. */
const props = defineProps<{ chosen: string[] }>();

const emit = defineEmits<{ pick: [archives: Archive[]] }>();

const open = defineModel<boolean>('open', { default: false });

const { t } = useI18n();

const search = ref('');
const archives = ref<Archive[]>([]);
/** What is ticked, also when a search hides it. */
const ticked = ref(new Map<string, Archive>());
const busy = ref(false);
const error = ref<string | null>(null);

let timer: ReturnType<typeof setTimeout> | undefined;
let asked = 0;

async function load(): Promise<void> {
    const mine = ++asked;

    busy.value = true;
    error.value = null;

    try {
        const { data } = await axios.get<{ archives: Archive[] }>(
            archivesRoute.url({
                query: search.value.trim() ? { q: search.value.trim() } : {},
            }),
        );

        if (mine === asked) {
            archives.value = data.archives.filter(
                (archive) => !props.chosen.includes(archive.id),
            );
        }
    } catch (failure) {
        if (mine === asked) {
            error.value = failureCode(failure);
        }
    } finally {
        if (mine === asked) {
            busy.value = false;
        }
    }
}

watch(open, (isOpen) => {
    clearTimeout(timer);

    if (isOpen) {
        search.value = '';
        archives.value = [];
        ticked.value = new Map();
        void load();
    } else {
        asked++;
    }
});

watch(search, () => {
    clearTimeout(timer);

    if (open.value) {
        timer = setTimeout(load, 250);
    }
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    asked++;
});

function tick(archive: Archive, on: boolean): void {
    const next = new Map(ticked.value);

    if (on) {
        next.set(archive.id, archive);
    } else {
        next.delete(archive.id);
    }

    ticked.value = next;
}

function add(): void {
    emit('pick', [...ticked.value.values()]);
    open.value = false;
}

function about(archive: Archive): string {
    return [
        formatBytes(archive.size),
        formatDate(archive.modified_at),
        archive.folder,
    ]
        .filter((part) => part !== '')
        .join(' · ');
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="flex max-h-[min(44rem,calc(100dvh-4rem))] flex-col sm:max-w-[36rem]"
            data-import-pick
            @keydown="keepKeysInDialog"
        >
            <DialogHeader>
                <DialogTitle>{{ t('import.pick.title') }}</DialogTitle>
                <DialogDescription>{{
                    t('import.pick.description')
                }}</DialogDescription>
            </DialogHeader>
            <Input
                v-model="search"
                type="search"
                :placeholder="t('import.pick.search')"
                :aria-label="t('import.pick.search')"
            />
            <div class="-mx-2 min-h-32 flex-1 overflow-y-auto px-2">
                <ul v-if="archives.length" class="grid gap-1">
                    <li v-for="archive in archives" :key="archive.id">
                        <label
                            class="flex cursor-pointer items-center gap-4 rounded-2xl px-3 py-2.5 transition-colors hover:bg-on-surface/8"
                        >
                            <Checkbox
                                :model-value="ticked.has(archive.id)"
                                @update:model-value="
                                    (on) => tick(archive, on === true)
                                "
                            />
                            <span class="grid min-w-0 flex-1">
                                <span
                                    class="type-body-large wrap-anywhere text-on-surface"
                                    >{{ archive.name }}</span
                                >
                                <span
                                    class="type-body-small wrap-anywhere text-on-surface-variant"
                                    >{{ about(archive) }}</span
                                >
                            </span>
                        </label>
                    </li>
                </ul>
                <p
                    v-else
                    class="py-3 type-body-medium"
                    :class="error ? 'text-error' : 'text-on-surface-variant'"
                    role="status"
                >
                    {{
                        busy
                            ? t('common.loading')
                            : error
                              ? t(reasonKey(error))
                              : search.trim()
                                ? t('import.pick.noMatch')
                                : t('import.pick.empty')
                    }}
                </p>
            </div>
            <DialogFooter>
                <DialogClose as-child>
                    <Button variant="text">{{ t('common.cancel') }}</Button>
                </DialogClose>
                <Button
                    :disabled="ticked.size === 0"
                    data-action="pick-archives"
                    @click="add"
                >
                    {{
                        ticked.size
                            ? t(
                                  'import.pick.add',
                                  { n: ticked.size },
                                  ticked.size,
                              )
                            : t('import.pick.addNone')
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
