<?php

namespace App\Support;

final class InscriptionDocumentFields
{
    /**
     * @return array<string, list<string>>
     */
    public static function for(?string $documentType): array
    {
        return match ($documentType) {
            'cedula' => [
                'first_name' => ['first_name', 'registered.first_name'],
                'middle_name' => ['middle_name', 'registered.middle_name'],
                'last_name' => ['last_name', 'registered.last_name'],
                'second_last_name' => ['second_last_name', 'registered.second_last_name'],
                'document_type' => ['document_type', 'registered.document_type'],
                'document_number' => ['document_number', 'registered.document_number'],
                'document_issued_in' => ['document_issued_in'],
            ],
            'licencia' => [
                'license_document_number' => ['license_document_number'],
                'license_expiration' => ['license_expiration'],
                'license_categories' => ['license_categories'],
            ],
            'tarjeta-propiedad' => [
                'brand' => ['motorcycle.brand'],
                'line' => ['motorcycle.line', 'motorcycle.model'],
                'model' => ['motorcycle.line', 'motorcycle.model'],
                'year' => ['motorcycle.year'],
                'color' => ['motorcycle.color'],
                'engine_displacement' => ['motorcycle.engine_displacement'],
                'plate' => ['motorcycle.plate'],
                'owner_name' => ['motorcycle.owner_name'],
                'owner_document_number' => ['motorcycle.owner_document_number'],
            ],
            'soat' => [
                'soat_expiration' => ['soat_expiration'],
            ],
            'tecnomecanica' => [
                'tecnomecanica_expiration' => ['tecnomecanica_expiration'],
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $extracted
     * @return array<string, mixed>
     */
    public static function only(?string $documentType, array $extracted): array
    {
        return array_intersect_key($extracted, self::for($documentType));
    }

    /**
     * @param  array<string, mixed>  $form
     * @param  array<string, mixed>  $extracted
     * @return array<string, mixed>
     */
    public static function apply(?string $documentType, array $form, array $extracted): array
    {
        foreach (self::for($documentType) as $key => $paths) {
            $value = $extracted[$key] ?? null;

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            foreach ($paths as $path) {
                data_set($form, $path, $value);
            }
        }

        return $form;
    }
}
