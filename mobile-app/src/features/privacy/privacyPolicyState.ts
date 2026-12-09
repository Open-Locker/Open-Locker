import type { PrivacyPolicy } from '@/src/store/generatedApi';

export type PrivacyPolicyState =
  | { kind: 'loading' }
  | { kind: 'ready'; policy: PrivacyPolicy }
  | { kind: 'notPublished' }
  | { kind: 'failed'; status: string };

type Query = {
  isLoading: boolean;
  data?: PrivacyPolicy;
  error?: unknown;
};

function errorStatus(error: unknown): string | null {
  if (!error || typeof error !== 'object' || !('status' in error)) return null;
  return String(error.status);
}

/** What the privacy policy screen shows for the result of `GET /privacy-policy` (ADR-0090). */
export function privacyPolicyState({ isLoading, data, error }: Query): PrivacyPolicyState {
  if (isLoading) return { kind: 'loading' };

  const status = errorStatus(error);
  // The server answers 404 when its operator has not published a policy; retrying will not help.
  if (status === '404') return { kind: 'notPublished' };
  if (error) return { kind: 'failed', status: status ?? 'unknown' };

  if (!data || data.content.trim() === '') return { kind: 'notPublished' };
  return { kind: 'ready', policy: data };
}
