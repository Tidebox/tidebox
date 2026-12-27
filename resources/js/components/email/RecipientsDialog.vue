<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { update } from '@/actions/App/Http/Controllers/Settings/EmailController';
import InputError from '@/components/InputError.vue';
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

/** Where the alerts go: one or more addresses, separated by commas. */
const props = defineProps<{ recipients: string[]; max: number }>();

const open = defineModel<boolean>('open', { required: true });

const { t } = useI18n();
const page = usePage();

const text = ref('');
const busy = ref(false);
const error = ref('');

watch(open, (value) => {
    if (value) {
        text.value = props.recipients.join(', ');
        error.value = '';
    }
});

const addresses = computed(() =>
    text.value
        .split(/[\s,;]+/)
        .map((address) => address.trim())
        .filter((address) => address !== ''),
);

function submit(): void {
    if (busy.value) {
        return;
    }

    busy.value = true;
    router.put(
        update.url(),
        { recipients: addresses.value },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                // An expired password confirmation leads to its own page.
                if (page.component === 'settings/Email') {
                    open.value = false;
                }
            },
            onError: (errors) => {
                error.value = Object.values(errors)[0] ?? '';
            },
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-[32rem]" data-dialog="alert-recipients">
            <form class="grid gap-6" novalidate @submit.prevent="submit">
                <DialogHeader class="text-start">
                    <DialogTitle>{{ t('email.recipients.title') }}</DialogTitle>
                    <DialogDescription>
                        {{ t('email.recipients.description', { n: max }) }}
                    </DialogDescription>
                </DialogHeader>
                <div class="grid gap-2">
                    <Label for="alert-recipients">{{
                        t('email.recipients.label')
                    }}</Label>
                    <Input
                        id="alert-recipients"
                        v-model="text"
                        inputmode="email"
                        autocomplete="off"
                        autocapitalize="none"
                        spellcheck="false"
                        :placeholder="t('auth.fields.emailPlaceholder')"
                        :aria-invalid="error ? 'true' : undefined"
                    />
                    <InputError :message="error" />
                </div>
                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="busy || addresses.length === 0"
                        data-action="recipients-save"
                    >
                        {{ t('common.save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
