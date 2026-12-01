import { isOpenableTermsLink } from './termsLink';

describe('isOpenableTermsLink', () => {
  it.each([
    'https://open-locker.org/privacy-policy/',
    'http://example.org',
    'mailto:a@b.de',
    'tel:+4930123',
  ])('allows %s', (href) => {
    expect(isOpenableTermsLink(href)).toBe(true);
  });

  it.each([
    'javascript:alert(1)',
    'open-locker://compartments',
    'file:///etc/hosts',
    '/relative',
    '',
  ])('rejects %s', (href) => {
    expect(isOpenableTermsLink(href)).toBe(false);
  });
});
