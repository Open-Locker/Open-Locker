#!/usr/bin/env node
// After a branch push to this repository, ask the agent to review the
// pushed branch.
//
// Claude Code (PostToolUse) and Cursor (postToolUse) both call this script
// with the hook event as JSON on stdin. It answers in the format of the tool
// that called it, and prints nothing for any other command, a push that
// updated no branch, a dry run, or a push to another repository.

import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const MESSAGE =
  'The branch was pushed. Start a self-review now: run the reviewing-prs ' +
  'skill in self-review mode on this branch against REVIEW.md and the ' +
  'linked issue, in a subagent if you can. Skip this when the push came ' +
  'from a self-review that is already running.';

// `git push` where a command can start: at a line start (also indented),
// after ; & | ( { ` $( or an opening quote (bash -c "git push"), and after
// shell keywords and wrappers. Environment assignments, a path to git, and
// git's global options (-C <dir>, -c <k=v>, --git-dir <path>) may come
// between.
const WORD = String.raw`(?:'[^']*'|"[^"]*"|\S+)`;
const GIT_PUSH = new RegExp(
  String.raw`(?:^|[;&|({\x60"']|\$\()\s*` +
    String.raw`(?:(?:if|elif|while|until|then|do|else|env|command|time|exec|sudo|nohup|xargs|!)\s+|timeout\s+\S+\s+)*` +
    String.raw`(?:\w+=${WORD}\s+)*` +
    String.raw`(?:\S*/)?git\s+(?:(?:-[Cc]|--git-dir|--work-tree|--namespace)\s+${WORD}\s+|-\S+\s+)*push\b` +
    String.raw`(?<args>[^\n;&|]*)`,
  'm',
);
const DRY_RUN = /(?:^|\s)(?:--dry-run|-n)(?:\s|$)/;
// A ref line for a branch that the push created or moved. Deletions,
// rejected refs and "Everything up-to-date" have none.
const BRANCH_UPDATED = /^ (?:\* \[new branch\]|[+ ] ?[0-9a-f]{7,}\.\.\.?[0-9a-f]{7,}) /m;
const PUSHED_TO = /^To (\S+)/gm;

const REPO_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

/** Reduce a remote URL to host/path, so https and ssh forms compare equal. */
function normalizeRemote(url) {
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
    const out = execFileSync('git', ['-C', REPO_ROOT, 'remote', '-v'], {
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
    });
    return new Set(
      out
        .split('\n')
        .filter(Boolean)
        .map((line) => normalizeRemote(line.split(/\s+/)[1])),
    );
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

function answer(event) {
  const command = event.tool_input?.command ?? event.command ?? '';
  const push = GIT_PUSH.exec(command);
  if (!push || DRY_RUN.test(push.groups.args)) return null;

  const output = toolOutput(event);
  if (!BRANCH_UPDATED.test(output)) return null;
  const remotes = projectRemotes();
  const targets = [...output.matchAll(PUSHED_TO)].map((m) => normalizeRemote(m[1]));
  if (!targets.some((target) => remotes.has(target))) return null;

  if (event.hook_event_name === 'PostToolUse') {
    // Claude Code
    return { hookSpecificOutput: { hookEventName: 'PostToolUse', additionalContext: MESSAGE } };
  }
  return { additional_context: MESSAGE }; // Cursor
}

let event;
try {
  event = JSON.parse(readFileSync(0, 'utf8'));
} catch {
  process.exit(0);
}
const result = answer(event);
if (result) process.stdout.write(`${JSON.stringify(result)}\n`);
