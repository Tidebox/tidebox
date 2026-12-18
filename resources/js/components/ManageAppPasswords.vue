<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    destroy,
    store,
} from '@/actions/App/Http/Controllers/Settings/AppPasswordsController';
import AppPasswordCreatedDialog from '@/components/AppPasswordCreatedDialog.vue';
import AppPasswordItem from '@/components/AppPasswordItem.vue';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { keepKeysInDialog } from '@/components/ui/dialog/keys';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type {
    AppPassword,
    CreatedAppPassword,
    DavConnection,
} from '@/types/auth';

const props = defineProps<{
    appPasswords: AppPassword[];
    limit: number;
    nameMax: number;
    dav: DavConnection;
}>();

const { t } = useI18n();
const page = usePage();

const atLimit = computed(() => props.appPasswords.length >= props.limit);

// ── Creating ────────────────────────────────────────────────────────────

const showForm = ref(false);
const form = useForm({ name: '' });

function openForm() {
    form.reset();
    form.clearErrors();
    showForm.value = true;
}

function closeForm() {
    showForm.value = false;
    form.reset();
    form.clearErrors();
}

// The dialog stays open while the request runs (Escape, the scrim and the
// close button are ignored meanwhile).
const formOpen = computed({
    get: () => showForm.value,
    set: (open: boolean) => {
        if (open) {
            showForm.value = true;
        } else if (!form.processing) {
            closeForm();
        }
    },
});

function submit() {
    if (form.processing || form.name.trim() === '') {
        return;
    }

    form.post(store.url(), {
        preserveScroll: true,
        onSuccess: (response) => {
            // An expired password confirmation answers with the "confirm
            // your password" page instead: nothing was created.
            if (response.component !== 'settings/Connections') {
                return;
            }

            closeForm();

            // The row exists now; without the flashed secret it is useless.
            if (!present(response.flash)) {
                toast.error(t('connections.appPasswords.lost'));
            }
        },
    });
}

// ── The secret, shown once ──────────────────────────────────────────────

const created = ref<CreatedAppPassword | null>(null);
const createdOpen = ref(false);
// Id of the password whose secret was already put on screen, so the same
// flash is never presented twice.
let presentedId: number | null = null;

function readCreated(flash: unknown): CreatedAppPassword | null {
    if (typeof flash !== 'object' || flash === null) {
        return null;
    }

    const data = (flash as Record<string, unknown>).appPassword;

    if (typeof data !== 'object' || data === null) {
        return null;
    }

    const { id, name, secret } = data as Record<string, unknown>;

    if (typeof id !== 'number' || typeof secret !== 'string' || secret === '') {
        return null;
    }

    return { id, name: typeof name === 'string' ? name : '', secret };
}

/** Open the dialog for a flashed secret. False when the flash carries none. */
function present(flash: unknown): boolean {
    const data = readCreated(flash);

    if (!data) {
        return false;
    }

    if (data.id !== presentedId) {
        presentedId = data.id;
        created.value = data;
        createdOpen.value = true;
    }

    return true;
}

// Also covers the response arriving through a full page load (for example
// when the assets changed while the form was open).
watch(() => page.flash, present, { immediate: true });

let forgetTimer: ReturnType<typeof setTimeout> | undefined;

watch(createdOpen, (open) => {
    clearTimeout(forgetTimer);

    if (open) {
        return;
    }

    // Forget the secret: drop it from the page object when it is the only
    // flashed value, and from this component once the dialog has finished
    // closing (it still shows the text while it fades out).
    const flash = page.flash as Record<string, unknown> | undefined;

    if (flash && 'appPassword' in flash && Object.keys(flash).length === 1) {
        router.flash(() => ({}));
    }

    forgetTimer = setTimeout(() => {
        if (!createdOpen.value) {
            created.value = null;
        }
    }, 400);
});

onBeforeUnmount(() => clearTimeout(forgetTimer));

// ── Revoking ────────────────────────────────────────────────────────────

function handleRevoke(id: number, onDone: () => void) {
    router.delete(destroy.url(id), {
        preserveScroll: true,
        onFinish: onDone,
    });
}
</script>

<template>
    <div class="grid gap-2">
        <SettingsSection
            :title="t('connections.appPasswords.title')"
            :description="t('connections.appPasswords.description')"
        >
            <template v-if="!atLimit" #action>
                <Button
                    variant="tonal"
                    size="sm"
                    data-test="app-password-add"
                    @click="openForm"
                >
                    <Icon name="add" :size="18" />
                    {{ t('connections.appPasswords.add') }}
                </Button>
            </template>

            <template v-if="appPasswords.length">
                <AppPasswordItem
                    v-for="appPassword in appPasswords"
                    :key="appPassword.id"
                    :app-password="appPassword"
                    @remove="handleRevoke"
                />
            </template>

            <div
                v-else
                class="flex flex-col items-center px-6 py-8 text-center"
            >
                <span
                    class="mb-4 flex size-14 items-center justify-center rounded-2xl bg-surface-container-high text-on-surface-variant"
                >
                    <Icon name="key" :size="28" />
                </span>
                <p class="type-title-small text-on-surface">
                    {{ t('connections.appPasswords.emptyTitle') }}
                </p>
                <p
                    class="mt-1 max-w-sm type-body-medium text-on-surface-variant"
                >
                    {{ t('connections.appPasswords.emptyText') }}
                </p>
            </div>
        </SettingsSection>

        <div class="grid gap-2 px-4 type-body-small text-on-surface-variant">
            <p v-if="atLimit" data-test="app-password-limit">
                {{ t('connections.appPasswords.limitReached', { max: limit }) }}
            </p>
            <p v-else-if="appPasswords.length">
                {{
                    t('connections.appPasswords.count', {
                        count: appPasswords.length,
                        max: limit,
                    })
                }}
            </p>
            <p class="flex gap-2">
                <Icon name="info" :size="16" class="mt-px shrink-0" />
                <span>{{ t('connections.appPasswords.independent') }}</span>
            </p>
        </div>

        <Dialog v-model:open="formOpen">
            <DialogContent
                class="sm:max-w-[30rem]"
                data-dialog="app-password-new"
                @keydown="keepKeysInDialog"
            >
                <form
                    class="grid gap-6"
                    data-test="app-password-form"
                    @submit.prevent="submit"
                >
                    <DialogHeader
                        class="flex-row items-center gap-4 text-start"
                    >
                        <span
                            class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
                            aria-hidden="true"
                        >
                            <Icon name="key" :size="24" />
                        </span>
                        <div class="grid min-w-0 gap-1">
                            <DialogTitle>
                                {{ t('connections.appPasswords.add') }}
                            </DialogTitle>
                            <DialogDescription>
                                {{ t('connections.appPasswords.form.help') }}
                            </DialogDescription>
                        </div>
                    </DialogHeader>

                    <div class="grid gap-2">
                        <Label for="app-password-name">
                            {{ t('connections.appPasswords.form.label') }}
                        </Label>
                        <Input
                            id="app-password-name"
                            v-model="form.name"
                            type="text"
                            name="name"
                            autocomplete="off"
                            :maxlength="nameMax"
                            :placeholder="
                                t('connections.appPasswords.form.placeholder')
                            "
                            :aria-invalid="
                                form.errors.name ? 'true' : undefined
                            "
                        />
                        <InputError :message="form.errors.name" />
                    </div>

                    <DialogFooter>
                        <DialogClose as-child>
                            <Button
                                type="button"
                                variant="text"
                                :disabled="form.processing"
                            >
                                {{ t('connections.appPasswords.form.cancel') }}
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            :disabled="
                                form.processing || form.name.trim() === ''
                            "
                            data-test="app-password-submit"
                        >
                            {{
                                form.processing
                                    ? t(
                                          'connections.appPasswords.form.submitting',
                                      )
                                    : t('connections.appPasswords.form.submit')
                            }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <AppPasswordCreatedDialog
            v-model:open="createdOpen"
            :created="created"
            :dav="dav"
        />
    </div>
</template>
