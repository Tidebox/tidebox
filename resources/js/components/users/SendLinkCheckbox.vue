<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';

/** "Send the link by e-mail", with the address it goes to. */
defineProps<{ id: string; address: string }>();

const send = defineModel<boolean>({ required: true });

const { t } = useI18n();
</script>

<template>
    <div class="flex items-start gap-3 text-start" data-send-link>
        <Checkbox
            :id="id"
            class="mt-0.5"
            :model-value="send"
            @update:model-value="(value) => (send = value === true)"
        />
        <div class="grid min-w-0 gap-1">
            <Label :for="id">{{ t('users.send.label') }}</Label>
            <p class="type-body-small break-words text-on-surface-variant">
                {{ t('users.send.to', { address }) }}
            </p>
        </div>
    </div>
</template>
