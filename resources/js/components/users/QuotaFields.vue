<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

/**
 * The personal storage limit of an account: no limit, a size from a short
 * list, or a custom number of GB. `gb` is what the server receives as
 * `quota_gb`: '' for no limit.
 */
const props = defineProps<{
    id: string;
    /** Largest custom value accepted, in GB. */
    max: number;
    /**
     * Server allocation in bytes (0: none). Presets above it are left out;
     * a custom value stays possible (the server checks it).
     */
    allocation?: number;
    error?: string;
}>();

const gb = defineModel<string>('gb', { default: '' });

const { t } = useI18n();

const PRESETS = ['5', '10', '25', '50', '100', '250', '500', '1000'];
const GIB = 1024 ** 3;

const presets = computed(() => {
    const allocation = props.allocation ?? 0;

    return allocation > 0
        ? PRESETS.filter((preset) => Number(preset) * GIB <= allocation)
        : PRESETS;
});

function choiceOf(value: string): string {
    if (value === '') {
        return 'none';
    }

    return presets.value.includes(value) ? value : 'custom';
}

const choice = ref(choiceOf(gb.value));

watch(choice, (value) => {
    if (value === 'none') {
        gb.value = '';
    } else if (value !== 'custom') {
        gb.value = value;
    }
});
</script>

<template>
    <div class="grid gap-2">
        <Label :for="`${props.id}-choice`">{{ t('users.quota.label') }}</Label>
        <Select v-model="choice">
            <SelectTrigger :id="`${props.id}-choice`" class="w-full">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="none">{{
                    t('users.quota.none')
                }}</SelectItem>
                <SelectItem
                    v-for="preset in presets"
                    :key="preset"
                    :value="preset"
                >
                    {{ t('users.quota.gb', { n: preset }) }}
                </SelectItem>
                <SelectItem value="custom">{{
                    t('users.quota.custom')
                }}</SelectItem>
            </SelectContent>
        </Select>

        <div v-if="choice === 'custom'" class="grid gap-2">
            <Label :for="`${props.id}-custom`">{{
                t('users.quota.customLabel')
            }}</Label>
            <Input
                :id="`${props.id}-custom`"
                v-model="gb"
                type="number"
                inputmode="decimal"
                min="0.1"
                step="0.1"
                :max="max"
                :aria-invalid="error ? 'true' : undefined"
            />
        </div>
        <InputError :message="error" />
        <p class="type-body-small text-on-surface-variant">
            {{ t('users.quota.hint') }}
        </p>
    </div>
</template>
