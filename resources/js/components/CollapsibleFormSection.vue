<script setup lang="ts">
import { ref } from 'vue';

const props = withDefaults(defineProps<{
    title?: string;
    summary?: string;
    collapsible?: boolean;
    headed?: boolean;
}>(), {
    headed: true,
});

const open = ref(!props.collapsible);
</script>

<template>
    <section>
        <button
            v-if="headed && collapsible && title"
            type="button"
            class="flex w-full items-start justify-between gap-3 rounded-lg text-left md:col-span-2"
            :aria-expanded="open"
            @click="open = !open"
        >
            <span class="min-w-0">
                <span class="block font-display text-xl">{{ title }}</span>
                <span v-if="!open" class="mt-1 block truncate text-sm text-cream/60">{{ summary || 'Sin datos' }}</span>
            </span>
            <span class="shrink-0 pt-1 text-xs uppercase tracking-widest text-ember-300">
                {{ open ? 'Ocultar' : 'Ver' }}
            </span>
        </button>
        <h2 v-else-if="headed && title" class="font-display text-xl md:col-span-2">{{ title }}</h2>
        <slot v-if="!collapsible || open" />
    </section>
</template>
