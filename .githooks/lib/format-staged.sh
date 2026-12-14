#!/bin/bash
# Formats staged files of one component and stages the result again.
# Source this file from a component pre-commit hook, which runs inside the
# component folder, then call:
#   has_staged <component> <extended-regex> || exit 0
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

# Prints the staged files of <component> that match <extended-regex>, each
# followed by a NUL byte. NUL separation keeps names exact: git quotes names
# with spaces or non-ASCII characters in its newline output.
#   staged_files <component> <extended-regex>
staged_files() {
  local component=$1 pattern=$2 file
  git -C "$(_repo_root)" diff --cached -z --name-only --diff-filter=ACMR -- "$component/" |
    while IFS= read -r -d '' file; do
      [[ $file =~ $pattern ]] && printf '%s\0' "$file"
    done
}

# Succeeds when a staged file of <component> matches <extended-regex>.
#   has_staged <component> <extended-regex>
has_staged() {
  [ -n "$(staged_files "$1" "$2" | head -c 1)" ]
}

format_staged() {
  local component=$1 pattern=$2
  shift 2
  local root file
  local -A unstaged=()
  local fixable=()
  root=$(_repo_root)
  has_staged "$component" "$pattern" || return 0

  case "$(basename "${GIT_INDEX_FILE:-index}")" in
    next-index-*)
      echo "⚠️  Partial commit: staged files were not formatted. Run the formatter, then commit."
      return 0
      ;;
  esac

  while IFS= read -r -d '' file; do
    unstaged[$file]=1
  done < <(git -C "$root" diff -z --name-only -- "$component/")

  while IFS= read -r -d '' file; do
    if [ -n "${unstaged[$file]+set}" ]; then
      echo "⚠️  $file has unstaged changes and was not formatted."
    else
      fixable+=("$file")
    fi
  done < <(staged_files "$component" "$pattern")

  [ ${#fixable[@]} -gt 0 ] || return 0
  echo "Formatting ${#fixable[@]} staged file(s): $*"
  "$@" "${fixable[@]/#"$component"\//}" || return 1
  git -C "$root" add -- "${fixable[@]}"
}

_repo_root() {
  (cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
}

# Fails with a clear message when a component's dependencies are missing.
#   require_path <path> <install command>
require_path() {
  [ -e "$1" ] && return 0
  echo "❌ $1 is missing. Run '$2' in $(basename "$PWD")/ first, or commit with --no-verify."
  return 1
}
