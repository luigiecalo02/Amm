<?php

namespace App\Http\Controllers;

use App\Actions\ApplyInscriptionReadingAction;
use App\Actions\KeepInscriptionFieldAction;
use App\Actions\ReplaceInscriptionDocumentAction;
use App\Actions\SubmitPublicInscriptionAction;
use App\Actions\UpdatePendingInscriptionAction;
use App\Enums\InscriptionApplicationStatus;
use App\Http\Requests\Inscription\ApplyInscriptionReadingRequest;
use App\Http\Requests\Inscription\KeepInscriptionFieldRequest;
use App\Http\Requests\Inscription\LookupInscriptionRequest;
use App\Http\Requests\Inscription\ReplacePublicInscriptionDocumentRequest;
use App\Http\Requests\Inscription\StoreInscriptionBasicsRequest;
use App\Http\Requests\Inscription\SubmitPublicInscriptionRequest;
use App\Http\Requests\Inscription\UpdatePublicInscriptionRequest;
use App\Http\Requests\Inscription\UploadInscriptionDocumentsRequest;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentScan;
use App\Models\DocumentType;
use App\Models\InscriptionApplication;
use App\Models\InscriptionLink;
use App\Services\Documents\ColombianOfficialDocumentValidator;
use App\Services\Documents\DocumentExtractionService;
use App\Services\Inscriptions\InscriptionDocumentCatalog;
use App\Services\Inscriptions\InscriptionExtractedDataMerger;
use App\Services\Inscriptions\InscriptionExtractionReview;
use App\Services\Inscriptions\InscriptionFormMapper;
use App\Services\Inscriptions\InscriptionLinkService;
use App\Support\InscriptionDocumentFields;
use App\Support\InscriptionDocumentSteps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicInscriptionController extends Controller
{
    public function __construct(
        private readonly InscriptionLinkService $links,
        private readonly DocumentExtractionService $extractions,
        private readonly InscriptionFormMapper $mapper,
        private readonly InscriptionExtractedDataMerger $extractedMerger,
        private readonly ColombianOfficialDocumentValidator $documentKinds,
        private readonly InscriptionExtractionReview $extractionReview,
        private readonly InscriptionDocumentCatalog $documentsCatalog,
    ) {}

    public function show(string $token): Response|RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        if ($application->status === InscriptionApplicationStatus::Submitted
            || $application->status === InscriptionApplicationStatus::Verified
            || $application->status === InscriptionApplicationStatus::AccessGranted) {
            return redirect()->route('public.inscription.thanks', $inscriptionLink->token);
        }

        if (! $this->mapper->hasBasics($application->form_draft)) {
            return $this->basicsPage($inscriptionLink, $application);
        }

        return Inertia::render('Public/InscriptionUpload', $this->wizardPayload($inscriptionLink, $application));
    }

    public function editBasics(string $token): Response|RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        if ($application->status === InscriptionApplicationStatus::Submitted
            || $application->status === InscriptionApplicationStatus::Verified
            || $application->status === InscriptionApplicationStatus::AccessGranted) {
            return redirect()->route('public.inscription.thanks', $inscriptionLink->token);
        }

        abort_unless($application->canEditForm(), 403);

        return $this->basicsPage($inscriptionLink, $application);
    }

    public function storeBasics(StoreInscriptionBasicsRequest $request, string $token): RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        abort_unless($application->canEditForm(), 403);

        $previousRole = $application->form_draft['vehicle_role'] ?? null;
        $editing = $this->mapper->hasBasics($application->form_draft);
        $validated = $request->validated();
        $application = $this->links->attachDocumentNumber($inscriptionLink, $application, $validated['document_number']);

        if (! $application->canEditForm()) {
            return redirect()
                ->route('public.inscription.thanks', $inscriptionLink->token)
                ->with('success', 'Esta cédula ya tiene una solicitud. Consúltala con el número de documento y el de solicitud.');
        }

        $form = $this->mapper->toForm([], [
            ...($application->form_draft ?? []),
            ...$validated,
        ]);
        $form['readings_used'] = $this->readingsUsed($application);
        $form['document_type'] = $validated['document_type'];
        $form['document_number'] = $validated['document_number'];
        $form['first_name'] = $validated['first_name'];
        $form['middle_name'] = $validated['middle_name'] ?? '';
        $form['last_name'] = $validated['last_name'];
        $form['second_last_name'] = $validated['second_last_name'] ?? '';
        $form['vehicle_role'] = $validated['vehicle_role'];
        $form['registered'] = [
            'document_type' => $validated['document_type'],
            'document_number' => $validated['document_number'],
            'first_name' => $validated['first_name'],
            'middle_name' => $validated['middle_name'] ?? '',
            'last_name' => $validated['last_name'],
            'second_last_name' => $validated['second_last_name'] ?? '',
        ];
        $form['kept'] = $this->dropKeptBasics(is_array($form['kept'] ?? null) ? $form['kept'] : []);

        $payload = ['form_draft' => $form];

        if ($previousRole && $previousRole !== $validated['vehicle_role']) {
            $payload['status'] = InscriptionApplicationStatus::Draft;
        }

        $application->forceFill($payload)->save();

        return redirect()
            ->route('public.inscription.show', $inscriptionLink->token)
            ->with('success', $editing
                ? 'Tus datos quedaron actualizados. Revisa que coincidan con los documentos.'
                : 'Datos guardados. Puedes subir documentos o pasar al formulario.');
    }

    public function upload(
        UploadInscriptionDocumentsRequest $request,
        string $token,
    ): RedirectResponse {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        abort_unless($application->canEditForm(), 403);

        $role = $application->form_draft['vehicle_role'] ?? 'driver';
        $step = InscriptionDocumentSteps::find($request->validated('step'));
        abort_unless($step && in_array($step['key'], InscriptionDocumentSteps::keys($role), true), 422);

        $file = $request->file('file');
        abort_unless($file, 422);

        $uploads = $application->uploads ?? [];
        $previousPath = is_string($uploads[$step['key']]['path'] ?? null) ? $uploads[$step['key']]['path'] : null;
        $path = $file->store('inscriptions/'.$application->id, 'scans');

        if ($step['validate'] && $step['type']) {
            $verdict = $this->documentKinds->validate(Storage::disk('scans')->path($path), $step['type']);

            if (! $verdict['ok']) {
                Storage::disk('scans')->delete($path);

                return redirect()
                    ->route('public.inscription.show', $inscriptionLink->token)
                    ->withErrors(['file' => $verdict['message']]);
            }
        }

        $upload = [
            'path' => $path,
            'filename' => $file->getClientOriginalName(),
            'mime' => $file->getClientMimeType(),
            'analyzed' => false,
            'extracted' => [],
            'kind' => $step['type'],
        ];

        if ($step['analyze'] && $step['type']) {
            $type = DocumentType::query()->where('slug', $step['type'])->firstOrFail();
            $scan = DocumentScan::query()->create([
                'document_type_id' => $type->id,
                'original_file' => $path,
                'status' => 'pending',
                'provider' => 'heuristic',
            ]);
            $extraction = $this->extractions->process($scan, $request->validated('ocr_text'));
            $upload['scan_id'] = $scan->id;
            $upload['analyzed'] = true;
            $upload['extracted'] = $this->extractedMerger->scoped($extraction->extracted_data ?? [], $step['type']);
        }

        $uploads[$step['key']] = $upload;

        if ($previousPath && $previousPath !== $path) {
            Storage::disk('scans')->delete($previousPath);
        }

        $extracted = $this->extractedMerger->rebuild($uploads, $role);
        $draft = $application->form_draft ?? [];
        $draft['readings_used'] = array_values(array_diff(
            is_array($draft['readings_used'] ?? null) ? $draft['readings_used'] : [],
            [$step['group']],
        ));

        $application->forceFill([
            'uploads' => $uploads,
            'extracted_data' => $extracted,
            'form_draft' => $draft,
        ])->save();

        $replacing = $previousPath !== null;

        return redirect()
            ->route('public.inscription.show', $inscriptionLink->token)
            ->with('success', $step['analyze']
                ? ($upload['extracted'] === []
                    ? ($replacing
                        ? 'Reemplazamos la imagen. No se pudo leer texto; inténtalo de nuevo o completa el formulario.'
                        : 'Guardamos la imagen. No se pudo leer texto; puedes seguir y completar el formulario.')
                    : ($replacing
                        ? 'Volvimos a leer este documento. Puedes usar esos datos o seguir con lo que escribiste.'
                        : 'Leímos este documento. Puedes usar esos datos o seguir con lo que escribiste.'))
                : ($replacing ? 'Reemplazamos el archivo.' : 'Documento adjunto. Continúa con el siguiente.'))
            ->with('analyzed', $step['analyze'] ? $step['key'] : null);
    }

    public function applyReading(ApplyInscriptionReadingRequest $request, string $token, ApplyInscriptionReadingAction $apply): RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        abort_unless($application->canEditForm(), 403);

        $apply->execute($application, $request->validated('step'));

        return back()->with('success', 'Usamos los datos que se leyeron del documento.');
    }

    public function keepField(KeepInscriptionFieldRequest $request, string $token, KeepInscriptionFieldAction $keep): RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        abort_unless($application->canEditForm(), 403);

        $keep->execute(
            $application,
            $request->validated('step'),
            $request->validated('key'),
            $request->validated('source'),
            $request->validated('value'),
        );

        return back()->with('success', $request->validated('source') === 'manual'
            ? 'Guardamos el dato que escribiste.'
            : 'Conservamos el dato que elegiste.');
    }

    public function form(string $token): Response|RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        if (! $application->canEditForm()) {
            return redirect()->route('public.inscription.thanks', $inscriptionLink->token);
        }

        if (! $this->mapper->hasBasics($application->form_draft)) {
            return redirect()->route('public.inscription.show', $inscriptionLink->token);
        }

        $form = $application->form_draft ?: $this->mapper->toForm($application->extracted_data ?? [], $application->form_draft ?? []);
        unset($form['registered']);

        return Inertia::render('Public/InscriptionForm', [
            'club' => $this->clubPayload($inscriptionLink),
            'token' => $inscriptionLink->token,
            'form' => $form,
            'filled' => $this->usedReadingKeys($application),
            'read_document_number' => in_array('cedula', $this->readingsUsed($application), true)
                ? $this->links->normalizeDocumentNumber((string) ($application->extracted_data['document_number'] ?? ''))
                : '',
            'pilots' => $this->links->pilots($inscriptionLink->organization),
            'role' => $application->form_draft['vehicle_role'] ?? 'driver',
            'wizard' => 'form',
        ]);
    }

    public function continueToForm(string $token): RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);
        abort_unless($application->canEditForm(), 403);

        abort_unless($this->mapper->hasBasics($application->form_draft), 422);

        $application->forceFill([
            'status' => InscriptionApplicationStatus::ReadyForForm,
        ])->save();

        return redirect()->route('public.inscription.form', $inscriptionLink->token);
    }

    public function submitQuick(string $token, SubmitPublicInscriptionAction $submit): RedirectResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);
        abort_unless($application->canEditForm(), 403);
        abort_unless(($application->form_draft['vehicle_role'] ?? null) === 'passenger', 403);

        $role = 'passenger';
        abort_unless(InscriptionDocumentSteps::nextIncomplete($application->uploads ?? [], $role) === null, 422);

        $data = $application->form_draft ?? [];
        $data['city'] = $data['city'] ?: $inscriptionLink->organization->city;
        $data['pilot_person_id'] = null;

        $submit->execute($application, $inscriptionLink->organization, $data);
        $this->links->rememberLookup($inscriptionLink, $application->fresh());

        return redirect()->route('public.inscription.thanks', $inscriptionLink->token);
    }

    public function store(
        SubmitPublicInscriptionRequest $request,
        string $token,
        SubmitPublicInscriptionAction $submit,
    ): RedirectResponse {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);

        abort_unless($application->canEditForm(), 403);

        $submit->execute($application, $inscriptionLink->organization, $request->validated());
        $this->links->rememberLookup($inscriptionLink, $application->fresh());

        return redirect()->route('public.inscription.thanks', $inscriptionLink->token);
    }

    public function thanks(string $token): Response
    {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        $application = $this->links->lookedUpApplication($inscriptionLink)
            ?? $this->links->sessionApplication($inscriptionLink);

        return Inertia::render('Public/InscriptionThanks', [
            'club' => $this->clubPayload($inscriptionLink),
            'token' => $inscriptionLink->token,
            'reference' => $application?->reference,
            'status' => $application?->status?->value,
            'document_number' => $application?->person?->document_number
                ?? $application?->form_draft['document_number']
                ?? null,
            'can_update' => $application?->canApplicantUpdate() ?? false,
            'can_continue' => $application?->canEditForm() ?? false,
        ]);
    }

    public function lookup(LookupInscriptionRequest $request, string $token): RedirectResponse
    {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        $application = $this->links->lookup(
            $inscriptionLink,
            $request->validated('document_number'),
        );

        if ($application === null) {
            return back()->withErrors([
                'document_number' => 'No encontramos una solicitud con ese número de documento.',
            ]);
        }

        $this->links->rememberLookup($inscriptionLink, $application);

        return redirect()->route('public.inscription.thanks', $inscriptionLink->token);
    }

    public function restart(string $token): RedirectResponse
    {
        $inscriptionLink = $this->link($token);

        session()->forget([
            $this->links->sessionKey($inscriptionLink),
            $this->links->lookupSessionKey($inscriptionLink),
        ]);

        return redirect()->route('public.inscription.show', $inscriptionLink->token);
    }

    public function request(string $token): Response|RedirectResponse
    {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        $application = $this->links->lookedUpApplication($inscriptionLink)
            ?? $this->links->sessionApplication($inscriptionLink);

        if ($application === null || $application->canEditForm()) {
            return redirect()
                ->route('public.inscription.show', $inscriptionLink->token)
                ->withErrors(['document_number' => 'Consulta tu solicitud con el número de documento.']);
        }

        $application->load([
            'person.documents.type',
            'person.documents.files',
            'person.motorcycles.documents.type',
            'person.motorcycles.documents.files',
            'person.healthProfile',
            'person.emergencyContacts',
            'person.memberships' => fn ($query) => $query->where('organization_id', $inscriptionLink->organization_id),
        ]);

        $canEdit = $application->canApplicantUpdate();
        $role = $application->form_draft['vehicle_role']
            ?? $application->person?->memberships->first()?->vehicle_role
            ?? 'driver';
        $uploads = $application->uploads ?? [];
        $flashedStep = session('analyzed');
        $personForm = $this->mapper->fromPerson($application->person, $application->form_draft ?? []);

        return Inertia::render('Public/InscriptionRequest', [
            'club' => $this->clubPayload($inscriptionLink),
            'token' => $inscriptionLink->token,
            'reference' => $application->reference,
            'status' => $application->status->value,
            'can_edit' => $canEdit,
            'form' => $personForm,
            'steps' => InscriptionDocumentSteps::forRole(is_string($role) ? $role : 'driver'),
            'review' => is_string($flashedStep) && $flashedStep !== ''
                ? $this->extractionReview->forLastAnalyzed(
                    $this->extractionReview->registeredFrom($personForm),
                    $uploads,
                    $flashedStep,
                )
                : null,
            'readings_used' => $this->readingsUsed($application),
            'documents' => $this->documentsCatalog->forApplication(
                $application,
                fn (string $documentId, string $fileId) => route('public.inscription.request.file', [
                    $inscriptionLink->token,
                    $documentId,
                    $fileId,
                ]),
            ),
            'pilots' => $this->links->pilots($inscriptionLink->organization),
            'role' => is_string($role) ? $role : 'driver',
        ]);
    }

    public function updateRequest(
        UpdatePublicInscriptionRequest $request,
        string $token,
        UpdatePendingInscriptionAction $update,
    ): RedirectResponse {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        $application = $this->links->lookedUpApplication($inscriptionLink);
        abort_unless($application?->canApplicantUpdate(), 403);

        $update->execute($application, $inscriptionLink->organization, $request->validated());

        return back()->with('success', $application->isPendingReview()
            ? 'Actualizamos tus datos. Siguen pendientes de verificación.'
            : 'Actualizamos tus datos.');
    }

    public function updateRequestDocument(
        ReplacePublicInscriptionDocumentRequest $request,
        string $token,
        ReplaceInscriptionDocumentAction $replace,
    ): RedirectResponse {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        $application = $this->links->lookedUpApplication($inscriptionLink);
        abort_unless($application?->canApplicantUpdate(), 403);

        $validated = $request->validated();
        $uploaded = $request->file('file');
        $message = $application->isPendingReview()
            ? 'Actualizamos el documento. Sigue pendiente de verificación.'
            : 'Actualizamos el documento.';

        if ($uploaded instanceof UploadedFile) {
            $step = InscriptionDocumentSteps::forTypeAndSide($validated['type'], $validated['side'] ?? null);
            abort_unless($step !== null, 422);

            if ($step['validate'] && $step['type']) {
                $verdict = $this->documentKinds->validate($uploaded->getRealPath() ?: '', $step['type']);

                if (! $verdict['ok']) {
                    return back()->withErrors(['file' => $verdict['message']]);
                }
            }

            $replace->replaceSide($application, $validated, $uploaded);

            if ($step['analyze'] && $step['type']) {
                $read = $this->rememberSideReading($application, $step, $uploaded, $validated['ocr_text'] ?? null);

                return back()
                    ->with('success', $read === []
                        ? 'Actualizamos el documento. No se pudo leer texto; puedes seguir con lo que escribiste.'
                        : 'Volvimos a leer este documento. Puedes usar esos datos o seguir con lo que escribiste.')
                    ->with('analyzed', $step['key']);
            }

            return back()->with('success', $message);
        }

        $replace->execute($application, $validated, $request->file('files', []));

        return back()->with('success', $message);
    }

    public function applyRequestReading(
        ApplyInscriptionReadingRequest $request,
        string $token,
        ApplyInscriptionReadingAction $apply,
        UpdatePendingInscriptionAction $update,
    ): RedirectResponse {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        $application = $this->links->lookedUpApplication($inscriptionLink);
        abort_unless($application?->canApplicantUpdate(), 403);

        $step = InscriptionDocumentSteps::find($request->validated('step'));
        abort_unless($step !== null && $step['type'] !== null, 422);

        $read = $apply->execute($application, $step['key']);
        $application->refresh();
        $form = $this->nullableBlanks(InscriptionDocumentFields::apply(
            $step['type'],
            $this->mapper->fromPerson($application->person, $application->form_draft ?? []),
            $read,
        ));
        $update->execute($application, $inscriptionLink->organization, $form);

        return back()->with('success', 'Usamos los datos que se leyeron del documento.');
    }

    public function downloadRequestFile(string $token, Document $document, DocumentFile $file): StreamedResponse
    {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        $application = $this->links->lookedUpApplication($inscriptionLink);
        abort_unless($application, 403);
        abort_unless($file->document_id === $document->id, 404);

        $personId = $application->person_id;
        $motorcycleIds = $application->person?->motorcycles()->pluck('id') ?? collect();
        abort_unless(
            ($document->person_id && $document->person_id === $personId)
            || ($document->motorcycle_id && $motorcycleIds->contains($document->motorcycle_id)),
            403
        );

        return Storage::disk($file->disk)->response($file->path, $file->filename, [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
        ]);
    }

    public function preview(string $token, string $step): StreamedResponse
    {
        $inscriptionLink = $this->link($token);
        $application = $this->links->resolveApplication($inscriptionLink);
        abort_unless(in_array($step, InscriptionDocumentSteps::keys(), true), 404);

        $upload = $application->uploads[$step] ?? null;
        $path = $upload['path'] ?? null;
        abort_unless(is_string($path) && Storage::disk('scans')->exists($path), 404);

        return Storage::disk('scans')->response($path, $upload['filename'] ?? $step, [
            'Content-Type' => $upload['mime'] ?? 'image/jpeg',
        ]);
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private function nullableBlanks(array $form): array
    {
        foreach (['birth_date', 'email', 'license_expiration', 'soat_expiration', 'tecnomecanica_expiration', 'license_document_number'] as $key) {
            if (($form[$key] ?? null) === '') {
                $form[$key] = null;
            }
        }

        foreach (['weight_kg', 'height_cm'] as $key) {
            if (is_array($form['health'] ?? null) && ($form['health'][$key] ?? null) === '') {
                $form['health'][$key] = null;
            }
        }

        if (is_array($form['metadata'] ?? null) && ($form['metadata']['baptized_at'] ?? null) === '') {
            $form['metadata']['baptized_at'] = null;
        }

        foreach (['engine_displacement', 'plate', 'year', 'line', 'color', 'owner_name', 'owner_document_number'] as $key) {
            if (is_array($form['motorcycle'] ?? null) && ($form['motorcycle'][$key] ?? null) === '') {
                $form['motorcycle'][$key] = null;
            }
        }

        return $form;
    }

    /**
     * @param  array{key: string, type: string|null, group: string}  $step
     * @return array<string, mixed>
     */
    private function rememberSideReading(InscriptionApplication $application, array $step, UploadedFile $file, ?string $ocrText): array
    {
        $path = $file->store('inscriptions/'.$application->id, 'scans');
        $type = DocumentType::query()->where('slug', $step['type'])->firstOrFail();
        $scan = DocumentScan::query()->create([
            'document_type_id' => $type->id,
            'original_file' => $path,
            'status' => 'pending',
            'provider' => 'heuristic',
        ]);
        $extraction = $this->extractions->process($scan, $ocrText);
        $scoped = $this->extractedMerger->scoped($extraction->extracted_data ?? [], $step['type']);
        $uploads = $application->uploads ?? [];
        $previousPath = is_string($uploads[$step['key']]['path'] ?? null) ? $uploads[$step['key']]['path'] : null;
        $uploads[$step['key']] = [
            'path' => $path,
            'filename' => $file->getClientOriginalName(),
            'mime' => $file->getClientMimeType(),
            'analyzed' => true,
            'extracted' => $scoped,
            'kind' => $step['type'],
            'scan_id' => $scan->id,
        ];

        if ($previousPath && $previousPath !== $path) {
            Storage::disk('scans')->delete($previousPath);
        }

        $draft = $application->form_draft ?? [];
        $used = is_array($draft['readings_used'] ?? null) ? $draft['readings_used'] : [];
        $draft['readings_used'] = array_values(array_diff($used, [$step['group']]));
        $role = is_string($draft['vehicle_role'] ?? null) ? $draft['vehicle_role'] : 'driver';

        $application->forceFill([
            'uploads' => $uploads,
            'extracted_data' => $this->extractedMerger->rebuild($uploads, $role),
            'form_draft' => $draft,
        ])->save();

        return $scoped;
    }

    private function link(string $token): InscriptionLink
    {
        $inscriptionLink = InscriptionLink::query()->where('token', $token)->firstOrFail();
        abort_unless($inscriptionLink->isUsable(), 404);

        return $inscriptionLink;
    }

    /**
     * @return array<string, mixed>
     */
    private function wizardPayload(InscriptionLink $inscriptionLink, InscriptionApplication $application): array
    {
        $uploads = $application->uploads ?? [];
        $role = $application->form_draft['vehicle_role'] ?? 'driver';
        $steps = InscriptionDocumentSteps::forRole($role);
        $current = InscriptionDocumentSteps::nextIncomplete($uploads, $role);
        $lastAnalyzedKey = collect($uploads)
            ->filter(fn ($upload) => is_array($upload) && ! empty($upload['analyzed']))
            ->keys()
            ->last();
        $complete = $current === null;
        $registered = $this->extractionReview->registeredFrom($application->form_draft ?? []);

        return [
            'club' => $this->clubPayload($inscriptionLink),
            'token' => $inscriptionLink->token,
            'role' => $role,
            'steps' => collect($steps)->map(fn (array $step) => [
                ...$step,
                'done' => ! empty($uploads[$step['key']]),
                'preview_url' => ! empty($uploads[$step['key']])
                    ? route('public.inscription.preview', [$inscriptionLink->token, $step['key']])
                    : null,
            ])->values(),
            'current' => $current,
            'documents_complete' => $complete,
            'progress' => [
                'done' => count(array_intersect_key($uploads, array_flip(array_column($steps, 'key')))),
                'total' => count($steps),
            ],
            'review' => $this->extractionReview->forLastAnalyzed(
                $registered,
                $uploads,
                is_string($lastAnalyzedKey) ? $lastAnalyzedKey : null,
                is_array($application->form_draft['kept'] ?? null) ? $application->form_draft['kept'] : [],
            ),
            'readings_used' => $this->readingsUsed($application),
            'wizard' => 'documents',
        ];
    }

    /**
     * @return list<string>
     */
    private function readingsUsed(InscriptionApplication $application): array
    {
        $used = $application->form_draft['readings_used'] ?? [];

        return is_array($used) ? array_values(array_filter($used, 'is_string')) : [];
    }

    /**
     * @return list<string>
     */
    private function usedReadingKeys(InscriptionApplication $application): array
    {
        $used = $this->readingsUsed($application);
        $filled = $this->mapper->filledKeys($application->extracted_data ?? []);
        $keys = collect(InscriptionDocumentSteps::all())
            ->filter(fn (array $step): bool => in_array($step['group'], $used, true))
            ->flatMap(fn (array $step): array => array_keys(InscriptionDocumentFields::for($step['type'])))
            ->unique()
            ->all();

        return array_values(array_intersect($filled, $keys));
    }

    private function basicsPage(InscriptionLink $inscriptionLink, InscriptionApplication $application): Response
    {
        $draft = $application->form_draft ?? [];
        $registered = $this->extractionReview->registeredFrom($draft);

        return Inertia::render('Public/InscriptionBasics', [
            'club' => $this->clubPayload($inscriptionLink),
            'token' => $inscriptionLink->token,
            'from_later_step' => $this->mapper->hasBasics($draft),
            'wizard' => 'basics',
            'form' => [
                'document_type' => $registered['document_type'] !== '' ? $registered['document_type'] : 'cc',
                'document_number' => $registered['document_number'],
                'first_name' => $registered['first_name'],
                'middle_name' => $registered['middle_name'],
                'last_name' => $registered['last_name'],
                'second_last_name' => $registered['second_last_name'],
                'vehicle_role' => $draft['vehicle_role'] ?? '',
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $kept
     * @return array<string, mixed>
     */
    private function dropKeptBasics(array $kept): array
    {
        $basics = [
            'document_number',
            'first_name',
            'middle_name',
            'last_name',
            'second_last_name',
            'registered.document_number',
            'registered.first_name',
            'registered.middle_name',
            'registered.last_name',
            'registered.second_last_name',
        ];

        foreach ($kept as $key => $choice) {
            $paths = is_array($choice) ? ($choice['paths'] ?? []) : [];

            if (is_array($paths) && array_intersect($paths, $basics) !== []) {
                unset($kept[$key]);
            }
        }

        return $kept;
    }

    /**
     * @return array{name: string, city: string|null, slug: string}
     */
    private function clubPayload(InscriptionLink $inscriptionLink): array
    {
        $organization = $inscriptionLink->organization;

        return [
            'name' => $organization->name,
            'city' => $organization->city,
            'slug' => $organization->slug,
        ];
    }
}
