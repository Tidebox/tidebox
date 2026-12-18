<script setup lang="ts">
import { ref, useTemplateRef } from 'vue';
import type { HTMLAttributes } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

defineOptions({ inheritAttrs: false });

const props = defineProps<{
    class?: HTMLAttributes['class'];
}>();

const { t } = useI18n();

const showPassword = ref(false);
const inputRef = useTemplateRef('inputRef');

defineExpose({
    $el: inputRef,
    focus: () => inputRef.value?.$el?.focus(),
});
</script>

<template>
    <div class="relative">
        <Input
            ref="inputRef"
            :type="showPassword ? 'text' : 'password'"
            :class="cn('pr-10', props.class)"
            v-bind="$attrs"
        />
        <button
            type="button"
            @click="showPassword = !showPassword"
            class="absolute inset-y-0 end-0 flex items-center rounded-e-sm px-3 text-on-surface-variant transition-colors hover:text-on-surface focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
            :aria-label="
                showPassword ? t('auth.password.hide') : t('auth.password.show')
            "
            :title="
                showPassword ? t('auth.password.hide') : t('auth.password.show')
            "
            :aria-pressed="showPassword"
            :tabindex="-1"
        >
            <Icon
                :name="showPassword ? 'visibility_off' : 'visibility'"
                :size="18"
            />
        </button>
    </div>
</template>
