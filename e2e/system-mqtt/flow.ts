/**
 * Drives one provisioned locker through the real MQTT wire.
 *
 * The simulator is createSimulatorApp: production use cases, with
 * InMemoryLockerBus instead of RS485. Mosquitto authenticates every session
 * through mosquitto-go-auth against /api/mosq/*.
 */
import fs from 'fs';
import mqtt from 'mqtt';
import type { MqttClient } from 'mqtt';
import { SimulatorCredentialCache } from '../../locker-client/src/adapters/simulator/simulator-credential-cache';
import { loadScenario } from '../../locker-client/src/adapters/simulator/scenario';
import { createSimulatorApp } from '../../locker-client/src/bootstrap/createSimulatorApp';
import type { SimulatorContext } from '../../locker-client/src/bootstrap/createSimulatorApp';

interface Fixture {
  api_base: string;
  broker_url: string;
  mosq_secret: string;
  provisioning_username: string;
  provisioning_password: string;
  backend_username: string;
  backend_password: string;
  email: string;
  password: string;
  compartment_id: string;
  locker_bank_id: string;
  provisioning_token: string;
}

interface CompartmentView {
  id: string;
  door_state: string;
}

interface LockerBankView {
  id: string;
  connection_status: string;
  compartments: CompartmentView[];
}

interface AccessibleBody {
  locker_banks: LockerBankView[];
}

interface OpenDecisionBody {
  status: boolean;
  command_id: string;
  state: string;
}

interface OpenStatusBody {
  state: string;
  authorization_type: string | null;
  error_code: string | null;
}

const fixturePath = process.env.E2E_FIXTURE ?? '';
const scenarioPath = process.env.E2E_SCENARIO ?? '';
const credentialsPath = process.env.E2E_CREDENTIALS ?? '';

function readFixture(): Fixture {
  return JSON.parse(fs.readFileSync(fixturePath, 'utf8')) as Fixture;
}

const fixture = readFixture();

async function api(
  path: string,
  init: { method?: string; token?: string; body?: unknown } = {},
): Promise<{ status: number; body: unknown }> {
  const headers = new Headers();
  headers.set('Accept', 'application/json');
  if (init.body !== undefined) {
    headers.set('Content-Type', 'application/json');
  }
  if (init.token) {
    headers.set('Authorization', `Bearer ${init.token}`);
  }

  const response = await fetch(`${fixture.api_base}${path}`, {
    method: init.method ?? 'GET',
    headers,
    body: init.body === undefined ? undefined : JSON.stringify(init.body),
  });
  const text = await response.text();

  return {
    status: response.status,
    body: text === '' ? null : (JSON.parse(text) as unknown),
  };
}

function bankFrom(body: unknown): { connectionStatus: string; doorState: string } {
  if (!isAccessible(body)) {
    throw new Error(`unexpected compartments payload: ${JSON.stringify(body)}`);
  }

  const bank = body.locker_banks.find((candidate) => candidate.id === fixture.locker_bank_id);
  const compartment = bank?.compartments.find((candidate) => candidate.id === fixture.compartment_id);
  if (!bank || !compartment) {
    throw new Error(`bank or compartment missing: ${JSON.stringify(body)}`);
  }

  return { connectionStatus: bank.connection_status, doorState: compartment.door_state };
}

function isAccessible(body: unknown): body is AccessibleBody {
  return (
    typeof body === 'object' &&
    body !== null &&
    'locker_banks' in body &&
    Array.isArray((body as { locker_banks: unknown }).locker_banks)
  );
}

async function readView(token: string): Promise<{ connectionStatus: string; doorState: string }> {
  const response = await api('/api/compartments', { token });
  if (response.status !== 200) {
    throw new Error(`GET /api/compartments -> ${response.status} ${JSON.stringify(response.body)}`);
  }

  return bankFrom(response.body);
}

class ProbeFailed extends Error {}

async function waitFor(
  label: string,
  timeoutMs: number,
  probe: () => Promise<boolean>,
): Promise<void> {
  const started = Date.now();
  let lastDetail = '';

  while (Date.now() - started < timeoutMs) {
    try {
      if (await probe()) {
        console.log(`PASS ${label}`);
        return;
      }
    } catch (error) {
      if (error instanceof ProbeFailed) {
        throw error;
      }
      lastDetail = error instanceof Error ? error.message : String(error);
    }
    await new Promise((resolve) => setTimeout(resolve, 250));
  }

  throw new Error(`timed out waiting for ${label}${lastDetail ? `: ${lastDetail}` : ''}`);
}

async function assertBrokerRejects(label: string, username?: string, password?: string): Promise<void> {
  const client = mqtt.connect(fixture.broker_url, {
    username,
    password,
    clientId: `e2e-reject-${Math.random().toString(16).slice(2, 10)}`,
    connectTimeout: 8_000,
    reconnectPeriod: 0,
    protocolVersion: 4,
  });

  const rejected = await new Promise<string>((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('connect timed out')), 8_000);
    client.once('connect', () => {
      clearTimeout(timer);
      resolve('accepted');
    });
    client.once('error', (error: Error) => {
      clearTimeout(timer);
      resolve(error.message);
    });
  }).finally(() => {
    client.end(true);
  });

  // mqtt.js 5 maps CONNACK 4 to "Bad username or password" (one word). A connack
  // timeout contains "connack" and must still fail.
  if (
    rejected === 'accepted' ||
    /timeout/i.test(rejected) ||
    !/not authorized|bad user ?name or password/i.test(rejected)
  ) {
    throw new Error(`${label}: expected the broker to reject the session, got ${rejected}`);
  }

  console.log(`PASS ${label}`);
}

async function assertMosqHttp(
  label: string,
  path: 'auth' | 'acl',
  payload: Record<string, unknown>,
  expectedStatus: number,
): Promise<void> {
  const response = await api(`/api/mosq/${path}?mosq_secret=${encodeURIComponent(fixture.mosq_secret)}`, {
    method: 'POST',
    body: payload,
  });

  if (response.status !== expectedStatus) {
    throw new Error(
      `${label}: /api/mosq/${path} -> ${response.status} ${JSON.stringify(response.body)}, expected ${expectedStatus}`,
    );
  }

  console.log(`PASS ${label}`);
}

interface IssuedIdentity {
  username: string;
  password: string;
  lockerUuid: string;
}

async function openSession(username: string, password: string, clientId: string): Promise<MqttClient> {
  const client = await mqtt.connectAsync(fixture.broker_url, {
    username,
    password,
    clientId,
    connectTimeout: 8_000,
    reconnectPeriod: 0,
    protocolVersion: 4,
  });
  client.on('error', () => {
    // Publish and subscribe report denial. An unhandled error event would crash the process.
  });

  return client;
}

async function delay(ms: number): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, ms));
}

async function arrives(inbox: string[], token: string, timeoutMs: number): Promise<boolean> {
  const started = Date.now();
  while (Date.now() - started < timeoutMs) {
    if (inbox.some((entry) => entry.includes(token))) {
      return true;
    }
    await delay(50);
  }

  return inbox.some((entry) => entry.includes(token));
}

async function publishOrDenial(client: MqttClient, topic: string, payload: string): Promise<'published' | 'denied'> {
  try {
    await client.publishAsync(topic, payload, { qos: 1 });
    return 'published';
  } catch (error) {
    const message = error instanceof Error ? error.message : String(error);
    if (/timeout/i.test(message)) {
      throw new Error(`publish to ${topic} timed out: ${message}`);
    }

    return 'denied';
  }
}

/**
 * Proves Mosquitto and mosquitto-go-auth enforce the device ACL on the wire.
 *
 * The backend user may subscribe to a topic the device must not publish, and
 * may publish a topic the device must not receive. A positive delivery on an
 * allowed topic makes a broken or bypassed aclcheck fail this check: the
 * forbidden payload would arrive.
 */
async function assertBrokerEnforcesDeviceAcl(issued: IssuedIdentity): Promise<void> {
  const forbidden = 'locker/00000000-0000-0000-0000-000000000000/command';
  const allowed = `locker/${issued.lockerUuid}/event`;
  const ownCommand = `locker/${issued.lockerUuid}/command`;
  const stamp = Date.now().toString(16);
  const allowedToken = `e2e-acl-allowed-${stamp}`;
  const forbiddenToken = `e2e-acl-forbidden-${stamp}`;
  const ownToken = `e2e-acl-own-${stamp}`;
  const foreignToken = `e2e-acl-foreign-${stamp}`;
  const clients: MqttClient[] = [];

  try {
    const backend = await openSession(fixture.backend_username, fixture.backend_password, 'e2e-acl-backend');
    clients.push(backend);
    const device = await openSession(issued.username, issued.password, 'e2e-acl-device');
    clients.push(device);

    const backendInbox: string[] = [];
    const deviceInbox: string[] = [];
    backend.on('message', (_topic, payload) => {
      backendInbox.push(payload.toString());
    });
    device.on('message', (_topic, payload) => {
      deviceInbox.push(payload.toString());
    });

    const backendGrants = await backend.subscribeAsync([allowed, forbidden], { qos: 1 });
    if (backendGrants.some((grant) => grant.qos >= 128)) {
      throw new Error(`backend listener was denied a subscription: ${JSON.stringify(backendGrants)}`);
    }

    const allowedPublish = await publishOrDenial(device, allowed, allowedToken);
    if (allowedPublish !== 'published' || !(await arrives(backendInbox, allowedToken, 4_000))) {
      throw new Error('broker did not deliver a device publish on an allowed topic');
    }
    console.log('PASS broker delivers a device publish on an allowed topic');

    const forbiddenPublish = await publishOrDenial(device, forbidden, forbiddenToken);
    if (await arrives(backendInbox, forbiddenToken, 1_500)) {
      throw new Error('broker delivered a device publish on a forbidden command topic');
    }
    console.log(
      forbiddenPublish === 'denied'
        ? 'PASS broker denies a device publish on a foreign command topic'
        : 'PASS broker drops a device publish on a foreign command topic',
    );

    let subscriber = device;
    if (!device.connected) {
      subscriber = await openSession(issued.username, issued.password, 'e2e-acl-device-sub');
      clients.push(subscriber);
      subscriber.on('message', (_topic, payload) => {
        deviceInbox.push(payload.toString());
      });
    }

    const ownGrants = await subscriber.subscribeAsync(ownCommand, { qos: 1 });
    if (ownGrants.some((grant) => grant.qos >= 128)) {
      throw new Error('device was denied its own command topic');
    }
    await backend.publishAsync(ownCommand, ownToken, { qos: 1 });
    if (!(await arrives(deviceInbox, ownToken, 4_000))) {
      throw new Error('device did not receive a probe on its own command topic');
    }
    console.log('PASS broker delivers a command-topic probe to the device');

    let subscribeDenied = false;
    try {
      const grants = await subscriber.subscribeAsync(forbidden, { qos: 1 });
      subscribeDenied = grants.some((grant) => grant.qos >= 128);
    } catch (error) {
      const message = error instanceof Error ? error.message : String(error);
      if (/timeout/i.test(message)) {
        throw new Error(`forbidden subscribe timed out: ${message}`);
      }
      subscribeDenied = true;
    }

    if (!subscriber.connected) {
      console.log('PASS broker denies a device subscription to a foreign command topic');
      return;
    }

    await backend.publishAsync(forbidden, foreignToken, { qos: 1 });
    if (await arrives(deviceInbox, foreignToken, 1_500)) {
      throw new Error('broker delivered a foreign command topic to the device');
    }
    console.log(
      subscribeDenied
        ? 'PASS broker denies a device subscription to a foreign command topic'
        : 'PASS broker drops a foreign command topic for the device',
    );
  } finally {
    for (const client of clients) {
      client.end(true);
    }
  }
}

function writeScenario(): void {
  const scenario = [
    `broker_url: ${fixture.broker_url}`,
    'banks:',
    '  - name: e2e',
    `    provisioning_token: ${fixture.provisioning_token}`,
    '    heartbeat_interval_seconds: 1',
    '    latency_ms: 0',
    '    compartments:',
    '      - compartment_number: 1',
    '        slaveId: 1',
    '        address: 0',
    '        door_state: closed',
    '',
  ].join('\n');

  fs.writeFileSync(scenarioPath, scenario, { encoding: 'utf8', mode: 0o600 });
}

async function main(): Promise<void> {
  process.env.MQTT_DEFAULT_USERNAME = fixture.provisioning_username;
  process.env.MQTT_DEFAULT_PASSWORD = fixture.provisioning_password;
  process.env.OTEL_SDK_DISABLED = 'true';

  const login = await api('/api/login', {
    method: 'POST',
    body: { email: fixture.email, password: fixture.password },
  });
  if (login.status !== 200 || !isRecord(login.body) || typeof login.body.token !== 'string') {
    throw new Error(`login failed: ${login.status} ${JSON.stringify(login.body)}`);
  }
  const token = login.body.token;
  console.log('PASS authenticated user login');

  const before = await readView(token);
  if (before.connectionStatus !== 'offline' || before.doorState !== 'unknown') {
    throw new Error(`expected an offline bank with an unknown door, saw ${before.connectionStatus}/${before.doorState}`);
  }
  console.log('PASS bank is offline and the door is unknown before the simulator connects');

  writeScenario();
  const scenario = loadScenario(scenarioPath);
  let simulator: SimulatorContext | null = null;

  try {
    simulator = await createSimulatorApp({
      scenario,
      brokerUrl: fixture.broker_url,
      credentialCache: new SimulatorCredentialCache(credentialsPath),
      logTraffic: false,
    });

    const device = simulator.findDevice('e2e');
    if (!device) {
      throw new Error('simulator started without the e2e bank');
    }

    await waitFor('bank online and compartment closed', 40_000, async () => {
      const view = await readView(token);
      return view.connectionStatus === 'online' && view.doorState === 'closed';
    });

    const issued = new SimulatorCredentialCache(credentialsPath).get(fixture.provisioning_token);
    if (!issued?.username || !issued.password || !issued.lockerUuid) {
      throw new Error('provisioning did not cache an MQTT identity');
    }
    if (issued.lockerUuid !== fixture.locker_bank_id) {
      throw new Error(`issued locker ${issued.lockerUuid} is not ${fixture.locker_bank_id}`);
    }
    console.log('PASS provisioning issued a device identity for this locker bank');

    await assertBrokerRejects('broker rejects anonymous clients');
    await assertBrokerRejects('broker rejects a wrong device password', issued.username, 'wrong-password');

    await assertMosqHttp('device password is accepted by /api/mosq/auth', 'auth', {
      username: issued.username,
      password: issued.password,
      clientid: 'e2e-auth-probe',
    }, 200);
    await assertMosqHttp('wrong device password is rejected by /api/mosq/auth', 'auth', {
      username: issued.username,
      password: 'wrong-password',
      clientid: 'e2e-auth-probe',
    }, 403);
    await assertMosqHttp('device may publish its heartbeat', 'acl', {
      username: issued.username,
      clientid: 'e2e-auth-probe',
      topic: `locker/${issued.lockerUuid}/state/heartbeat`,
      acc: 2,
    }, 200);
    await assertMosqHttp('device may not publish another bank command', 'acl', {
      username: issued.username,
      clientid: 'e2e-auth-probe',
      topic: 'locker/00000000-0000-0000-0000-000000000000/command',
      acc: 2,
    }, 403);
    await assertMosqHttp('device may subscribe to its command topic', 'acl', {
      username: issued.username,
      clientid: 'e2e-auth-probe',
      topic: `locker/${issued.lockerUuid}/command`,
      acc: 4,
    }, 200);
    await assertBrokerEnforcesDeviceAcl({
      username: issued.username,
      password: issued.password,
      lockerUuid: issued.lockerUuid,
    });

    const opened = await api(`/api/compartments/${fixture.compartment_id}/open`, {
      method: 'POST',
      token,
    });
    if (opened.status !== 202 || !isOpenDecision(opened.body) || opened.body.state !== 'pending') {
      throw new Error(`open was not accepted: ${opened.status} ${JSON.stringify(opened.body)}`);
    }
    const commandId = opened.body.command_id;
    console.log(`PASS open request accepted (${commandId})`);

    await waitFor('command completed as opened and door is open', 30_000, async () => {
      const status = await api(`/api/compartments/open-requests/${commandId}`, { token });
      if (status.status !== 200 || !isOpenStatus(status.body)) {
        throw new Error(`open status ${status.status} ${JSON.stringify(status.body)}`);
      }
      if (status.body.state === 'failed' || status.body.state === 'door_jammed' || status.body.state === 'denied') {
        throw new ProbeFailed(`open ended ${status.body.state} (${status.body.error_code ?? 'no error code'})`);
      }
      if (status.body.authorization_type !== 'granted_access') {
        return false;
      }
      const view = await readView(token);
      return status.body.state === 'opened' && view.doorState === 'open';
    });

    await device.setDoorState(1, 'closed');

    await waitFor('door closed again', 20_000, async () => {
      const view = await readView(token);
      return view.connectionStatus === 'online' && view.doorState === 'closed';
    });
  } finally {
    await simulator?.shutdown();
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}

function isOpenDecision(value: unknown): value is OpenDecisionBody {
  return isRecord(value) && typeof value.command_id === 'string' && typeof value.state === 'string';
}

function isOpenStatus(value: unknown): value is OpenStatusBody {
  return isRecord(value) && typeof value.state === 'string';
}

main()
  .then(() => {
    console.log('PASS system e2e slice');
  })
  .catch((error: unknown) => {
    console.error(error instanceof Error ? error.stack ?? error.message : error);
    process.exitCode = 1;
  });
