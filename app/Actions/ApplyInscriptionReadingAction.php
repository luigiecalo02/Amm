<?php

namespace App\Actions;

use App\Models\InscriptionApplication;
use App\Services\Inscriptions\InscriptionExtractedDataMerger;
use App\Services\Inscriptions\InscriptionLinkService;
use App\Support\InscriptionDocumentFields;
use App\Support\InscriptionDocumentSteps;
use Illuminate\Validation\ValidationException;

class ApplyInscriptionReadingAction
{
    public function __construct(
        private readonly InscriptionExtractedDataMerger $merger,
        private readonly InscriptionLinkService $links,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(InscriptionApplication $application, string $stepKey): array
    {
        $step = InscriptionDocumentSteps::find($stepKey);
        abort_unless($step !== null && $step['type'] !== null, 422);

        $read = $this->groupReading($application->uploads ?? [], $step['group'], $step['type']);
        abort_if($read === [], 422);

        $draft = $application->form_draft ?? [];
        $form = InscriptionDocumentFields::apply($step['type'], $draft, $read);
        $payload = [];

        if (isset($read['document_number']) && $step['type'] === 'cedula') {
            $digits = $this->guardDocumentNumber($application, (string) $read['document_number']);

            if ($digits !== '') {
                $payload['document_number'] = $digits;
            }
        }

        $used = is_array($draft['readings_used'] ?? null) ? $draft['readings_used'] : [];
        $form['readings_used'] = array_values(array_unique([...$used, $step['group']]));
        $payload['form_draft'] = $form;

        $application->forceFill($payload)->save();

        return $read;
    }

    /**
     * @param  array<string, mixed>  $uploads
     * @return array<string, mixed>
     */
    private function groupReading(array $uploads, string $group, string $type): array
    {
        $read = [];

        foreach (InscriptionDocumentSteps::all() as $side) {
            if ($side['group'] !== $group || empty($uploads[$side['key']]['analyzed'])) {
                continue;
            }

            $extracted = is_array($uploads[$side['key']]['extracted'] ?? null) ? $uploads[$side['key']]['extracted'] : [];
            $read = $this->merger->merge($read, $extracted, $type);
        }

        return $read;
    }

    private function guardDocumentNumber(InscriptionApplication $application, string $number): string
    {
        $registered = $this->links->registeredPerson($number);

        if ($registered !== null && $registered->id !== $application->person_id) {
            throw ValidationException::withMessages([
                'document_number' => InscriptionLinkService::DOCUMENT_ALREADY_REGISTERED,
            ]);
        }

        $digits = $this->links->normalizeDocumentNumber($number);
        $current = $this->links->normalizeDocumentNumber((string) ($application->document_number ?? ''));

        if ($digits !== '' && $digits !== $current && InscriptionApplication::query()
            ->where('organization_id', $application->organization_id)
            ->where('document_number', $digits)
            ->whereKeyNot($application->id)
            ->exists()) {
            throw ValidationException::withMessages([
                'document_number' => 'Ese documento ya tiene otra solicitud. Puedes seguir con el que escribiste.',
            ]);
        }

        return $digits;
    }
}
