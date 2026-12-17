<template>
    <BrandLogo
        class-name="h-9 w-36 [&_img]:object-left group-data-[collapsible=icon]:hidden"
    />
    <img
        src="/FacultyHUB-LMS%20Logo/facultyhub-icon.svg"
        alt="FacultyHUB"
        class="hidden size-8 shrink-0 object-contain group-data-[collapsible=icon]:block"
    />
</template>

<script setup lang="ts">
import BrandLogo from '@/components/BrandLogo.vue';
</script>
