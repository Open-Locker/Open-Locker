import type { ClockPort, SchedulerPort, TimerPort } from '../ports/config.port';

export class SystemClock implements ClockPort {
  nowIso(): string {
    return new Date().toISOString();
  }
}

export const systemTimer: TimerPort = {
  after(delayMs, fn) {
    const timeout = setTimeout(fn, delayMs);
    return () => clearTimeout(timeout);
  },
  every(intervalMs, fn) {
    const interval = setInterval(fn, intervalMs);
    return () => clearInterval(interval);
  },
};

export class RunAfterCompleteScheduler implements SchedulerPort {
  private cancelTokens = new Set<() => void>();

  scheduleAfter(delayMs: number, fn: () => Promise<void>): () => void {
    let cancelled = false;
    const timeout = setTimeout(() => {
      if (!cancelled) {
        void fn();
      }
    }, delayMs);

    const cancel = () => {
      cancelled = true;
      clearTimeout(timeout);
      this.cancelTokens.delete(cancel);
    };

    this.cancelTokens.add(cancel);
    return cancel;
  }

  cancelAll(): void {
    for (const cancel of this.cancelTokens) {
      cancel();
    }
    this.cancelTokens.clear();
  }
}
