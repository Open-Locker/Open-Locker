import { privacyPolicyState } from './privacyPolicyState';

const policy = {
  type: 'privacy_policy' as const,
  version: 2,
  content: '<p>Text</p>',
  published_at: '2026-12-09T10:00:00+00:00',
};

describe('privacyPolicyState', () => {
  it('is loading until the first answer arrives', () => {
    expect(privacyPolicyState({ isLoading: true })).toEqual({ kind: 'loading' });
  });

  it('shows the policy the server returned', () => {
    expect(privacyPolicyState({ isLoading: false, data: policy })).toEqual({
      kind: 'ready',
      policy,
    });
  });

  it('tells the user when the server has published no policy', () => {
    // 404 is an answer, not a failure: retrying will not help.
    expect(privacyPolicyState({ isLoading: false, error: { status: 404, data: {} } })).toEqual({
      kind: 'notPublished',
    });
  });

  it('reports other errors with their status so the user can retry', () => {
    expect(privacyPolicyState({ isLoading: false, error: { status: 500, data: {} } })).toEqual({
      kind: 'failed',
      status: '500',
    });
    expect(
      privacyPolicyState({ isLoading: false, error: { status: 'FETCH_ERROR', error: 'offline' } }),
    ).toEqual({ kind: 'failed', status: 'FETCH_ERROR' });
  });

  it('treats an empty text like a missing policy', () => {
    expect(privacyPolicyState({ isLoading: false, data: { ...policy, content: '  ' } })).toEqual({
      kind: 'notPublished',
    });
  });
});
