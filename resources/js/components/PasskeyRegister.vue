<script setup lang="ts">
import { usePasskeyRegister } from '@laravel/passkeys/vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { passkeyErrorMessage } from '@/lib/passkeyErrors';

const emit = defineEmits<{
    success: [];
}>();

const { t } = useI18n();

// The server accepts names up to 255 characters.
const NAME_MAX = 255;

// Order matters: Edge and Opera also announce "Chrome", Chrome announces
// "Safari", iPhone/iPad announce "Mac OS X".
const BROWSERS: [RegExp, string][] = [
    [/Edg(e|A|iOS)?\//, 'Edge'],
    [/OPR\/|Opera/, 'Opera'],
    [/Firefox\/|FxiOS\//, 'Firefox'],
    [/Chrome\/|CriOS\//, 'Chrome'],
    [/Safari\//, 'Safari'],
];

const SYSTEMS: [RegExp, string][] = [
    [/iPhone/, 'iPhone'],
    [/iPad/, 'iPad'],
    [/Android/, 'Android'],
    [/Windows/, 'Windows'],
    [/Mac OS X|Macintosh/, 'Mac'],
    [/CrOS/, 'ChromeOS'],
    [/Linux/, 'Linux'],
];

function detect(list: [RegExp, string][], ua: string): string | undefined {
    return list.find(([pattern]) => pattern.test(ua))?.[1];
}

function defaultPasskeyName(): string {
    if (typeof navigator === 'undefined') {
        return '';
    }

    const ua = navigator.userAgent;
    const browser = detect(BROWSERS, ua);
    const os = detect(SYSTEMS, ua);

    if (browser && os) {
        return t('auth.passkeys.defaultName', { browser, os });
    }

    return browser ?? os ?? '';
}

const name = ref('');
const showForm = ref(false);

const { register, isLoading, error, errorInstance, isSupported } =
    usePasskeyRegister({
        onSuccess: () => {
            name.value = '';
            showForm.value = false;
            emit('success');
        },
    });

const errorMessage = computed(() =>
    passkeyErrorMessage(errorInstance.value, error.value, t),
);

const trimmedName = computed(() => name.value.trim());

const openForm = () => {
    name.value = defaultPasskeyName();
    showForm.value = true;
};

const handleSubmit = async () => {
    if (trimmedName.value === '' || isLoading.value) {
        return;
    }

    await register(trimmedName.value.slice(0, NAME_MAX));
};

const handleCancel = () => {
    showForm.value = false;
    name.value = '';
};
</script>

<template>
    <div v-if="!isSupported" class="type-body-medium text-on-surface-variant">
        {{ t('auth.passkeys.notSupported') }}
    </div>

    <Button
        v-else-if="!showForm"
        variant="text"
        class="-ms-3"
        @click="openForm"
    >
        <Icon name="add" :size="16" />
        {{ t('auth.passkeys.add') }}
    </Button>

    <form v-else @submit.prevent="handleSubmit" class="grid gap-4">
        <div class="grid gap-2">
            <Label for="passkey-name">{{ t('auth.passkeys.nameLabel') }}</Label>
            <Input
                id="passkey-name"
                type="text"
                v-model="name"
                :maxlength="NAME_MAX"
                :placeholder="t('auth.passkeys.namePlaceholder')"
                autocomplete="off"
                autofocus
            />
            <p class="type-body-small text-on-surface-variant">
                {{ t('auth.passkeys.nameHint') }}
            </p>
        </div>

        <InputError v-if="errorMessage" :message="errorMessage" />

        <div class="flex flex-wrap gap-2">
            <Button type="submit" :disabled="isLoading || trimmedName === ''">
                {{
                    isLoading
                        ? t('auth.passkeys.registering')
                        : t('auth.passkeys.register')
                }}
            </Button>
            <Button
                type="button"
                variant="ghost"
                :disabled="isLoading"
                @click="handleCancel"
            >
                {{ t('auth.passkeys.cancel') }}
            </Button>
        </div>
    </form>
</template>
