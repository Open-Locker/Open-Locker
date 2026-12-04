import {
  authReducer,
  clearCredentials,
  markSessionExpired,
  restoreAuth,
  setCredentials,
} from './authSlice';

const initialState = {
  token: null,
  userName: null,
  isLoading: true,
  sessionExpired: false,
};

describe('authReducer initial state', () => {
  it('starts with no credentials, loading, and no expired flag', () => {
    expect(authReducer(undefined, { type: '@@init' })).toEqual(initialState);
  });
});

describe('restoreAuth', () => {
  it('applies persisted token and user name and finishes loading', () => {
    const state = authReducer(
      initialState,
      restoreAuth({ token: 'persisted-token', userName: 'Ada Lovelace' }),
    );

    expect(state).toEqual({
      token: 'persisted-token',
      userName: 'Ada Lovelace',
      isLoading: false,
      sessionExpired: false,
    });
  });

  it('accepts null persisted credentials and still clears loading', () => {
    const state = authReducer(initialState, restoreAuth({ token: null, userName: null }));

    expect(state).toEqual({
      token: null,
      userName: null,
      isLoading: false,
      sessionExpired: false,
    });
  });

  it('does not clear an existing sessionExpired flag', () => {
    const expired = authReducer(initialState, markSessionExpired());

    const state = authReducer(
      expired,
      restoreAuth({ token: 'persisted-token', userName: 'Ada Lovelace' }),
    );

    expect(state).toEqual({
      token: 'persisted-token',
      userName: 'Ada Lovelace',
      isLoading: false,
      sessionExpired: true,
    });
  });
});

describe('setCredentials', () => {
  it('stores token and user name, clears loading, and resets session expiry', () => {
    const afterExpiry = authReducer(initialState, markSessionExpired());

    const state = authReducer(
      afterExpiry,
      setCredentials({ token: 'fresh-token', userName: 'Grace Hopper' }),
    );

    expect(state).toEqual({
      token: 'fresh-token',
      userName: 'Grace Hopper',
      isLoading: false,
      sessionExpired: false,
    });
  });
});

describe('clearCredentials', () => {
  it('removes credentials, clears loading, and resets session expiry', () => {
    const loggedIn = authReducer(
      initialState,
      setCredentials({ token: 'token', userName: 'User' }),
    );
    const expired = authReducer(loggedIn, markSessionExpired());

    const state = authReducer(expired, clearCredentials());

    expect(state).toEqual({
      token: null,
      userName: null,
      isLoading: false,
      sessionExpired: false,
    });
  });
});

describe('markSessionExpired', () => {
  it('clears credentials, finishes loading, and sets sessionExpired', () => {
    const loggedIn = authReducer(
      initialState,
      setCredentials({ token: 'stale-token', userName: 'User' }),
    );

    const state = authReducer(loggedIn, markSessionExpired());

    expect(state).toEqual({
      token: null,
      userName: null,
      isLoading: false,
      sessionExpired: true,
    });
  });
});
