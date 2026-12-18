<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';

type Props = {
    /** Messages already in the reader's language. */
    errors: string[];
    /** Heading; defaults to a translated "Something went wrong." */
    title?: string;
};

const props = defineProps<Props>();

const { t } = useI18n();

const heading = computed(() => props.title || t('auth.alert.title'));

const uniqueErrors = computed(() =>
    Array.from(new Set(props.errors.filter((error) => error !== ''))),
);
</script>

<template>
    <!-- The alert grid reserves the icon column only for an <svg> child;
         the Material Symbols glyph is a <span>, so the column is set here. -->
    <Alert
        variant="destructive"
        class="grid-cols-[calc(var(--spacing)*4)_1fr] gap-x-3"
    >
        <Icon name="error" :size="16" class="translate-y-0.5 leading-none" />
        <AlertTitle>{{ heading }}</AlertTitle>
        <AlertDescription v-if="uniqueErrors.length">
            <ul class="list-inside list-disc text-sm">
                <li v-for="(error, index) in uniqueErrors" :key="index">
                    {{ error }}
                </li>
            </ul>
        </AlertDescription>
    </Alert>
</template>
