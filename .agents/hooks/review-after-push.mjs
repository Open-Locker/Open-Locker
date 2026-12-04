#!/usr/bin/env node
// After a successful `git push` to this repository, ask the agent to review
// the pushed branch.
//
// Claude Code (PostToolUse) and Cursor (postToolUse) both call this script
// with the hook event as JSON on stdin. It answers in the format of the tool
// that called it, and prints nothing for any other command, a failed push,
// or a push to another repository.

import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const MESSAGE =
  'The branch was pushed. Start a self-review now: run the reviewing-prs ' +
  'skill in self-review mode on this branch against REVIEW.md and the ' +
  'linked issue, in a subagent if you can. Skip this when the push came ' +
  'from a self-review that is already running.';

// `git push` at the start of a command: at a line start (also indented),
// after ; & | ( ` or $(, or after a shell keyword or wrapper such as then,
// do, env, command or time. Environment assignments (VAR=x) and git's
// global options (-C <dir>, -c <k=v>, --git-dir <path>) may come between.
const GIT_PUSH = new RegExp(
  String.raw`(?:^|[;&|(\x60]|\$\()\s*` +
    String.raw`(?:(?:then|do|else|env|command|time|exec|!)\s+)*` +
    String.raw`(?:\w+=\S*\s+)*` +
    String.raw`git\s+(?:(?:-[Cc]|--git-dir|--work-tree|--namespace)\s+\S+\s+|-\S+\s+)*push\b`,
  'm',
);
// Only git's own summary lines say whether the push failed; the output of
// the pre-push hook (test logs, console.error) does not.
const FAILED = /^ ?! \[(?:remote )?rejected\]|^error: failed to push/m;
const PUSHED_TO = /^To (\S+)/gm;

const REPO_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

/** Reduce a remote URL to host/path, so https and ssh forms compare equal. */
export function normalizeRemote(url) {
  return url
    .trim()
    .replace(/^[a-z+]+:\/\//i, '')
    .replace(/^[^@/]+@/, '')
    .replace(/^([^/:]+):(?!\d)/, '$1/')
    .replace(/\.git\/?$/, '')
    .replace(/\/+$/, '')
    .toLowerCase();
}

function projectRemotes() {
  try {
    const out = execFileSync('git', ['-C', REPO_ROOT, 'remote', '-v'], { encoding: 'utf8' });
    return new Set(out.split('\n').filter(Boolean).map((line) => normalizeRemote(line.split(/\s+/)[1])));
  } catch {
    return new Set();
  }
}

/** Return the command output text, whatever shape the tool uses. */
function toolOutput(event) {
  for (const key of ['tool_response', 'tool_output', 'output']) {
    const value = event[key];
    if (value && typeof value === 'object') {
      return ['stdout', 'stderr', 'output'].map((k) => value[k] ?? '').join('\n');
    }
    if (typeof value === 'string') return value;
  }
  return '';
}

export function answer(event, remotes = projectRemotes()) {
  const command = event.tool_input?.command ?? event.command ?? '';
  if (!GIT_PUSH.test(command)) return null;

  const output = toolOutput(event);
  if (FAILED.test(output)) return null;
  const targets = [...output.matchAll(PUSHED_TO)].map((m) => normalizeRemote(m[1]));
  if (!targets.some((target) => remotes.has(target))) return null;

  if (event.hook_event_name === 'PostToolUse') {
    // Claude Code
    return { hookSpecificOutput: { hookEventName: 'PostToolUse', additionalContext: MESSAGE } };
  }
  return { additional_context: MESSAGE }; // Cursor
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  let event;
  try {
    event = JSON.parse(readFileSync(0, 'utf8'));
  } catch {
    process.exit(0);
  }
  const result = answer(event);
  if (result) process.stdout.write(`${JSON.stringify(result)}\n`);
}
