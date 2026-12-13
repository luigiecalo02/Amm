<script setup lang="ts">
import PublicLayout from '@/layouts/PublicLayout.vue';
import DocumentKindIcon from '@/components/DocumentKindIcon.vue';
import DocumentStepCapture from '@/components/DocumentStepCapture.vue';
import InscriptionDocumentCard from '@/components/InscriptionDocumentCard.vue';
import type { InscriptionDocumentItem } from '@/components/InscriptionDocumentCard.vue';
import InscriptionExtractionSummary from '@/components/InscriptionExtractionSummary.vue';
import type { ExtractionReview } from '@/components/InscriptionExtractionSummary.vue';
import InscriptionFormFields from '@/components/InscriptionFormFields.vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import type { PageProps } from '@/types';
import { inscriptionFormDefaults } from '@/lib/inscriptionForm';
import { cancelImageRead, extractTextFromImage, warmupImageReader } from '@/lib/imageOcr';

type CaptureStep = {
    key: string;
    label: string;
    hint: string;
    type: string | null;
    analyze: boolean;
    camera: boolean;
    icon: string;
    frame: string;
    side: 'front' | 'back' | null;
};

const props = defineProps<{
    club: { name: string; city?: string | null; slug: string };
    token: string;
    reference?: string | null;
    status: string;
    can_edit: boolean;
    form: Record<string, any>;
    documents: InscriptionDocumentItem[];
    steps: CaptureStep[];
    review: ExtractionReview | null;
    readings_used: string[];
    pilots?: { id: string; name: string; document_number?: string | null }[];
    role?: 'driver' | 'passenger';
}>();

const page = usePage<PageProps>();
const errors = computed(() => (page.props.errors as Record<string, string> | undefined) ?? {});
const fileError = computed(() => errors.value.file ?? errors.value.files ?? '');
const dataForm = useForm(inscriptionFormDefaults(props.form, props.role));
const currentRole = computed(() => dataForm.vehicle_role ?? props.role ?? 'driver');
const statusLabel: Record<string, string> = {
    submitted: 'Pendiente de verificación',
    verified: 'Verificada',
    access_granted: 'Con acceso',
    rejected: 'Rechazada',
};

const busy = ref(false);
const reading = ref(false);
const readingProgress = ref(0);
const readingLabel = ref('Preparando la foto…');
const keeping = ref(false);
const reviewOpen = ref(false);
const capture = ref<CaptureStep | null>(null);

const readingUsed = (review: ExtractionReview | null) => Boolean(review && props.readings_used.includes(review.group));

const saveData = () => dataForm.put(`/i/${props.token}/solicitud`);

const stepFor = (slug: string, side: string): CaptureStep | null => props.steps.find((step) => {
    if (step.type !== slug) {
        return false;
    }

    if (side === 'front' || side === 'back') {
        return step.side === side;
    }

    return step.side === null;
}) ?? null;

const openCapture = (item: InscriptionDocumentItem, side: string) => {
    const step = stepFor(item.slug, side);

    if (!step || busy.value) {
        return;
    }

    if (step.analyze) {
        warmupImageReader();
    }

    capture.value = step;
};

const closeCapture = () => {
    if (!busy.value) {
        cancelImageRead();
        capture.value = null;
    }
};

const acceptReading = (review: ExtractionReview) => {
    keeping.value = true;
    router.post(`/i/${props.token}/solicitud/usar-lectura`, { step: review.step }, {
        preserveScroll: true,
        onSuccess: () => {
            reviewOpen.value = false;
            dataForm.defaults(inscriptionFormDefaults(props.form, props.role));
            dataForm.reset();
        },
        onFinish: () => {
            keeping.value = false;
        },
    });
};

const submitCapture = async (file: File) => {
    const step = capture.value;

    if (!step || !step.type) {
        return;
    }

    busy.value = true;
    let ocrText = '';

    if (step.analyze && file.type.startsWith('image/')) {
        reading.value = true;
        readingProgress.value = 0;
        readingLabel.value = 'Preparando la foto…';

        try {
            ocrText = await extractTextFromImage(file, (percent, label) => {
                readingProgress.value = percent;
                readingLabel.value = label;
            });
        } catch {
            ocrText = '';
        } finally {
            reading.value = false;
        }
    }

    router.post(`/i/${props.token}/solicitud/documentos`, {
        type: step.type,
        side: step.side ?? '',
        file,
        ocr_text: ocrText,
    }, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            capture.value = null;
        },
        onFinish: () => {
            busy.value = false;
        },
    });
};

watch(
    () => [page.props.flash?.analyzed, props.review] as const,
    ([analyzed, review]) => {
        if (analyzed && review) {
            capture.value = null;
            reviewOpen.value = true;
        }
    },
    { immediate: true },
);
</script>

<template>
    <PublicLayout :club="club">
        <div class="mb-5">
            <p class="text-xs uppercase tracking-widest text-ember-400">Solicitud {{ reference }}</p>
            <h2 class="font-display text-3xl">{{ statusLabel[status] ?? status }}</h2>
            <p class="mt-1 text-sm text-cream/60">
                {{ can_edit
                    ? 'Puedes actualizar tus datos y documentos cuando lo necesites.'
                    : 'Esta solicitud ya no se puede modificar.' }}
            </p>
        </div>

        <p v-if="page.props.flash?.success" class="mb-4 rounded-xl border border-emerald-400/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200">
            {{ page.props.flash.success }}
        </p>

        <form v-if="can_edit" class="space-y-4" @submit.prevent="saveData">
            <InscriptionFormFields
                :form="dataForm"
                :pilots="pilots"
                :role="currentRole"
                step="all"
            />
            <p v-if="dataForm.errors.document_number" class="text-sm text-red-300">{{ dataForm.errors.document_number }}</p>
            <p v-if="dataForm.errors.email" class="text-sm text-red-300">{{ dataForm.errors.email }}</p>
            <p v-if="dataForm.errors.pilot_person_id" class="text-sm text-red-300">{{ dataForm.errors.pilot_person_id }}</p>
            <button class="btn-primary" :disabled="dataForm.processing">Guardar cambios</button>
        </form>

        <section class="panel mt-6 space-y-4 p-5">
            <h3 class="font-display text-xl">Documentos</h3>
            <p class="text-sm text-cream/60">
                Toca cara o respaldo para tomar la foto o adjuntar el archivo, como en la inscripción.
            </p>
            <p v-if="fileError" class="rounded-xl border border-red-400/30 bg-red-500/10 px-3 py-2 text-sm text-red-200">
                {{ fileError }}
            </p>
            <InscriptionDocumentCard
                v-for="item in documents"
                :key="item.slug"
                :item="item"
                :capturable="can_edit"
                @capture="openCapture(item, $event)"
            />
            <button
                v-if="review && !reviewOpen"
                type="button"
                class="flex w-full items-center justify-between gap-3 rounded-xl border border-white/10 p-4 text-left"
                @click="reviewOpen = true"
            >
                <span>
                    <span class="block text-xs uppercase tracking-widest text-ember-400">Lectura · {{ review.group_label }}</span>
                    <span class="mt-1 block text-sm text-cream/70">
                        {{ readingUsed(review) ? 'Ya usaste los datos leídos.' : 'Puedes usar los datos leídos o seguir con los que escribiste.' }}
                    </span>
                </span>
                <span class="btn-ghost shrink-0">Ver</span>
            </button>
        </section>

        <Link :href="`/i/${token}`" class="btn-ghost mt-5 inline-flex">Volver al enlace</Link>

        <Teleport to="body">
            <div
                v-if="capture"
                class="fixed inset-0 z-50 flex items-end justify-center bg-black/70 p-3 sm:items-center sm:p-6"
                role="dialog"
                aria-modal="true"
                :aria-label="capture.label"
                @click.self="closeCapture"
            >
                <section class="panel max-h-[92dvh] w-full max-w-2xl overflow-y-auto p-5">
                    <div class="mb-4 flex items-start justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <span class="flex h-14 w-[5.5rem] shrink-0 items-center justify-center overflow-hidden rounded-xl border border-white/10 bg-ink-900/80 p-1">
                                <DocumentKindIcon :kind="capture.icon" />
                            </span>
                            <div>
                                <p class="font-display text-2xl">{{ capture.label }}</p>
                                <p class="mt-1 text-sm text-cream/60">{{ capture.hint }}</p>
                            </div>
                        </div>
                        <button type="button" class="btn-ghost shrink-0" :disabled="busy" @click="closeCapture">Cerrar</button>
                    </div>
                    <p v-if="fileError" class="mb-3 rounded-xl border border-red-400/30 bg-red-500/10 px-3 py-2 text-sm text-red-200">
                        {{ fileError }}
                    </p>
                    <DocumentStepCapture
                        :key="capture.key"
                        :camera="capture.camera"
                        :analyze="capture.analyze"
                        :processing="busy"
                        :reading="reading"
                        :reading-progress="readingProgress"
                        :reading-label="readingLabel"
                        :icon="capture.icon"
                        :frame="capture.frame"
                        :label="capture.label"
                        @submit="submitCapture"
                        @skip="cancelImageRead"
                    />
                </section>
            </div>
        </Teleport>

        <Teleport to="body">
            <div
                v-if="reviewOpen && review"
                class="fixed inset-0 z-[60] flex items-end justify-center bg-black/70 p-3 sm:items-center sm:p-6"
                role="dialog"
                aria-modal="true"
                aria-label="Resumen de datos leídos"
                @click.self="reviewOpen = false"
            >
                <section class="panel max-h-[92dvh] w-full max-w-3xl overflow-y-auto p-5">
                    <div class="mb-4 flex justify-end">
                        <button type="button" class="btn-ghost" @click="reviewOpen = false">Cerrar</button>
                    </div>
                    <p v-if="errors.document_number" class="mb-3 rounded-xl border border-red-400/30 bg-red-500/10 px-3 py-2 text-sm text-red-200">
                        {{ errors.document_number }}
                    </p>
                    <InscriptionExtractionSummary :review="review" :accepted="readingUsed(review)" />
                    <div class="mt-5 grid gap-2 sm:grid-cols-2">
                        <button
                            v-if="review.extracted.length && !readingUsed(review)"
                            type="button"
                            class="btn-primary"
                            :disabled="keeping"
                            @click="acceptReading(review)"
                        >
                            Usar datos leídos
                        </button>
                        <button type="button" class="btn-ghost" @click="reviewOpen = false">
                            {{ readingUsed(review) || !review.extracted.length ? 'Continuar' : 'Seguir con lo que escribí' }}
                        </button>
                    </div>
                </section>
            </div>
        </Teleport>
    </PublicLayout>
</template>
