#!/usr/bin/env python3
"""After a successful `git push`, ask the agent to review the pushed branch.

Claude Code (PostToolUse) and Cursor (postToolUse) both call this script with
the hook event as JSON on stdin. It answers in the format of the tool that
called it, and prints nothing for any other command.
"""

import json
import re
import sys

MESSAGE = (
    "The branch was pushed. Start a self-review now: run the reviewing-prs "
    "skill in self-review mode on this branch against REVIEW.md and the "
    "linked issue, in a subagent if you can. Skip this when the push came "
    "from a self-review that is already running."
)

# `git push` at the start of any line or after ; & |, with optional
# environment assignments (`VAR=x git push`) and global options
# (`git -C <dir> push`, `git --git-dir <path> push`).
GIT_PUSH = re.compile(
    r"(^|[;&|]\s*)(\w+=\S*\s+)*git\s+"
    r"((-[Cc]|--git-dir|--work-tree|--namespace)\s+\S+\s+|-\S+\s+)*push\b",
    re.MULTILINE,
)
# git push reports the remote ("To <url>") or that nothing changed. Only the
# ref result lines and git's own summary say whether the push failed; the
# output of the pre-push hook (test logs, console.error) does not.
PUSHED = re.compile(r"^To \S+|^Everything up-to-date", re.MULTILINE)
FAILED = re.compile(r"^ ?! \[(remote )?rejected\]|^error: failed to push", re.MULTILINE)


def tool_output(event):
    """Return the command output text, whatever shape the tool uses."""
    for key in ("tool_response", "tool_output", "output"):
        value = event.get(key)
        if isinstance(value, dict):
            return "\n".join(str(value.get(k, "")) for k in ("stdout", "stderr", "output"))
        if isinstance(value, str):
            return value
    return ""


def main():
    try:
        event = json.load(sys.stdin)
    except json.JSONDecodeError:
        return 0

    tool_input = event.get("tool_input") or {}
    command = tool_input.get("command") or event.get("command") or ""
    if not GIT_PUSH.search(command):
        return 0
    output = tool_output(event)
    if FAILED.search(output) or not PUSHED.search(output):
        return 0

    if event.get("hook_event_name") == "PostToolUse":  # Claude Code
        answer = {
            "hookSpecificOutput": {
                "hookEventName": "PostToolUse",
                "additionalContext": MESSAGE,
            }
        }
    else:  # Cursor
        answer = {"additional_context": MESSAGE}
    print(json.dumps(answer))
    return 0


if __name__ == "__main__":
    sys.exit(main())
