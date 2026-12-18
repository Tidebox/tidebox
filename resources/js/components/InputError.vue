<script setup lang="ts">
defineProps<{
    message?: string;
}>();
</script>

<template>
    <div v-show="message">
        <p class="type-body-small text-error">
            {{ message }}
        </p>
    </div>
</template>
