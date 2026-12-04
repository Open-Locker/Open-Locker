#!/bin/bash
# Formats staged files of one component and stages the result again.
# Source this file from a component pre-commit hook, which runs inside the
# component folder, then call:
#   format_staged <component> <extended-regex> <formatter command...>
# Files that also have unstaged changes are skipped, because staging the
# formatted file would stage those changes too. CI still checks them.

format_staged() {
  local component=$1 pattern=$2
  shift 2
  local root staged partial file
  local fixable=()
  root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
  staged=$(git -C "$root" diff --cached --name-only --diff-filter=ACMR -- "$component/" | grep -E "$pattern" || true)
  [ -n "$staged" ] || return 0
  partial=$(git -C "$root" diff --name-only -- "$component/")

  while IFS= read -r file; do
    if printf '%s\n' "$partial" | grep -qxF "$file"; then
      echo "⚠️  $file has unstaged changes and was not formatted."
    else
      fixable+=("${file#"$component"/}")
    fi
  done <<< "$staged"

  [ ${#fixable[@]} -gt 0 ] || return 0
  echo "Formatting ${#fixable[@]} staged file(s): $*"
  "$@" "${fixable[@]}" || return 1
  git add -- "${fixable[@]}"
}
