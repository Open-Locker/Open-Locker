import { randomBytes } from 'crypto';
import fs from 'fs';
import {
  atomicWriteFileSync,
  PersistentStateCorruptedError,
  readPrivateFileSync,
} from './file-persistence';

export function getOrCreateClientId(clientIdFilePath: string): string {
  const configuredClientId = process.env.MQTT_CLIENT_ID?.trim();
  if (configuredClientId) {
    validateClientId(configuredClientId, 'MQTT_CLIENT_ID');
    return configuredClientId;
  }

  if (fs.existsSync(clientIdFilePath)) {
    const existing = readPrivateFileSync(clientIdFilePath).toString('utf8').trim();
    try {
      validateClientId(existing, clientIdFilePath);
    } catch (error) {
      throw new PersistentStateCorruptedError('MQTT client ID', clientIdFilePath, {
        cause: error,
      });
    }
    return existing;
  }

  const clientId = `locker-client-${randomBytes(4).toString('hex')}`;
  atomicWriteFileSync(clientIdFilePath, clientId, { mode: 0o600 });
  return clientId;
}

function validateClientId(clientId: string, source: string): void {
  if (!/^[A-Za-z0-9:_-]{1,128}$/.test(clientId)) {
    throw new Error(`Invalid MQTT client ID in ${source}`);
  }
}
