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

const authFetchExpectation = {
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
};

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
    expect(typeof lastEchoOptions().Pusher).toBe('function');
  });

  it('disables forceTLS when the advertised scheme is http', () => {
    createEcho('sanctum-token', reverbHttp);

    expect(lastEchoOptions().forceTLS).toBe(false);
  });

  it.each([
    ['https://open-locker.cloud/api', 'https://open-locker.cloud/broadcasting/auth'],
    ['https://Custom-Host.example/API/', 'https://Custom-Host.example/broadcasting/auth'],
    ['https://open-locker.cloud', 'https://open-locker.cloud/broadcasting/auth'],
    ['https://api.example.com/api', 'https://api.example.com/broadcasting/auth'],
  ])(
    'POSTs channel auth to %s as %s without stripping host segments',
    async (apiBaseUrl, expectedAuthUrl) => {
      mockGetApiBaseUrl.mockReturnValue(apiBaseUrl);
      (globalThis.fetch as jest.Mock).mockResolvedValue({
        ok: true,
        json: async () => ({ auth: 'signed' }),
      });

      createEcho('my-bearer-token', reverbHttps);
      await authorizeChannel('private-users.1', 'socket.42');

      expect(globalThis.fetch).toHaveBeenCalledWith(expectedAuthUrl, authFetchExpectation);
    },
  );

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

  it('invokes the authorizer callback when a 2xx response body is not JSON', async () => {
    const syntaxError = new SyntaxError('Unexpected token <');
    (globalThis.fetch as jest.Mock).mockResolvedValue({
      ok: true,
      status: 200,
      json: jest.fn().mockRejectedValue(syntaxError),
    });

    createEcho('token', reverbHttps);
    const { callback } = await authorizeChannel('private-test', 'socket-1');

    expect(callback).toHaveBeenCalledTimes(1);
    expect(callback).toHaveBeenCalledWith(syntaxError, null);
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
      expect((error as Error).message).toBe(`broadcasting/auth failed: ${status}`);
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

describe('createEcho Pusher constructor resolution', () => {
  type JestNodeRequire = {
    (id: string): unknown;
    resolve: (request: string) => string;
    cache: Record<string, unknown>;
  };

  const nodeRequire = require as unknown as JestNodeRequire;

  function createEchoWithPusherModule(pusherModule: Record<string, unknown>): EchoOptions {
    mockEchoConstructor.mockClear();

    jest.isolateModules(() => {
      jest.doMock('pusher-js', () => pusherModule);

      const echoModulePath = nodeRequire.resolve('./echo');
      delete nodeRequire.cache[echoModulePath];
      try {
        delete nodeRequire.cache[nodeRequire.resolve('pusher-js')];
      } catch {
        // pusher-js may not be cached yet in this isolated registry
      }

      const { createEcho: freshCreateEcho } = nodeRequire('./echo') as typeof import('./echo');
      freshCreateEcho('token', reverbHttps);
    });

    return lastEchoOptions();
  }

  it('prefers the named Pusher export when both named and default exist', () => {
    const namedPusher = jest.fn();
    const defaultPusher = jest.fn();

    const options = createEchoWithPusherModule({
      Pusher: namedPusher,
      default: defaultPusher,
    });

    expect(options.Pusher).toBe(namedPusher);
    expect(options.Pusher).not.toBe(defaultPusher);
  });

  it('uses the default export when the named Pusher export is absent', () => {
    const defaultPusher = jest.fn();

    const options = createEchoWithPusherModule({
      __esModule: true,
      default: defaultPusher,
    });

    expect(options.Pusher).toBe(defaultPusher);
  });
});
