import { randomUUID } from 'crypto';
import { provisioningRequestSchema } from '../domain/mqtt-schemas';
import { MqttSchemaValidationError, parseProvisioningResponse } from '../domain/mqtt-parsing';
import type { CredentialStorePort, DeviceCredentials, TimerPort } from '../ports/config.port';
import { noopLogger, type LoggerPort } from '../ports/logging.port';
import type { MessageTransportPort } from '../ports/mqtt.port';

export const DEFAULT_MQTT_BROKER_URL = 'mqtts://open-locker.cloud:8883';

export function getRequiredProvisioningDefaults(): {
  defaultUsername: string;
  defaultPassword: string;
} {
  const username = process.env.MQTT_DEFAULT_USERNAME?.trim();
  const password = process.env.MQTT_DEFAULT_PASSWORD?.trim();
  if (!username || !password) {
    throw new Error('Missing MQTT_DEFAULT_USERNAME or MQTT_DEFAULT_PASSWORD environment variables');
  }
  return { defaultUsername: username, defaultPassword: password };
}

export async function provisionDevice(options: {
  transport: MessageTransportPort;
  brokerUrl: string;
  clientId: string;
  provisioningToken: string;
  credentialStore: CredentialStorePort;
  timer: TimerPort;
  log?: LoggerPort;
}): Promise<void> {
  const { defaultUsername, defaultPassword } = getRequiredProvisioningDefaults();
  const replyTopic = `locker/provisioning/reply/${options.clientId}`;
  const registerTopic = `locker/register/${options.provisioningToken}`;

  await options.transport.connect(options.brokerUrl, {
    username: defaultUsername,
    password: defaultPassword,
    clientId: options.clientId,
  });

  await options.transport.subscribe(replyTopic);

  const credentials = await waitForProvisioningReply(
    options.transport,
    replyTopic,
    registerTopic,
    options.clientId,
    options.timer,
    options.log ?? noopLogger,
  );

  options.credentialStore.saveCredentials(credentials);
  await options.transport.disconnect();
}

function waitForProvisioningReply(
  transport: MessageTransportPort,
  replyTopic: string,
  registerTopic: string,
  clientId: string,
  timer: TimerPort,
  log: LoggerPort,
): Promise<DeviceCredentials> {
  return new Promise((resolve, reject) => {
    const cancelTimeout = timer.after(30_000, () => {
      reject(new Error('Provisioning timed out'));
    });

    transport.onMessage((topic, payload) => {
      if (topic !== replyTopic) {
        return;
      }

      try {
        const response = parseProvisioningResponse(JSON.parse(payload.toString()));

        cancelTimeout();

        if (response.status === 'success') {
          resolve({
            username: response.data.mqtt_user,
            password: response.data.mqtt_password,
            lockerUuid: response.data.locker_uuid ?? response.data.mqtt_user,
          });
          return;
        }

        reject(new Error(response.message));
      } catch (error) {
        cancelTimeout();
        if (error instanceof MqttSchemaValidationError) {
          log.error('Malformed provisioning response', {
            topic: replyTopic,
            validationErrors: error.validationErrors,
          });
        }
        reject(error);
      }
    });

    const request = provisioningRequestSchema.parse({
      client_id: clientId,
      message_id: randomUUID(),
      timestamp: new Date().toISOString(),
    });

    void transport.publish(registerTopic, JSON.stringify(request), { qos: 1 }).catch(reject);
  });
}
