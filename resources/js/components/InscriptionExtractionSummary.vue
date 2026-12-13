<script setup lang="ts">
export type ReviewChoice = {
    source: 'registered' | 'front' | 'back';
    label: string;
    value: string;
};

export type ReviewField = {
    key: string;
    label: string;
    registered: string | null;
    front: string | null;
    back: string | null;
    status: 'match' | 'mismatch' | 'unread' | 'kept';
    choices?: ReviewChoice[];
    kept_source?: string | null;
    kept_value?: string | null;
};

export type ExtractionReview = {
    step: string;
    label: string;
    group: string;
    group_label: string;
    has_mate: boolean;
    both_sides: boolean;
    matches_registered: boolean | null;
    headline: string;
    fields: ReviewField[];
    extracted: { key: string; label: string; value: string }[];
    extracted_front?: { key: string; label: string; value: string }[];
    extracted_back?: { key: string; label: string; value: string }[];
};

defineProps<{
    review: ExtractionReview;
    accepted?: boolean;
}>();

const SECTIONS: Record<string, string> = {
    cedula: 'Identidad',
    licencia: 'Licencia de conducción',
    tarjeta: 'Vehículo',
    soat: 'Vehículo · Vence SOAT',
    tecnomecanica: 'Vehículo · Vence tecnomecánica',
};
</script>

<template>
    <div class="space-y-4">
        <div>
            <p class="text-xs uppercase tracking-widest text-ember-400">Lectura · {{ review.group_label }}</p>
            <p class="mt-1 font-display text-2xl">{{ review.label }}</p>
        </div>

        <p class="rounded-xl border border-white/10 bg-black/20 px-4 py-3 text-sm text-cream/70">
            {{ accepted
                ? 'Ya tomamos estos datos para el formulario. Puedes corregirlos después si hace falta.'
                : 'Esto es solo una ayuda para no escribir tantos datos. Puedes usarlos o seguir con lo que ya escribiste.' }}
        </p>

        <div v-if="review.extracted.length" class="rounded-xl border border-ember-400/20 bg-ember-500/5 p-4">
            <p class="text-xs uppercase tracking-widest text-ember-400">
                Datos leídos<span v-if="SECTIONS[review.group]" class="normal-case tracking-normal text-cream/50"> · van a {{ SECTIONS[review.group] }}</span>
            </p>
            <ul class="mt-2 grid gap-1 text-sm sm:grid-cols-2">
                <li v-for="row in review.extracted" :key="row.key">
                    <span class="text-cream/50">{{ row.label }}:</span>
                    <span class="ml-1 font-medium">{{ row.value }}</span>
                </li>
            </ul>
        </div>
        <p v-else class="rounded-xl border border-white/10 bg-black/20 px-4 py-3 text-sm text-cream/60">
            No salió texto de este documento. Puedes seguir y completar el formulario a mano.
        </p>
    </div>
</template>
