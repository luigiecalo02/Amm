import type { InscriptionFormData } from '@/types';

const digits = (value: unknown): string => String(value ?? '').replace(/\D+/g, '');

export function inscriptionWarnings(form: InscriptionFormData, readDocumentNumber = '', isPassenger = false): string[] {
    const warnings: string[] = [];
    const documentNumber = digits(form.document_number);
    const read = digits(readDocumentNumber);

    if (read !== '' && documentNumber !== '' && read !== documentNumber) {
        warnings.push(`El número de documento no coincide con el que se leyó en la cédula (${read}).`);
    }

    if (isPassenger || documentNumber === '') {
        return warnings;
    }

    const license = digits(form.license_document_number);
    if (license !== '' && license !== documentNumber) {
        warnings.push('La identificación de la licencia no coincide con el número de documento.');
    }

    const owner = digits(form.motorcycle?.owner_document_number);
    if (owner !== '' && owner !== documentNumber) {
        warnings.push('La identificación del propietario no coincide con el número de documento.');
    }

    return warnings;
}
