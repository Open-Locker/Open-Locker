import type { ChannelAuthorizationData } from 'pusher-js/types/src/core/auth/options';

import { createEcho } from './echo';

type EchoOptions = {
  broadcaster: string;
  Pusher: unknown;
  key: string;
  wsHost: string;
  wsPort: number;
  wssPort: number;
  forceTLS: boolean;
  enabledTransports: string[];
  authorizer: (channel: { name: string }) => {
    authorize: (
      socketId: string,
      callback: (error: Error | null, data: ChannelAuthorizationData | null) => void,
    ) => void;
  };
};

const mockEchoConstructor = jest.fn();

jest.mock('laravel-echo', () => ({
  __esModule: true,
  default: jest.fn((options: EchoOptions) => {
    mockEchoConstructor(options);
    return {};
  }),
}));

const mockGetApiBaseUrl = jest.fn();

jest.mock('@/src/api/baseUrl', () => ({
  getApiBaseUrl: () => mockGetApiBaseUrl(),
}));

const reverbHttps = {
  key: 'reverb-app-key',
  host: 'ws.locker.example.org',
  port: 443,
  scheme: 'https',
} as const;

const reverbHttp = {
  key: 'local-key',
  host: '127.0.0.1',
  port: 8080,
  scheme: 'http',
} as const;

function lastEchoOptions(): EchoOptions {
  const call = mockEchoConstructor.mock.calls.at(-1);
  if (!call) {
    throw new Error('Echo constructor was not called');
  }
  return call[0] as EchoOptions;
}

async function authorizeChannel(
  channelName: string,
  socketId: string,
): Promise<{
  callback: jest.Mock;
  fetchMock: jest.Mock;
}> {
  const options = lastEchoOptions();
  const callback = jest.fn();
  const fetchMock = globalThis.fetch as jest.Mock;

  options.authorizer({ name: channelName }).authorize(socketId, callback);
  await new Promise<void>((resolve) => {
    setImmediate(resolve);
  });

  return { callback, fetchMock };
}

describe('createEcho', () => {
  const originalFetch = globalThis.fetch;

  beforeEach(() => {
    jest.clearAllMocks();
    mockGetApiBaseUrl.mockReturnValue('https://open-locker.cloud/api');
    globalThis.fetch = jest.fn();
  });

  afterEach(() => {
    globalThis.fetch = originalFetch;
  });

  it('configures Reverb with TLS for https and the Pusher client', () => {
    createEcho('sanctum-token', reverbHttps);

    expect(lastEchoOptions()).toMatchObject({
      broadcaster: 'reverb',
      key: 'reverb-app-key',
      wsHost: 'ws.locker.example.org',
      wsPort: 443,
      wssPort: 443,
      forceTLS: true,
      enabledTransports: ['ws', 'wss'],
    });
    expect(lastEchoOptions().Pusher).toBeDefined();
  });

  it('disables forceTLS when the advertised scheme is http', () => {
    createEcho('sanctum-token', reverbHttp);

    expect(lastEchoOptions().forceTLS).toBe(false);
  });

  it('POSTs channel auth to the app origin without the /api suffix', async () => {
    mockGetApiBaseUrl.mockReturnValue('https://Custom-Host.example/API/');
    (globalThis.fetch as jest.Mock).mockResolvedValue({
      ok: true,
      json: async () => ({ auth: 'signed' }),
    });

    createEcho('my-bearer-token', reverbHttps);
    await authorizeChannel('private-users.1', 'socket.42');

    expect(globalThis.fetch).toHaveBeenCalledWith('https://Custom-Host.example/broadcasting/auth', {
      method: 'POST',
      headers: {
        Authorization: 'Bearer my-bearer-token',
        Accept: 'application/json',
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        socket_id: 'socket.42',
        channel_name: 'private-users.1',
      }),
    });
  });

  it('invokes the authorizer callback with JSON data on a successful response', async () => {
    const authPayload = { auth: 'app-key:signature', channel_data: '{"user_id":1}' };
    (globalThis.fetch as jest.Mock).mockResolvedValue({
      ok: true,
      json: async () => authPayload,
    });

    createEcho('token', reverbHttps);
    const { callback } = await authorizeChannel('private-test', 'socket-1');

    expect(callback).toHaveBeenCalledWith(null, authPayload);
  });

  it.each([401, 403])(
    'invokes the authorizer callback with an error when auth returns %i',
    async (status) => {
      (globalThis.fetch as jest.Mock).mockResolvedValue({
        ok: false,
        status,
        json: async () => ({ message: 'Forbidden' }),
      });

      createEcho('token', reverbHttps);
      const { callback } = await authorizeChannel('private-test', 'socket-1');

      expect(callback).toHaveBeenCalledTimes(1);
      const [error, data] = callback.mock.calls[0];
      expect(data).toBeNull();
      expect(error).toBeInstanceOf(Error);
      expect((error as Error).message).toContain(String(status));
    },
  );

  it('invokes the authorizer callback with an error when fetch rejects', async () => {
    const networkError = new Error('network down');
    (globalThis.fetch as jest.Mock).mockRejectedValue(networkError);

    createEcho('token', reverbHttps);
    const { callback } = await authorizeChannel('private-test', 'socket-1');

    expect(callback).toHaveBeenCalledWith(networkError, null);
  });
});
