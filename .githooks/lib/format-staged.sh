#!/bin/bash
# Formats staged files of one component and stages the result again.
# Source this file from a component pre-commit hook, which runs inside the
# component folder, then call:
#   format_staged <component> <extended-regex> <formatter command...>
#
# Files that also have unstaged changes are skipped, because staging the
# formatted file would stage those changes too. A partial commit
# (`git commit -- <path>`) formats nothing: git commits from a temporary
# index there, and the real index would keep the old content. CI still
# checks both cases.
#
# Every git command runs as `git -C "$root"`: inside a hook in a linked
# worktree, git sets an absolute GIT_DIR, and a plain git command in the
# component folder would treat that folder as the top of the work tree.

format_staged() {
  local component=$1 pattern=$2
  shift 2
  local root staged partial file
  local fixable=()
  root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
  staged=$(git -C "$root" diff --cached --name-only --diff-filter=ACMR -- "$component/" | grep -E "$pattern" || true)
  [ -n "$staged" ] || return 0

  case "$(basename "${GIT_INDEX_FILE:-index}")" in
    next-index-*)
      echo "⚠️  Partial commit: staged files were not formatted. Run the formatter, then commit."
      return 0
      ;;
  esac

  partial=$(git -C "$root" diff --name-only -- "$component/")
  while IFS= read -r file; do
    if printf '%s\n' "$partial" | grep -qxF "$file"; then
      echo "⚠️  $file has unstaged changes and was not formatted."
    else
      fixable+=("$file")
    fi
  done <<< "$staged"

  [ ${#fixable[@]} -gt 0 ] || return 0
  echo "Formatting ${#fixable[@]} staged file(s): $*"
  "$@" "${fixable[@]/#"$component"\//}" || return 1
  git -C "$root" add -- "${fixable[@]}"
}

# Fails with a clear message when a component's dependencies are missing.
#   require_path <path> <install command>
require_path() {
  [ -e "$1" ] && return 0
  echo "❌ $1 is missing. Run '$2' in $(basename "$PWD")/ first, or commit with --no-verify."
  return 1
}
