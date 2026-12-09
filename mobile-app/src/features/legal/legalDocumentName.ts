import type { LegalDocumentType } from '@/src/store/generatedApi';

/**
 * The server sends only the document type. The app translates its name, so
 * admins cannot give the terms or the privacy policy a wrong name.
 */
export function legalDocumentNameKey(
  type: LegalDocumentType,
): `legalDocuments.${LegalDocumentType}` {
  return `legalDocuments.${type}`;
}
