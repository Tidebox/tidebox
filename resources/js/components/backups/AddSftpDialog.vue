<script setup lang="ts">
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    scan,
    store as storeDestination,
} from '@/actions/App/Http/Controllers/Settings/BackupDestinationsController';
import Icon from '@/components/Icon.vue';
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
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import BackupErrorNote from './BackupErrorNote.vue';
import CopyLine from './CopyLine.vue';
import { actionError } from './errors';
import type { ActionError, AddedDestination } from './types';

/**
 * Add another server over SFTP, in two steps: where it is, then its host
 * key to compare and the line for its authorized_keys. Nothing is saved
 * before "Connect" works.
 */
const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ added: [result: AddedDestination] }>();

const { t } = useI18n();

interface ScanResult {
    token: string;
    user: string;
    host: string;
    port: number;
    path: string;
    fingerprints: string[];
    public_key: string;
}

const step = ref<'where' | 'key'>('where');
const user = ref('');
const host = ref('');
const port = ref('22');
const path = ref('');
const name = ref('');
const busy = ref(false);
const error = ref<ActionError | null>(null);
const found = ref<ScanResult | null>(null);
const confirmed = ref(false);

watch(open, (value) => {
    if (value) {
        step.value = 'where';
        error.value = null;
        found.value = null;
        confirmed.value = false;
    }
});

const canLook = computed(
    () =>
        user.value.trim() !== '' &&
        host.value.trim() !== '' &&
        path.value.trim() !== '' &&
        /^\d{1,5}$/.test(port.value.trim()),
);

async function look(): Promise<void> {
    if (busy.value || !canLook.value) {
        return;
    }

    busy.value = true;
    error.value = null;

    try {
        const response = await axios.post<ScanResult>(scan.url(), {
            user: user.value.trim(),
            host: host.value.trim(),
            port: Number(port.value.trim()),
            path: path.value.trim(),
        });

        found.value = response.data;
        confirmed.value = false;
        step.value = 'key';
    } catch (failure) {
        error.value = actionError(failure);
    } finally {
        busy.value = false;
    }
}

async function connect(): Promise<void> {
    if (busy.value || !found.value || !confirmed.value) {
        return;
    }

    busy.value = true;
    error.value = null;

    try {
        const response = await axios.post<AddedDestination>(
            storeDestination.url(),
            {
                kind: 'sftp',
                token: found.value.token,
                name: name.value.trim() || null,
            },
        );

        open.value = false;
        emit('added', response.data);
    } catch (failure) {
        const problem = actionError(failure);

        // The host key read earlier is gone: read it again.
        if (problem.code === 'expired') {
            step.value = 'where';
        }

        error.value = problem;
    } finally {
        busy.value = false;
    }
}

function back(): void {
    step.value = 'where';
    error.value = null;
}

const hostKeyCommand = 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[92dvh] overflow-y-auto sm:max-w-[36rem]"
            data-backup-dialog="sftp"
            :data-step="step"
        >
            <form
                class="grid gap-6"
                @submit.prevent="step === 'where' ? look() : connect()"
            >
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="dns" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{ t('backup.sftp.title') }}</DialogTitle>
                        <DialogDescription>
                            {{
                                step === 'where'
                                    ? t('backup.sftp.description')
                                    : t('backup.sftp.keyDescription')
                            }}
                        </DialogDescription>
                    </div>
                </DialogHeader>

                <!-- 1. Where the other server is -->
                <div v-if="step === 'where'" class="grid gap-4">
                    <div class="grid gap-4 sm:grid-cols-[1fr_7rem]">
                        <div class="grid gap-2">
                            <Label for="sftp-host">{{
                                t('backup.sftp.host')
                            }}</Label>
                            <Input
                                id="sftp-host"
                                v-model="host"
                                autocomplete="off"
                                spellcheck="false"
                                :placeholder="t('backup.sftp.hostPlaceholder')"
                                required
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="sftp-port">{{
                                t('backup.sftp.port')
                            }}</Label>
                            <Input
                                id="sftp-port"
                                v-model="port"
                                inputmode="numeric"
                                autocomplete="off"
                                required
                            />
                        </div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="sftp-user">{{
                            t('backup.sftp.user')
                        }}</Label>
                        <Input
                            id="sftp-user"
                            v-model="user"
                            autocomplete="off"
                            spellcheck="false"
                            :placeholder="t('backup.sftp.userPlaceholder')"
                            required
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="sftp-path">{{
                            t('backup.sftp.path')
                        }}</Label>
                        <Input
                            id="sftp-path"
                            v-model="path"
                            autocomplete="off"
                            spellcheck="false"
                            :placeholder="t('backup.sftp.pathPlaceholder')"
                            aria-describedby="sftp-path-hint"
                            required
                        />
                        <p
                            id="sftp-path-hint"
                            class="type-body-small text-on-surface-variant"
                        >
                            {{ t('backup.sftp.pathHint') }}
                        </p>
                    </div>
                    <div class="grid gap-2">
                        <Label for="sftp-name">{{
                            t('backup.fields.name')
                        }}</Label>
                        <Input
                            id="sftp-name"
                            v-model="name"
                            maxlength="120"
                            autocomplete="off"
                            :placeholder="
                                host.trim() || t('backup.sftp.namePlaceholder')
                            "
                        />
                    </div>
                </div>

                <!-- 2. Its host key, and the line for its authorized_keys -->
                <div v-else-if="found" class="grid gap-5">
                    <div class="grid gap-2">
                        <p class="type-title-small text-on-surface">
                            {{
                                t('backup.sftp.fingerprint', {
                                    host: `${found.host}:${found.port}`,
                                })
                            }}
                        </p>
                        <ul class="grid gap-1" data-fingerprints>
                            <li
                                v-for="print in found.fingerprints"
                                :key="print"
                                class="rounded-2xl bg-surface-container-highest px-4 py-2 type-body-small font-mono break-all text-on-surface"
                            >
                                {{ print }}
                            </li>
                        </ul>
                        <p class="type-body-small text-on-surface-variant">
                            {{ t('backup.sftp.fingerprintHint') }}
                        </p>
                        <CopyLine :text="hostKeyCommand" />
                    </div>
                    <div class="grid gap-2">
                        <p class="type-title-small text-on-surface">
                            {{
                                t('backup.sftp.authorizedKeys', {
                                    user: found.user,
                                    host: found.host,
                                })
                            }}
                        </p>
                        <CopyLine
                            :text="found.public_key"
                            :label="t('backup.sftp.publicKey')"
                        />
                        <p class="type-body-small text-on-surface-variant">
                            {{ t('backup.sftp.authorizedKeysHint') }}
                        </p>
                    </div>
                    <div
                        class="flex items-start gap-3 rounded-2xl bg-surface-container-high px-4 py-3"
                    >
                        <Checkbox
                            id="sftp-confirm"
                            class="mt-0.5"
                            :model-value="confirmed"
                            data-confirm-key
                            @update:model-value="
                                (value) => (confirmed = value === true)
                            "
                        />
                        <Label
                            for="sftp-confirm"
                            class="cursor-pointer type-body-medium text-on-surface"
                        >
                            {{ t('backup.sftp.confirm') }}
                        </Label>
                    </div>
                </div>

                <BackupErrorNote
                    v-if="error"
                    :code="error.code"
                    :message="error.message"
                />

                <DialogFooter>
                    <Button
                        v-if="step === 'key'"
                        type="button"
                        variant="text"
                        class="sm:me-auto"
                        :disabled="busy"
                        @click="back"
                    >
                        {{ t('backup.back') }}
                    </Button>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        v-if="step === 'where'"
                        type="submit"
                        :disabled="busy || !canLook"
                        data-action="sftp-look"
                    >
                        <Icon
                            :name="busy ? 'progress_activity' : 'arrow_forward'"
                            :size="18"
                            :class="{ 'animate-spin': busy }"
                        />
                        {{
                            busy
                                ? t('backup.sftp.looking')
                                : t('backup.sftp.look')
                        }}
                    </Button>
                    <Button
                        v-else
                        type="submit"
                        :disabled="busy || !confirmed"
                        data-action="sftp-connect"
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
