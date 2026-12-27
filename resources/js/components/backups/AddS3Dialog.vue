<script setup lang="ts">
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { store as storeDestination } from '@/actions/App/Http/Controllers/Settings/BackupDestinationsController';
import Icon from '@/components/Icon.vue';
import PasswordInput from '@/components/PasswordInput.vue';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import BackupErrorNote from './BackupErrorNote.vue';
import { actionError } from './errors';
import type { ActionError, AddedDestination } from './types';

/** Add S3-compatible storage. Saved only once Tidebox could write there. */
const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ added: [result: AddedDestination] }>();

const { t } = useI18n();

const endpoint = ref('');
const bucket = ref('');
const prefix = ref('');
const region = ref('');
const accessKey = ref('');
const secretKey = ref('');
const name = ref('');
const busy = ref(false);
const error = ref<ActionError | null>(null);

watch(open, (value) => {
    if (value) {
        error.value = null;
        secretKey.value = '';
    }
});

const ready = computed(
    () =>
        endpoint.value.trim() !== '' &&
        bucket.value.trim() !== '' &&
        accessKey.value.trim() !== '' &&
        secretKey.value !== '',
);

async function connect(): Promise<void> {
    if (busy.value || !ready.value) {
        return;
    }

    busy.value = true;
    error.value = null;

    try {
        const response = await axios.post<AddedDestination>(
            storeDestination.url(),
            {
                kind: 's3',
                endpoint: endpoint.value.trim(),
                bucket: bucket.value.trim(),
                prefix: prefix.value.trim() || null,
                region: region.value.trim() || null,
                access_key: accessKey.value.trim(),
                secret_key: secretKey.value,
                name: name.value.trim() || null,
            },
        );

        secretKey.value = '';
        open.value = false;
        emit('added', response.data);
    } catch (failure) {
        error.value = actionError(failure);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[92dvh] overflow-y-auto sm:max-w-[36rem]"
            data-backup-dialog="s3"
        >
            <form class="grid gap-6" @submit.prevent="connect">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="cloud" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{ t('backup.s3.title') }}</DialogTitle>
                        <DialogDescription>
                            {{ t('backup.s3.description') }}
                        </DialogDescription>
                    </div>
                </DialogHeader>

                <div class="grid gap-4">
                    <div class="grid gap-2">
                        <Label for="s3-endpoint">{{
                            t('backup.s3.endpoint')
                        }}</Label>
                        <Input
                            id="s3-endpoint"
                            v-model="endpoint"
                            type="url"
                            inputmode="url"
                            autocomplete="off"
                            spellcheck="false"
                            :placeholder="t('backup.s3.endpointPlaceholder')"
                            required
                        />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="s3-bucket">{{
                                t('backup.s3.bucket')
                            }}</Label>
                            <Input
                                id="s3-bucket"
                                v-model="bucket"
                                autocomplete="off"
                                spellcheck="false"
                                required
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="s3-prefix">{{
                                t('backup.s3.prefix')
                            }}</Label>
                            <Input
                                id="s3-prefix"
                                v-model="prefix"
                                autocomplete="off"
                                spellcheck="false"
                                :placeholder="t('backup.s3.prefixPlaceholder')"
                            />
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="s3-region">{{
                            t('backup.s3.region')
                        }}</Label>
                        <Input
                            id="s3-region"
                            v-model="region"
                            autocomplete="off"
                            spellcheck="false"
                            aria-describedby="s3-region-hint"
                        />
                        <p
                            id="s3-region-hint"
                            class="type-body-small text-on-surface-variant"
                        >
                            {{ t('backup.s3.regionHint') }}
                        </p>
                    </div>
                    <div class="grid gap-2">
                        <Label for="s3-access">{{
                            t('backup.s3.accessKey')
                        }}</Label>
                        <Input
                            id="s3-access"
                            v-model="accessKey"
                            autocomplete="off"
                            spellcheck="false"
                            required
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="s3-secret">{{
                            t('backup.s3.secretKey')
                        }}</Label>
                        <PasswordInput
                            id="s3-secret"
                            v-model="secretKey"
                            autocomplete="new-password"
                            aria-describedby="s3-secret-hint"
                            required
                        />
                        <p
                            id="s3-secret-hint"
                            class="type-body-small text-on-surface-variant"
                        >
                            {{ t('backup.s3.secretHint') }}
                        </p>
                    </div>
                    <div class="grid gap-2">
                        <Label for="s3-name">{{
                            t('backup.fields.name')
                        }}</Label>
                        <Input
                            id="s3-name"
                            v-model="name"
                            maxlength="120"
                            autocomplete="off"
                            :placeholder="
                                bucket.trim() || t('backup.s3.namePlaceholder')
                            "
                        />
                    </div>
                </div>

                <BackupErrorNote
                    v-if="error"
                    :code="error.code"
                    :message="error.message"
                />

                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="busy || !ready"
                        data-action="s3-connect"
                    >
                        <Icon
                            :name="busy ? 'progress_activity' : 'link'"
                            :size="18"
                            :class="{ 'animate-spin': busy }"
                        />
                        {{
                            busy ? t('backup.connecting') : t('backup.connect')
                        }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
