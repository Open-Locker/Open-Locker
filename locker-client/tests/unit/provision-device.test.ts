import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test, type TestContext } from 'node:test';
import { DEFAULT_MQTT_BROKER_URL, provisionDevice } from '../../src/application/provision-device';
import { getOrCreateClientId } from '../../src/infrastructure/client-id';
import {
  MqttSchemaValidationError,
  parseProvisioningResponse,
} from '../../src/domain/mqtt-parsing';
import { PersistentStateCorruptedError } from '../../src/infrastructure/file-persistence';
import { systemTimer } from '../../src/infrastructure/scheduler';
import type { CredentialStorePort, DeviceCredentials } from '../../src/ports/config.port';
import type { MessageTransportPort, MqttTransportSettings } from '../../src/ports/mqtt.port';
import { assertMatchesSchema, readAsyncApiExample } from '../contract/jsonSchema';

const supportsUnixModes = process.platform !== 'win32';

test('default broker uses the verified production MQTTS endpoint', () => {
  assert.equal(DEFAULT_MQTT_BROKER_URL, 'mqtts://open-locker.cloud:8883');
});

class FakeMessageTransport implements MessageTransportPort {
  published: Array<{ topic: string; payload: string }> = [];
  private messageHandler: ((topic: string, payload: Buffer) => void) | null = null;

  async connect(): Promise<void> {}

  async disconnect(): Promise<void> {}

  async subscribe(): Promise<void> {}

  async publish(topic: string, payload: string): Promise<void> {
    this.published.push({ topic, payload });
  }

  onMessage(handler: (topic: string, payload: Buffer) => void): void {
    this.messageHandler = handler;
  }

  onConnected(_handler: () => void | Promise<void>): void {}

  emitMessage(topic: string, payload: Record<string, unknown>): void {
    this.messageHandler?.(topic, Buffer.from(JSON.stringify(payload)));
  }

  getConnectionState() {
    return 'connected' as const;
  }

  getTransportSettings(): MqttTransportSettings {
    return {
      clean: false,
      keepalive: 60,
      reconnectPeriod: 5000,
      connectTimeout: 30000,
      maxReconnectAttempts: 0,
    };
  }
}

class FakeCredentialStore implements CredentialStorePort {
  savedCredentials: DeviceCredentials | null = null;

  getCredentials() {
    return this.savedCredentials;
  }

  saveCredentials(credentials: DeviceCredentials): void {
    this.savedCredentials = credentials;
  }

  isProvisioned(): boolean {
    return this.savedCredentials !== null;
  }
}

test('client ID is created atomically and reused', (t) => {
  const file = createClientIdFile(t);

  const created = getOrCreateClientId(file);
  const reused = getOrCreateClientId(file);

  assert.match(created, /^locker-client-[a-f0-9]{8}$/);
  assert.equal(reused, created);
  assert.deepEqual(fs.readdirSync(path.dirname(file)), [path.basename(file)]);
});

test('existing client ID permissions are hardened on read', { skip: !supportsUnixModes }, (t) => {
  const file = createClientIdFile(t);
  fs.writeFileSync(file, 'locker-client-existing', { mode: 0o644 });
  fs.chmodSync(file, 0o644);

  assert.equal(getOrCreateClientId(file), 'locker-client-existing');
  assert.equal(fs.statSync(file).mode & 0o777, 0o600);
});

test('empty client ID fails closed and remains available for operator recovery', (t) => {
  const file = createClientIdFile(t);
  fs.writeFileSync(file, '  \n', 'utf8');

  assert.throws(
    () => getOrCreateClientId(file),
    (error: unknown) =>
      error instanceof PersistentStateCorruptedError && error.stateType === 'MQTT client ID',
  );
  assert.equal(fs.readFileSync(file, 'utf8'), '  \n');
});

test('invalid client ID fails closed instead of silently replacing identity', (t) => {
  const file = createClientIdFile(t);
  fs.writeFileSync(file, 'invalid client id', 'utf8');

  assert.throws(() => getOrCreateClientId(file), PersistentStateCorruptedError);
  assert.equal(fs.readFileSync(file, 'utf8'), 'invalid client id');
});

test('parseProvisioningResponse accepts AsyncAPI success example', () => {
  const example = readAsyncApiExample('provisioning-success.json');
  assertMatchesSchema('payloads/provisioning-success.json', example);

  const response = parseProvisioningResponse(example);
  assert.equal(response.status, 'success');
  if (response.status !== 'success') {
    assert.fail('Expected provisioning success response');
  }

  assert.equal(response.data.mqtt_user, 'hzv2uqMeZ0iMThq2ZCqM5uefe9OqoWtb');
  assert.equal(response.data.mqtt_password, 'super-secret-password');
  // The username is opaque; the locker namespace travels as its own field.
  assert.equal(response.data.locker_uuid, '11111111-1111-1111-1111-111111111111');
});

test('parseProvisioningResponse accepts AsyncAPI error example', () => {
  const example = readAsyncApiExample('provisioning-error.json');
  assertMatchesSchema('payloads/provisioning-error.json', example);

  const response = parseProvisioningResponse(example);
  assert.equal(response.status, 'error');
  if (response.status !== 'error') {
    assert.fail('Expected provisioning error response');
  }

  assert.equal(response.message, 'Invalid or expired provisioning token.');
});

test('parseProvisioningResponse rejects malformed replies', () => {
  assert.throws(
    () =>
      parseProvisioningResponse({
        status: 'success',
        timestamp: '2026-01-01T00:00:00.000Z',
        data: {
          mqtt_user: 'mqtt-user',
        },
      }),
    (error: unknown) => {
      assert.ok(error instanceof MqttSchemaValidationError);
      assert.match(error.message, /Malformed provisioning response/);
      assert.ok('fieldErrors' in error.validationErrors || 'formErrors' in error.validationErrors);
      return true;
    },
  );
});

test('provisionDevice saves credentials from a pre-locker_uuid backend reply', async () => {
  const previousUsername = process.env.MQTT_DEFAULT_USERNAME;
  const previousPassword = process.env.MQTT_DEFAULT_PASSWORD;
  process.env.MQTT_DEFAULT_USERNAME = 'default-user';
  process.env.MQTT_DEFAULT_PASSWORD = 'default-password';

  const transport = new FakeMessageTransport();
  const credentialStore = new FakeCredentialStore();

  try {
    const provisionPromise = provisionDevice({
      transport,
      brokerUrl: 'mqtt://localhost',
      clientId: 'prov-client-1',
      provisioningToken: 'token-1',
      credentialStore,
      timer: systemTimer,
    });

    setImmediate(() => {
      transport.emitMessage('locker/provisioning/reply/prov-client-1', {
        message_id: 'reply-1',
        status: 'success',
        timestamp: '2026-01-01T00:00:00.000Z',
        data: {
          mqtt_user: 'mqtt-user',
          mqtt_password: 'mqtt-password',
        },
      });
    });

    await assert.doesNotReject(provisionPromise);

    assert.equal(transport.published.length, 1);
    assert.equal(transport.published[0].topic, 'locker/register/token-1');

    const payload = JSON.parse(transport.published[0].payload) as {
      client_id?: string;
      message_id?: string;
      timestamp?: string;
    };

    assert.equal(payload.client_id, 'prov-client-1');
    assert.equal(typeof payload.message_id, 'string');
    assert.equal(typeof payload.timestamp, 'string');
    assertMatchesSchema('messages/provisioning-request.json', payload);
    assert.deepEqual(credentialStore.savedCredentials, {
      username: 'mqtt-user',
      password: 'mqtt-password',
      // No locker_uuid in this reply, so it falls back to the username — which is
      // what a backend from before per-provisioning identities sends.
      lockerUuid: 'mqtt-user',
    });
    assert.equal(credentialStore.isProvisioned(), true);
  } finally {
    if (previousUsername === undefined) {
      delete process.env.MQTT_DEFAULT_USERNAME;
    } else {
      process.env.MQTT_DEFAULT_USERNAME = previousUsername;
    }

    if (previousPassword === undefined) {
      delete process.env.MQTT_DEFAULT_PASSWORD;
    } else {
      process.env.MQTT_DEFAULT_PASSWORD = previousPassword;
    }
  }
});

test('provisionDevice rejects contract-shaped error reply', async () => {
  const previousUsername = process.env.MQTT_DEFAULT_USERNAME;
  const previousPassword = process.env.MQTT_DEFAULT_PASSWORD;
  process.env.MQTT_DEFAULT_USERNAME = 'default-user';
  process.env.MQTT_DEFAULT_PASSWORD = 'default-password';

  const transport = new FakeMessageTransport();

  try {
    const provisionPromise = provisionDevice({
      transport,
      brokerUrl: 'mqtt://localhost',
      clientId: 'prov-client-1',
      provisioningToken: 'token-1',
      credentialStore: new FakeCredentialStore(),
      timer: systemTimer,
    });

    setImmediate(() => {
      transport.emitMessage('locker/provisioning/reply/prov-client-1', {
        message_id: 'reply-1',
        status: 'error',
        timestamp: '2026-01-01T00:00:00.000Z',
        message: 'Invalid or expired provisioning token.',
      });
    });

    await assert.rejects(provisionPromise, /Invalid or expired provisioning token\./);
  } finally {
    if (previousUsername === undefined) {
      delete process.env.MQTT_DEFAULT_USERNAME;
    } else {
      process.env.MQTT_DEFAULT_USERNAME = previousUsername;
    }

    if (previousPassword === undefined) {
      delete process.env.MQTT_DEFAULT_PASSWORD;
    } else {
      process.env.MQTT_DEFAULT_PASSWORD = previousPassword;
    }
  }
});

function createClientIdFile(t: TestContext): string {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'open-locker-client-id-'));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  return path.join(directory, '.mqtt-client-id');
}

test('provisionDevice keeps an opaque username and its locker uuid apart', async () => {
  const previousUsername = process.env.MQTT_DEFAULT_USERNAME;
  const previousPassword = process.env.MQTT_DEFAULT_PASSWORD;
  process.env.MQTT_DEFAULT_USERNAME = 'default-user';
  process.env.MQTT_DEFAULT_PASSWORD = 'default-password';

  const transport = new FakeMessageTransport();
  const credentialStore = new FakeCredentialStore();

  try {
    const provisionPromise = provisionDevice({
      transport,
      brokerUrl: 'mqtt://localhost',
      clientId: 'prov-client-2',
      provisioningToken: 'token-2',
      credentialStore,
      timer: systemTimer,
    });

    setImmediate(() => {
      transport.emitMessage('locker/provisioning/reply/prov-client-2', {
        message_id: 'reply-2',
        status: 'success',
        timestamp: '2026-01-01T00:00:00.000Z',
        data: {
          mqtt_user: 'hzv2uqMeZ0iMThq2ZCqM5uefe9OqoWtb',
          mqtt_password: 'mqtt-password',
          locker_uuid: '019e5a20-8a02-718d-9146-a8a656edabbd',
        },
      });
    });

    await assert.doesNotReject(provisionPromise);

    assert.deepEqual(credentialStore.savedCredentials, {
      username: 'hzv2uqMeZ0iMThq2ZCqM5uefe9OqoWtb',
      password: 'mqtt-password',
      lockerUuid: '019e5a20-8a02-718d-9146-a8a656edabbd',
    });
  } finally {
    if (previousUsername === undefined) {
      delete process.env.MQTT_DEFAULT_USERNAME;
    } else {
      process.env.MQTT_DEFAULT_USERNAME = previousUsername;
    }
    if (previousPassword === undefined) {
      delete process.env.MQTT_DEFAULT_PASSWORD;
    } else {
      process.env.MQTT_DEFAULT_PASSWORD = previousPassword;
    }
  }
});

test('provisionDevice times out when the injected timer fires before a reply', async () => {
  const previousUsername = process.env.MQTT_DEFAULT_USERNAME;
  const previousPassword = process.env.MQTT_DEFAULT_PASSWORD;
  process.env.MQTT_DEFAULT_USERNAME = 'default-user';
  process.env.MQTT_DEFAULT_PASSWORD = 'default-password';

  const credentialStore = new FakeCredentialStore();
  const requestedDelays: number[] = [];

  try {
    await assert.rejects(
      provisionDevice({
        transport: new FakeMessageTransport(),
        brokerUrl: 'mqtt://localhost',
        clientId: 'prov-client-timeout',
        provisioningToken: 'token-timeout',
        credentialStore,
        timer: {
          after(delayMs, fn) {
            requestedDelays.push(delayMs);
            queueMicrotask(fn);
            return () => {};
          },
          every: () => () => {},
        },
      }),
      /Provisioning timed out/,
    );
    assert.deepEqual(requestedDelays, [30_000]);
    assert.equal(credentialStore.isProvisioned(), false);
  } finally {
    if (previousUsername === undefined) {
      delete process.env.MQTT_DEFAULT_USERNAME;
    } else {
      process.env.MQTT_DEFAULT_USERNAME = previousUsername;
    }

    if (previousPassword === undefined) {
      delete process.env.MQTT_DEFAULT_PASSWORD;
    } else {
      process.env.MQTT_DEFAULT_PASSWORD = previousPassword;
    }
  }
});
