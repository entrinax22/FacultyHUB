<script setup lang="ts">
defineProps<{
    message?: string;
}>();
</script>

<template>
    <div v-show="message">
        <!-- Keyed, so a different message drops in again. -->
        <p :key="message" role="alert" class="animate-drop text-sm text-red-600 dark:text-red-500">
            {{ message }}
        </p>
    </div>
</template>
