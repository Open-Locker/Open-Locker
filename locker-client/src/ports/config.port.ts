import type { CompartmentConfig } from '../domain/compartment';
import type { EffectiveLockerConfig, RuntimeConfigOverlay } from '../domain/config';

export interface ConfigRepositoryPort {
  load(): EffectiveLockerConfig;
  reload(): EffectiveLockerConfig;
  getCompartmentConfig(compartmentNumber: number): CompartmentConfig | null;
  getConfiguredBoardAddresses(): number[];
  getHeartbeatIntervalSeconds(): number;
  getMqttTransportSettings(): import('./mqtt.port').MqttTransportSettings;
}

export interface RuntimeOverlayStorePort {
  load(): RuntimeConfigOverlay | null;
  save(overlay: RuntimeConfigOverlay): RuntimeConfigOverlay;
  clear(): void;
}

/**
 * Broker credentials plus the locker this device is authorised for. The username
 * authenticates and nothing more: every locker topic is built from `lockerUuid`.
 * They were the same value before per-provisioning identities, which is why files
 * written by an older client carry only the username.
 */
export interface DeviceCredentials {
  username: string;
  password: string;
  lockerUuid: string;
}

export interface CredentialStorePort {
  getCredentials(): DeviceCredentials | null;
  saveCredentials(credentials: DeviceCredentials): void;
  isProvisioned(): boolean;
}

export interface ClockPort {
  nowIso(): string;
}

/**
 * Plain timers. Domain and application code use this port, not the timer
 * globals, so tests can run time forward without waiting.
 * Each method returns a function that cancels the timer.
 */
export interface TimerPort {
  after(delayMs: number, fn: () => void): () => void;
  every(intervalMs: number, fn: () => void): () => void;
}

export interface SchedulerPort {
  scheduleAfter(delayMs: number, fn: () => Promise<void>): () => void;
  cancelAll(): void;
}
