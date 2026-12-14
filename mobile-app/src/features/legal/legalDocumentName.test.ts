import { resources } from '@/src/i18n/resources';
import type { LegalDocumentType } from '@/src/store/generatedApi';
import { legalDocumentNameKey } from './legalDocumentName';

const types: LegalDocumentType[] = ['terms', 'privacy_policy'];

describe('legalDocumentNameKey', () => {
  it.each(Object.keys(resources) as (keyof typeof resources)[])(
    'names every document type in %s',
    (language) => {
      const names = resources[language].translation.legalDocuments as Record<string, string>;

      for (const type of types) {
        const [, key] = legalDocumentNameKey(type).split('.');
        expect(names[key]).toEqual(expect.any(String));
      }
    },
  );

  it('uses the server type as the translation key', () => {
    expect(legalDocumentNameKey('terms')).toBe('legalDocuments.terms');
    expect(legalDocumentNameKey('privacy_policy')).toBe('legalDocuments.privacy_policy');
  });
});
