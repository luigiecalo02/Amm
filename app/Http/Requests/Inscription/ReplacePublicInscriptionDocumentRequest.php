<?php

namespace App\Http\Requests\Inscription;

use App\Models\InscriptionLink;
use App\Services\Inscriptions\InscriptionLinkService;
use Illuminate\Validation\Rule;

class ReplacePublicInscriptionDocumentRequest extends ReplacePendingInscriptionDocumentRequest
{
    public function authorize(): bool
    {
        $token = $this->route('token');

        if (! is_string($token)) {
            return false;
        }

        $link = InscriptionLink::query()->where('token', $token)->first();
        $application = $link ? app(InscriptionLinkService::class)->lookedUpApplication($link) : null;

        return $application?->canApplicantUpdate() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(['cedula', 'licencia', 'tarjeta-propiedad', 'soat', 'tecnomecanica'])],
            'file' => ['required_without:files', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf,webp'],
            'files' => ['required_without:file', 'array', 'min:1', 'max:4'],
            'files.*' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf,webp'],
            'side' => ['nullable', 'in:front,back'],
            'ocr_text' => ['nullable', 'string', 'max:20000'],
            'expiration_date' => ['nullable', 'date'],
        ];
    }
}
