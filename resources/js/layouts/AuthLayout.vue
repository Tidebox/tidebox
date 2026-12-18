<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AuthLayout from '@/layouts/auth/AuthSimpleLayout.vue';

// The auth pages declare their heading in `defineOptions({ layout })`,
// which runs once at module load where no translator exists yet, and in
// `setLayoutProps()` calls. Both pass an i18n key (e.g. 'auth.login.title'):
// it is translated here, reactively, so the heading follows a language
// switch. A value that is not a key is shown as it is.
const { title = '', description = '' } = defineProps<{
    title?: string;
    description?: string;
}>();

const { t, te } = useI18n();

function translate(value: string): string {
    return value !== '' && te(value, 'en') ? t(value) : value;
}

const translatedTitle = computed(() => translate(title));
const translatedDescription = computed(() => translate(description));
</script>

<template>
    <AuthLayout :title="translatedTitle" :description="translatedDescription">
        <slot />
    </AuthLayout>
</template>
