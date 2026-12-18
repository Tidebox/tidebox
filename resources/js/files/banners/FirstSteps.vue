<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 5,
    views: ['files'],
};
</script>

<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { dismissFirstSteps } from '@/actions/App/Http/Controllers/Onboarding/WelcomeController';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { index as connections } from '@/routes/app-passwords';
import { edit as security } from '@/routes/security';

/**
 * "First steps" after the first-run wizard: upload files, pair the phone,
 * connect a computer, protect the sign-in. The server ticks what is done
 * (shared prop firstSteps, App\Services\FirstSteps) and stops sending it
 * once everything is done or the notice is closed. Shown at the root of
 * the user's own files only: never inside a folder, nor one someone shared.
 */
type Steps = {
    files: boolean;
    phone: boolean;
    computer: boolean;
    security: boolean;
};

const { t } = useI18n();
const page = usePage();
const files = useFileContext();

const fileInput = ref<HTMLInputElement | null>(null);
const closing = ref(false);

const steps = computed<Steps | null>(() => {
    const value = page.props.firstSteps as Partial<Steps> | null | undefined;

    if (!value || typeof value !== 'object' || files.folder.value !== null) {
        return null;
    }

    return {
        files: value.files === true,
        phone: value.phone === true,
        computer: value.computer === true,
        security: value.security === true,
    };
});

const items = computed(() => {
    const s = steps.value;

    if (!s) {
        return [];
    }

    return [
        { key: 'files', icon: 'upload_file', done: s.files, href: null },
        {
            key: 'phone',
            icon: 'smartphone',
            done: s.phone,
            href: connections.url(),
        },
        {
            key: 'computer',
            icon: 'computer',
            done: s.computer,
            href: connections.url(),
        },
        {
            key: 'security',
            icon: 'passkey',
            done: s.security,
            href: security.url(),
        },
    ] as const;
});

const doneCount = computed(
    () => items.value.filter((item) => item.done).length,
);

function onPick(event: Event): void {
    const input = event.target as HTMLInputElement;
    const picked = Array.from(input.files ?? []);
    input.value = '';

    if (picked.length) {
        files.upload(picked);
    }
}

function close(): void {
    router.post(
        dismissFirstSteps.url(),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (closing.value = true),
            onFinish: () => (closing.value = false),
        },
    );
}
</script>

<template>
    <section
        v-if="steps"
        class="mb-4 rounded-3xl bg-surface-container-low px-4 py-4 sm:px-5"
        data-banner="first-steps"
        :aria-label="t('onboarding.firstSteps.title')"
    >
        <div class="mb-3 flex items-start gap-3">
            <div class="min-w-0 flex-1">
                <p class="type-title-small text-on-surface">
                    {{ t('onboarding.firstSteps.title') }}
                </p>
                <p class="type-body-small text-on-surface-variant">
                    {{
                        t('onboarding.firstSteps.progress', {
                            done: doneCount,
                            total: items.length,
                        })
                    }}
                </p>
            </div>
            <Button
                variant="ghost"
                size="sm"
                :disabled="closing"
                data-first-steps="close"
                @click="close"
            >
                {{ t('onboarding.firstSteps.close') }}
            </Button>
        </div>

        <ul class="grid gap-2 sm:grid-cols-2">
            <li v-for="item in items" :key="item.key">
                <component
                    :is="item.href ? Link : 'button'"
                    v-bind="
                        item.href ? { href: item.href } : { type: 'button' }
                    "
                    class="flex w-full items-center gap-3 rounded-2xl bg-surface-container px-3 py-2.5 text-start transition-colors hover:bg-surface-container-high disabled:cursor-default"
                    :class="item.done ? 'opacity-70' : ''"
                    :disabled="!item.href && item.done ? true : undefined"
                    :data-first-step="item.key"
                    :data-done="item.done ? '' : undefined"
                    @click="
                        !item.href && !item.done
                            ? fileInput?.click()
                            : undefined
                    "
                >
                    <span
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full"
                        :class="
                            item.done
                                ? 'bg-primary text-on-primary'
                                : 'bg-secondary-container text-on-secondary-container'
                        "
                    >
                        <Icon
                            :name="item.done ? 'check' : item.icon"
                            :size="20"
                        />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span
                            class="block type-label-large text-on-surface"
                            :class="item.done ? 'line-through' : ''"
                        >
                            {{ t(`onboarding.firstSteps.${item.key}`) }}
                        </span>
                        <span
                            class="block type-body-small text-on-surface-variant"
                        >
                            {{ t(`onboarding.firstSteps.${item.key}Hint`) }}
                        </span>
                    </span>
                    <Icon
                        v-if="!item.done"
                        name="chevron_right"
                        :size="20"
                        class="shrink-0 text-on-surface-variant"
                    />
                </component>
            </li>
        </ul>

        <input
            ref="fileInput"
            type="file"
            multiple
            class="hidden"
            data-first-steps-input
            @change="onPick"
        />
    </section>
</template>
