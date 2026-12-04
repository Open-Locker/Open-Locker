import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { FeedbackType } from '../../src/domain/config';
import { doorStateFromFeedbackSignal } from '../../src/domain/door-feedback-mapping';

const wireStatusToSignalHigh = (status: 0x00 | 0x11) => status === 0x11;

const bitHigh = (statusByte: number, bit: number) => (statusByte & (1 << bit)) !== 0;

test('door_closing maps high feedback to closed and low to open', () => {
  assert.equal(doorStateFromFeedbackSignal('door_closing', true), 'closed');
  assert.equal(doorStateFromFeedbackSignal('door_closing', false), 'open');
});

test('door_opening inverts polarity: high is open and low is closed', () => {
  assert.equal(doorStateFromFeedbackSignal('door_opening', true), 'open');
  assert.equal(doorStateFromFeedbackSignal('door_opening', false), 'closed');
});

test('matches the RS485 status-byte convention used by the lock-board codec', () => {
  // decodeUnlockResponse passes `status === 0x11` as signalHigh.
  assert.equal(doorStateFromFeedbackSignal('door_closing', wireStatusToSignalHigh(0x00)), 'open');
  assert.equal(doorStateFromFeedbackSignal('door_closing', wireStatusToSignalHigh(0x11)), 'closed');
  assert.equal(doorStateFromFeedbackSignal('door_opening', wireStatusToSignalHigh(0x11)), 'open');
  assert.equal(doorStateFromFeedbackSignal('door_opening', wireStatusToSignalHigh(0x00)), 'closed');
});

test('matches query-all bit wiring: set bit is high, cleared bit is low', () => {
  // Lower two bits set, upper two cleared — same per-bit rule the codec applies.
  const statusByte = 0b0011;
  assert.equal(doorStateFromFeedbackSignal('door_closing', bitHigh(statusByte, 0)), 'closed');
  assert.equal(doorStateFromFeedbackSignal('door_closing', bitHigh(statusByte, 1)), 'closed');
  assert.equal(doorStateFromFeedbackSignal('door_closing', bitHigh(statusByte, 2)), 'open');
  assert.equal(doorStateFromFeedbackSignal('door_closing', bitHigh(statusByte, 3)), 'open');

  assert.equal(doorStateFromFeedbackSignal('door_opening', bitHigh(statusByte, 0)), 'open');
  assert.equal(doorStateFromFeedbackSignal('door_opening', bitHigh(statusByte, 1)), 'open');
  assert.equal(doorStateFromFeedbackSignal('door_opening', bitHigh(statusByte, 2)), 'closed');
  assert.equal(doorStateFromFeedbackSignal('door_opening', bitHigh(statusByte, 3)), 'closed');
});

test('an unrecognised feedback type at runtime follows door_opening polarity', () => {
  // Config validation normally prevents this; defensive behaviour avoids treating
  // mystery wiring as door_closing (high = closed).
  const unknownFeedback = 'waveshare_legacy' as FeedbackType;

  assert.equal(doorStateFromFeedbackSignal(unknownFeedback, true), 'open');
  assert.equal(doorStateFromFeedbackSignal(unknownFeedback, false), 'closed');
});

test('every feedback polarity branch returns only open or closed, never unknown', () => {
  for (const feedbackType of ['door_closing', 'door_opening'] as const) {
    for (const signalHigh of [true, false]) {
      const state = doorStateFromFeedbackSignal(feedbackType, signalHigh);
      assert.ok(state === 'open' || state === 'closed', `unexpected state ${state}`);
    }
  }
});
