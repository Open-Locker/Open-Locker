#!/usr/bin/env node
// After a Bash command that runs `git push`, remind the agent to review the
// pushed branch. The agent sees the push output and decides whether a branch
// of this repository was really pushed.
//
// Claude Code (PostToolUse) and Cursor (postToolUse) both call this script
// with the hook event as JSON on stdin; each gets the answer in its format.

import { readFileSync } from 'node:fs';

const MESSAGE =
  'If this command pushed a branch of this repository, start a self-review now. ' +
  'Run the reviewing-prs skill in self-review mode on that branch, in a subagent if you can. ' +
  'Skip it for a failed push, a dry run, a tag or a deletion. ' +
  'Also skip it when a self-review already runs.';

// git options that take their value as the next word, as in `git -C dir push`.
const OPTIONS_WITH_VALUE = new Set(['-C', '-c', '--git-dir', '--work-tree', '--namespace', '--config-env']);

// True when one of the simple commands in `command` is `git [options] push`.
// git must be the program, after optional `NAME=value` words. Thus
// `pre-push`, `git stash push` and `echo "git push"` do not count.
function runsGitPush(command) {
  return command.split(/&&|\|\||[;|\n]/).some((part) => {
    const words = part.trim().split(/\s+/);
    let i = words.findIndex((word) => !/^\w+=/.test(word));
    if (i < 0 || !(words[i] === 'git' || words[i].endsWith('/git'))) return false;
    for (i += 1; i < words.length && words[i].startsWith('-'); i += 1) {
      if (OPTIONS_WITH_VALUE.has(words[i])) i += 1;
    }
    return words[i] === 'push';
  });
}

let event;
try {
  event = JSON.parse(readFileSync(0, 'utf8'));
} catch {
  process.exit(0);
}

const command = event.tool_input?.command ?? event.command ?? '';
if (runsGitPush(command)) {
  const answer =
    event.hook_event_name === 'PostToolUse'
      ? { hookSpecificOutput: { hookEventName: 'PostToolUse', additionalContext: MESSAGE } } // Claude Code
      : { additional_context: MESSAGE }; // Cursor
  process.stdout.write(`${JSON.stringify(answer)}\n`);
}
