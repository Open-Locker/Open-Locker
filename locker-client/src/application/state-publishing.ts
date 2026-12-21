import type { CompartmentConfig, DoorState } from '../domain/compartment';
import type { ActuationLog } from '../domain/door-detection';
import type { ConfigRepositoryPort, TimerPort } from '../ports/config.port';
import type { DoorEventPublisherPort } from '../ports/door-events.port';
import type { LockerBusPort } from '../ports/locker-bus.port';
import type { OutboundMqttPort } from '../ports/mqtt.port';
import { noopLogger, type LoggerPort } from '../ports/logging.port';

export interface CompartmentSnapshotEntry {
  compartment_number: number;
  door_state: DoorState;
}

interface CollectedSnapshot {
  entries: CompartmentSnapshotEntry[];
  configKey: string;
}

export const COMPARTMENT_POLL_INTERVAL_MS = 500;
export const UNKNOWN_PUBLISH_THRESHOLD = 3;

/**
 * Wiring for uncommanded-open detection: a door observed opening
 * with no actuation that could explain it.
 */
export interface UncommandedOpenWatch {
  actuationLog: ActuationLog;
  doorEvents: DoorEventPublisherPort;
  /** Same window the open use case waits for a door; actuations inside it are explained. */
  detectionTimeoutMs: () => number;
  now?: () => number;
}

export class PollCompartmentStateUseCase {
  private activePoll: Promise<void> | null = null;
  private forcePending = false;
  private lastPublishedSnapshotKey: string | null = null;
  private readonly lastKnownDoorStates = new Map<string, Exclude<DoorState, 'unknown'>>();
  private readonly consecutiveUnknownReads = new Map<string, number>();
  /** Boards whose last read failed; a failure is logged once per streak, not every poll. */
  private readonly failingBoards = new Set<number>();

  constructor(
    private readonly bus: LockerBusPort,
    private readonly config: ConfigRepositoryPort,
    private readonly outbound: OutboundMqttPort,
    private readonly snapshotTopic: string,
    private readonly log: LoggerPort = noopLogger,
    private readonly uncommandedOpen?: UncommandedOpenWatch,
  ) {}

  pollAndPublish(force = false): Promise<void> {
    if (this.activePoll) {
      if (force) {
        this.forcePending = true;
      }
      return this.activePoll;
    }

    this.activePoll = this.runPollLoop(force);
    return this.activePoll;
  }

  private async runPollLoop(force: boolean): Promise<void> {
    let forceCurrentPoll = force;

    try {
      do {
        this.forcePending = false;
        await this.pollOnce(forceCurrentPoll);
        forceCurrentPoll = this.forcePending;
      } while (forceCurrentPoll);
    } finally {
      this.activePoll = null;
    }
  }

  private async pollOnce(force: boolean): Promise<void> {
    try {
      const snapshot = await this.collectSnapshots();
      if (snapshot === null) {
        return;
      }

      if (this.currentConfigKey() !== snapshot.configKey) {
        this.forcePending = true;
        return;
      }

      const snapshotKey = JSON.stringify(snapshot.entries);
      if (!force && snapshotKey === this.lastPublishedSnapshotKey) {
        return;
      }

      await this.outbound.publishJson(
        this.snapshotTopic,
        { compartments: snapshot.entries },
        { qos: 1, retain: true },
      );
      this.lastPublishedSnapshotKey = snapshotKey;
      if (this.currentConfigKey() !== snapshot.configKey) {
        this.forcePending = true;
      }
    } catch (error) {
      this.log.warn('Compartment snapshot publish failed', {
        error: error instanceof Error ? error.message : String(error),
      });
    }
  }

  private async collectSnapshots(): Promise<CollectedSnapshot | null> {
    const compartments = this.config.load().compartments;
    if (compartments === undefined) {
      return null;
    }

    const configKey = this.configKey(compartments);
    const compartmentsByBoard = this.groupByBoardAddress(compartments);
    const entries: CompartmentSnapshotEntry[] = [];
    const activeTargetKeys = new Set<string>();

    for (const [boardAddress, boardCompartments] of [...compartmentsByBoard.entries()].toSorted(
      ([left], [right]) => left - right,
    )) {
      const addresses = boardCompartments.map((compartment) => compartment.address);
      let observedStates: DoorState[];
      try {
        observedStates = await this.bus.readCompartmentStates(boardAddress, addresses);
        if (this.failingBoards.delete(boardAddress)) {
          this.log.warn('Board read recovered', { boardAddress });
        }
      } catch (error) {
        if (!this.failingBoards.has(boardAddress)) {
          this.failingBoards.add(boardAddress);
          this.log.warn('Board read failed, reporting its doors as unknown until it recovers', {
            boardAddress,
            error: error instanceof Error ? error.message : String(error),
          });
        }
        observedStates = [];
      }

      for (const [index, compartment] of boardCompartments.entries()) {
        const targetKey = this.targetKey(compartment);
        activeTargetKeys.add(targetKey);

        const previousState = this.lastKnownDoorStates.get(targetKey);
        const effectiveState = this.resolveEffectiveDoorState(
          targetKey,
          observedStates[index] ?? 'unknown',
        );

        if (previousState === 'closed' && effectiveState === 'open') {
          await this.reportIfUncommanded(compartment.compartment_number);
        }

        entries.push({
          compartment_number: compartment.compartment_number,
          door_state: effectiveState,
        });
      }
    }

    this.removeStaleTargets(activeTargetKeys);
    for (const boardAddress of this.failingBoards) {
      if (!compartmentsByBoard.has(boardAddress)) {
        this.failingBoards.delete(boardAddress);
      }
    }

    return {
      entries: entries.toSorted(
        (left, right) => left.compartment_number - right.compartment_number,
      ),
      configKey,
    };
  }

  /**
   * A closed→open transition is only news if no actuation explains it. An
   * active detection window owns its own outcome, and an actuation inside that
   * window is the command that opened the door.
   */
  private async reportIfUncommanded(compartmentNumber: number): Promise<void> {
    const watch = this.uncommandedOpen;
    if (!watch) {
      return;
    }

    if (watch.actuationLog.isDetecting(compartmentNumber)) {
      return;
    }

    const nowMs = (watch.now ?? (() => Date.now()))();
    const sinceActuationMs = watch.actuationLog.millisecondsSinceActuation(
      compartmentNumber,
      nowMs,
    );

    if (sinceActuationMs !== null && sinceActuationMs <= watch.detectionTimeoutMs()) {
      return;
    }

    try {
      await watch.doorEvents.publishUncommandedOpen({
        compartmentNumber,
        millisecondsSinceLastActuation: sinceActuationMs,
      });
    } catch (error) {
      this.log.warn('Uncommanded open event publish failed', {
        compartmentNumber,
        error: error instanceof Error ? error.message : String(error),
      });
    }
  }

  private groupByBoardAddress(compartments: CompartmentConfig[]): Map<number, CompartmentConfig[]> {
    const grouped = new Map<number, CompartmentConfig[]>();
    for (const compartment of compartments) {
      const boardCompartments = grouped.get(compartment.slaveId) ?? [];
      boardCompartments.push(compartment);
      grouped.set(compartment.slaveId, boardCompartments);
    }
    return grouped;
  }

  private resolveEffectiveDoorState(targetKey: string, observedState: DoorState): DoorState {
    if (observedState !== 'unknown') {
      this.lastKnownDoorStates.set(targetKey, observedState);
      this.consecutiveUnknownReads.delete(targetKey);
      return observedState;
    }

    const failures = (this.consecutiveUnknownReads.get(targetKey) ?? 0) + 1;
    this.consecutiveUnknownReads.set(targetKey, failures);
    const lastKnownState = this.lastKnownDoorStates.get(targetKey);

    if (lastKnownState && failures < UNKNOWN_PUBLISH_THRESHOLD) {
      return lastKnownState;
    }

    return 'unknown';
  }

  private targetKey(compartment: CompartmentConfig): string {
    return `${compartment.compartment_number}:${compartment.slaveId}:${compartment.address}`;
  }

  private currentConfigKey(): string {
    const compartments = this.config.load().compartments;
    return compartments === undefined ? 'unconfigured' : this.configKey(compartments);
  }

  private configKey(compartments: CompartmentConfig[]): string {
    return JSON.stringify(
      [...compartments].toSorted(
        (left, right) =>
          left.compartment_number - right.compartment_number ||
          left.slaveId - right.slaveId ||
          left.address - right.address,
      ),
    );
  }

  private removeStaleTargets(activeTargetKeys: Set<string>): void {
    for (const targetKey of this.lastKnownDoorStates.keys()) {
      if (!activeTargetKeys.has(targetKey)) {
        this.lastKnownDoorStates.delete(targetKey);
      }
    }
    for (const targetKey of this.consecutiveUnknownReads.keys()) {
      if (!activeTargetKeys.has(targetKey)) {
        this.consecutiveUnknownReads.delete(targetKey);
      }
    }
  }
}

export class HeartbeatUseCase {
  private cancelTimer: (() => void) | null = null;
  private readonly startTime = Date.now();

  /**
   * @param busHealth Reports whether the hardware bus is currently usable. A Pi
   *   with an unreachable bus still connects to MQTT and still heartbeats, so
   *   without this a blind device is indistinguishable from a healthy one.
   */
  constructor(
    private readonly outbound: OutboundMqttPort,
    private readonly topic: string,
    private intervalMs: number,
    private readonly timer: TimerPort,
    private readonly log: LoggerPort = noopLogger,
    private readonly busHealth?: Pick<LockerBusPort, 'getConnectionState'>,
  ) {}

  start(): void {
    this.stop();
    void this.publish();
    this.cancelTimer = this.timer.every(this.intervalMs, () => {
      void this.publish();
    });
  }

  stop(): void {
    this.cancelTimer?.();
    this.cancelTimer = null;
  }

  restart(intervalMs?: number): void {
    if (intervalMs !== undefined) {
      this.intervalMs = intervalMs;
    }
    this.start();
  }

  private async publish(): Promise<void> {
    const uptimeSeconds = Math.floor((Date.now() - this.startTime) / 1000);
    try {
      await this.outbound.publishJson(
        this.topic,
        {
          uptime_seconds: uptimeSeconds,
          // Omitted rather than guessed when no bus is wired, so a consumer can
          // tell "no hardware reported" from "hardware reported as down".
          ...(this.busHealth === undefined
            ? {}
            : { modbus_connected: this.busHealth.getConnectionState() === 'connected' }),
        },
        { qos: 1 },
      );
    } catch (error) {
      this.log.warn('Heartbeat publish failed', {
        error: error instanceof Error ? error.message : String(error),
      });
    }
  }
}
