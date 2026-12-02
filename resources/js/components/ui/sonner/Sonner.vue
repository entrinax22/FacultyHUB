<script setup lang="ts">
import { Toaster as SonnerPrimitive } from 'vue-sonner';
import 'vue-sonner/style.css';
import { useAppearance } from '@/composables/useAppearance';

const { appearance } = useAppearance();
</script>

<template>
    <SonnerPrimitive
        :theme="appearance"
        class="toaster group"
        position="top-right"
        :rich-colors="true"
        :close-button="true"
        :style="{
            '--normal-bg': 'var(--popover)',
            '--normal-text': 'var(--popover-foreground)',
            '--normal-border': 'var(--border)',
        }"
    />
</template>

<style>
[data-sonner-toast][data-type='success'][data-styled='true'] {
    background: var(--success) !important;
    border-color: var(--success) !important;
    color: var(--success-foreground) !important;
    box-shadow: 0 10px 25px color-mix(in srgb, var(--success) 25%, transparent), 0 2px 6px rgb(0 0 0 / 10%) !important;
}

[data-sonner-toast][data-type='success'][data-styled='true'] [data-description],
[data-sonner-toast][data-type='success'][data-styled='true'] [data-title] {
    color: var(--success-foreground) !important;
}

[data-sonner-toast][data-type='error'][data-styled='true'] {
    background: var(--destructive) !important;
    border-color: var(--destructive) !important;
    color: var(--destructive-foreground) !important;
}

[data-sonner-toast][data-type='error'][data-styled='true'] [data-description],
[data-sonner-toast][data-type='error'][data-styled='true'] [data-title] {
    color: var(--destructive-foreground) !important;
}

[data-sonner-toast][data-type='success'][data-styled='true'] [data-close-button],
[data-sonner-toast][data-type='error'][data-styled='true'] [data-close-button] {
    background: color-mix(in srgb, currentColor 18%, transparent) !important;
    border-color: color-mix(in srgb, currentColor 35%, transparent) !important;
    color: inherit !important;
}
</style>
