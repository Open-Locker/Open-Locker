#!/usr/bin/env node
// After a Bash command that runs `git push`, remind the agent to review the
// pushed branch. The agent sees the push output and decides whether a branch
// of this repository was really pushed.
//
// Claude Code (PostToolUse) and Cursor (postToolUse) both call this script
// with the hook event as JSON on stdin; each gets the answer in its format.

import { readFileSync } from 'node:fs';

const MESSAGE =
  'If this command pushed a branch of this repository, start a self-review ' +
  'now: run the reviewing-prs skill in self-review mode on that branch, in a ' +
  'subagent if you can. Skip it for a failed push, a dry run, a tag or a ' +
  'deletion, and when a self-review is already running.';

let event;
try {
  event = JSON.parse(readFileSync(0, 'utf8'));
} catch {
  process.exit(0);
}

const command = event.tool_input?.command ?? event.command ?? '';
if (/\bgit\b.*\bpush\b/.test(command)) {
  const answer =
    event.hook_event_name === 'PostToolUse'
      ? { hookSpecificOutput: { hookEventName: 'PostToolUse', additionalContext: MESSAGE } } // Claude Code
      : { additional_context: MESSAGE }; // Cursor
  process.stdout.write(`${JSON.stringify(answer)}\n`);
}
