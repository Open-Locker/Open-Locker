#!/usr/bin/env node
// Cursor only: after a shell command that runs `git push`, remind the agent
// to review the pushed branch. The agent sees the push output and decides
// whether a branch of this repository was really pushed.
//
// Claude Code does not use this hook. For Claude Code, .githooks/pre-push
// stops the push until the self-review is done (OPEN_LOCKER_AGENT=1).
//
// The match is wide on purpose: a false reminder costs one skipped step, but a
// missed push skips the review. Only `pre-push`, `...-push.mjs` and
// `git stash push` are left out.

import { readFileSync } from 'node:fs';

const MESSAGE =
  'If this command pushed a branch of this repository, start a self-review now. ' +
  'Run the reviewing-prs skill in self-review mode on that branch, in a subagent if you can. ' +
  'Skip it for a failed push, a dry run, a tag or a deletion. ' +
  'Also skip it when a self-review already runs.';

const GIT_PUSH = /\bgit\b.*(?<![\w./-])(?<!stash\s+)push(?![\w./-])/;

let event;
try {
  event = JSON.parse(readFileSync(0, 'utf8'));
} catch {
  process.exit(0);
}

const command = event.tool_input?.command ?? event.command ?? '';
if (GIT_PUSH.test(command)) {
  process.stdout.write(`${JSON.stringify({ additional_context: MESSAGE })}\n`);
}
