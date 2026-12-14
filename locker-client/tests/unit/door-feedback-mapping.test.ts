import assert from 'node:assert/strict';
import { test } from 'node:test';
import { doorStateFromFeedbackSignal } from '../../src/domain/door-feedback-mapping';

test('door_closing maps high feedback to closed and low to open', () => {
  assert.equal(doorStateFromFeedbackSignal('door_closing', true), 'closed');
  assert.equal(doorStateFromFeedbackSignal('door_closing', false), 'open');
});

test('door_opening inverts polarity: high is open and low is closed', () => {
  assert.equal(doorStateFromFeedbackSignal('door_opening', true), 'open');
  assert.equal(doorStateFromFeedbackSignal('door_opening', false), 'closed');
});
