<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { index as searchAction } from '@/actions/App/Http/Controllers/Photos/PhotoSearchController';
import Icon from '@/components/Icon.vue';

/**
 * The field that searches photos by what they show (ML task "clip"):
 * submitting opens the results page of the gallery.
 */
const props = withDefaults(
    defineProps<{
        initial?: string;
        autofocus?: boolean;
    }>(),
    { initial: '', autofocus: false },
);

const { t } = useI18n();
const text = ref(props.initial);
const input = ref<HTMLInputElement | null>(null);

onMounted(() => {
    if (props.autofocus) {
        input.value?.focus();
    }
});

function submit(): void {
    const q = text.value.trim();

    if (q === '') {
        input.value?.focus();

        return;
    }

    input.value?.blur();
    router.get(searchAction.url(), { q });
}

function clear(): void {
    text.value = '';
    input.value?.focus();
}
</script>

<template>
    <form
        role="search"
        class="flex h-11 items-center gap-2 rounded-full bg-surface-container-high ps-4 pe-1.5 transition-shadow focus-within:ring-2 focus-within:ring-primary"
        data-photo-search
        @submit.prevent="submit"
    >
        <Icon
            name="image_search"
            :size="20"
            class="shrink-0 text-on-surface-variant"
        />
        <input
            ref="input"
            v-model="text"
            type="search"
            enterkeyhint="search"
            maxlength="200"
            class="min-w-0 flex-1 bg-transparent type-body-large text-on-surface outline-none placeholder:text-on-surface-variant [&::-webkit-search-cancel-button]:hidden"
            :placeholder="t('gallery.search.placeholder')"
            :aria-label="t('gallery.search.label')"
        />
        <button
            v-if="text !== ''"
            type="button"
            class="flex size-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant transition-colors hover:bg-on-surface/8"
            :aria-label="t('gallery.search.clear')"
            @click="clear"
        >
            <Icon name="close" :size="18" />
        </button>
    </form>
</template>
