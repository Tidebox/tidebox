<script setup lang="ts">
/**
 * The first-run wizard (pages/onboarding): the logo, then one centred
 * column. Each page shows its own step indicator and title.
 */
</script>

<template>
    <div
        class="flex min-h-screen flex-col bg-surface-container-lowest font-sans"
    >
        <header class="flex items-center gap-2 px-6 py-5">
            <img
                src="/favicon.svg"
                alt=""
                width="32"
                height="32"
                class="h-8 w-8 shrink-0"
                aria-hidden="true"
                draggable="false"
            />
            <span class="font-bold text-primary">Tidebox</span>
        </header>
        <main class="mx-auto w-full max-w-2xl flex-1 px-4 pt-2 pb-16 sm:px-6">
            <slot />
        </main>
    </div>
</template>
