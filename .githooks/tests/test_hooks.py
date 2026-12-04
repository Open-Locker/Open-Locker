"""Tests for the commit-msg git hook and the review-after-push agent hook.

Run from the repository root: python3 -m unittest discover -s .githooks/tests
"""

import json
import os
import pathlib
import re
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[2]
COMMIT_MSG = ROOT / ".githooks" / "commit-msg"
REVIEW_HOOK = ROOT / ".agents" / "hooks" / "review-after-push.mjs"
THIS_REPO = "To https://github.com/Open-Locker/Open-Locker.git"
FORMAT_LIB = ROOT / ".githooks" / "lib" / "format-staged.sh"
PRE_PUSH = ROOT / ".githooks" / "pre-push"
COMMITS_SKILL = ROOT / ".agents" / "skills" / "writing-commits" / "SKILL.md"


def commit_msg(subject, **env):
    with tempfile.NamedTemporaryFile("w", suffix=".txt", delete=False) as f:
        f.write(subject + "\n\n# git comment line\n")
    return subprocess.run(
        [str(COMMIT_MSG), f.name], cwd=ROOT, capture_output=True, text=True,
        env={**os.environ, **env},
    )


def pr_title(title):
    return commit_msg(title, COMMIT_MSG_PR_TITLE="1", COMMIT_MSG_MAX_LENGTH="64")


def review_hook(event):
    result = subprocess.run(
        ["node", str(REVIEW_HOOK)], input=json.dumps(event), capture_output=True, text=True
    )
    return json.loads(result.stdout) if result.stdout.strip() else None


class CommitMsgTest(unittest.TestCase):
    def test_accepts_conventional_subjects(self):
        for subject in (
            "fix(backend): default locker banks to rs485_lock_board (#398)",
            "feat(firmware,backend): SoftAP provisioning (#57)",
            "feat(realtime)!: connect to the advertised Reverb server",
            "chore: bump tooling",
            'Revert "feat(admin): show audit history"',
            "Merge branch 'main' into feature",
            "fixup! fix(backend): typo",
        ):
            with self.subTest(subject=subject):
                self.assertEqual(commit_msg(subject).returncode, 0, commit_msg(subject).stderr)

    def test_rejects_subjects_git_cliff_would_drop(self):
        for subject in (
            "admin: eager-load the relations Filament tables resolve per row (#412)",
            "adds publiccode.yml",
            "feat(mobile): unknown scope alias",
            "fix(backend):missing space",
            "fix(backend): " + "x" * 70,
        ):
            with self.subTest(subject=subject):
                self.assertEqual(commit_msg(subject).returncode, 1)


    def test_writing_commits_examples_pass(self):
        block = COMMITS_SKILL.read_text().split("## Examples")[1].split("```")[1]
        examples = [line for line in block.splitlines() if line.strip()]
        self.assertTrue(examples)
        for subject in examples:
            with self.subTest(subject=subject):
                self.assertEqual(commit_msg(subject).returncode, 0)
                self.assertEqual(pr_title(subject).returncode, 0)


class PrTitleTest(unittest.TestCase):
    def test_pr_titles_leave_room_for_the_squash_suffix(self):
        self.assertEqual(pr_title("docs(agents): shared agent setup for Claude Code and Cursor").returncode, 0)
        self.assertEqual(pr_title("fix(backend): " + "x" * 51).returncode, 1)

    def test_pr_titles_get_no_merge_or_revert_exception(self):
        for title in ("Merge branch 'main' into x", 'Revert "feat(admin): x"', "fixup! fix: x"):
            with self.subTest(title=title):
                self.assertEqual(pr_title(title).returncode, 1)


class ReviewAfterPushTest(unittest.TestCase):
    """review-after-push.mjs, the agent hook for Claude Code and Cursor.

    The tests run inside the Open-Locker checkout, so its remotes count as
    "this repository".
    """

    def claude(self, command, stderr):
        return review_hook({
            "hook_event_name": "PostToolUse",
            "tool_input": {"command": command},
            "tool_response": {"stdout": "", "stderr": stderr},
        })

    def test_claude_successful_push_asks_for_review(self):
        answer = self.claude("git push -u origin feat/x", THIS_REPO + "\n * [new branch] feat/x")
        self.assertIn("reviewing-prs", answer["hookSpecificOutput"]["additionalContext"])

    def test_cursor_successful_push_uses_cursor_format(self):
        answer = review_hook({
            "hook_event_name": "postToolUse",
            "tool_input": {"command": "cd repo && git push"},
            "tool_output": "To git@github.com:Open-Locker/Open-Locker.git\n   a..b  x -> x",
        })
        self.assertIn("reviewing-prs", answer["additional_context"])

    def test_pre_push_logs_and_branch_names_do_not_hide_a_successful_push(self):
        answer = self.claude(
            "git -C ../repo push -u origin fix/error-handling",
            "🚀 pre-push: mobile-app: pnpm check && pnpm test:ci\n"
            "  console.error\n    Error: network failed\n"
            + THIS_REPO + "\n * [new branch]      fix/error-handling -> fix/error-handling",
        )
        self.assertIn("reviewing-prs", answer["hookSpecificOutput"]["additionalContext"])

    def test_detects_every_form_of_git_push(self):
        for command in (
            "git commit -m x\ngit push",
            "if true; then\n  git push\nfi",
            "if x; then git push; fi",
            "out=$(git push 2>&1)",
            "env FOO=1 git push",
            "command git push",
            "time git push",
            "GIT_SSH_COMMAND=ssh git push",
            "git --git-dir ../r/.git push origin x",
            "git -c core.x=y push",
            "(cd x && git push)",
        ):
            with self.subTest(command=command):
                self.assertIsNotNone(self.claude(command, THIS_REPO + "\n   a..b  x -> x"))

    def test_failed_pushes_other_repos_and_other_commands_are_ignored(self):
        cases = {
            "rejected": ("git push", THIS_REPO + "\n ! [rejected] main -> main (fetch first)"),
            "pre-push failed": ("git push", "❌ pre-push: checks failed.\nerror: failed to push some refs"),
            "nothing pushed": ("git push", "Everything up-to-date"),
            "other repository": ("git push", "To https://github.com/someone/website.git\n   a..b  x -> x"),
            "git status": ("git status", "clean"),
            "git stash push": ("git stash push -m wip", THIS_REPO),
            "heredoc text": ("cat > notes.txt <<'X'\nrun: cd repo && git push\nX", ""),
        }
        for name, (command, stderr) in cases.items():
            with self.subTest(name):
                self.assertIsNone(self.claude(command, stderr))


class PrePushTest(unittest.TestCase):
    """pre-push checks the components of the pushed branch, not of HEAD."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.repo = pathlib.Path(self.tmp.name)
        for args in (("init", "-q", "-b", "main"), ("config", "user.email", "t@example.com"),
                     ("config", "user.name", "t")):
            self.git(*args)
        hooks = self.repo / ".githooks"
        hooks.mkdir()
        (hooks / "pre-push").write_text(PRE_PUSH.read_text())
        (hooks / "pre-push").chmod(0o755)
        self.commit("mobile-app/a.ts", "base")
        self.git("update-ref", "refs/remotes/origin/main", "HEAD")

    def tearDown(self):
        self.tmp.cleanup()

    def git(self, *args):
        return subprocess.run(["git", *args], cwd=self.repo, check=True, capture_output=True, text=True).stdout.strip()

    def commit(self, path, text):
        file = self.repo / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(text)
        self.git("add", ".")
        self.git("commit", "-qm", "c")
        return self.git("rev-parse", "HEAD")

    def pre_push(self, refs):
        result = subprocess.run(
            [str(self.repo / ".githooks" / "pre-push"), "origin", "url"], cwd=self.repo,
            input=refs, capture_output=True, text=True, env={**os.environ, "PRE_PUSH_DRY_RUN": "1"},
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        return re.findall(r"pre-push: ([\w-]+):", result.stdout)

    def test_checks_the_pushed_branch_not_head(self):
        self.git("switch", "-qc", "backend-work")
        backend_sha = self.commit("locker-backend/a.php", "x")
        self.git("switch", "-qc", "client-work", "main")
        self.commit("locker-client/a.ts", "x")
        zero = "0" * 40
        self.assertEqual(
            self.pre_push(f"refs/heads/backend-work {backend_sha} refs/heads/backend-work {zero}\n"),
            ["locker-backend"],
        )

    def test_head_and_sha_pushes_are_checked(self):
        self.git("switch", "-qc", "backend-work")
        sha = self.commit("locker-backend/a.php", "x")
        zero = "0" * 40
        for local in ("HEAD", sha):
            with self.subTest(local=local):
                self.assertEqual(
                    self.pre_push(f"{local} {sha} refs/heads/backend-work {zero}\n"),
                    ["locker-backend"],
                )

    def test_a_branch_pushed_as_a_tag_is_not_checked(self):
        self.git("switch", "-qc", "backend-work")
        sha = self.commit("locker-backend/a.php", "x")
        self.assertEqual(self.pre_push(f"refs/heads/backend-work {sha} refs/tags/t2 {'0' * 40}\n"), [])

    def test_tags_deletions_and_agent_files_check_nothing(self):
        self.git("switch", "-qc", "agents-work")
        sha = self.commit("mobile-app/.agents/rules/x.md", "x")
        zero = "0" * 40
        refs = (
            f"refs/tags/v1 {sha} refs/tags/v1 {zero}\n"
            f"(delete) {zero} refs/heads/old {sha}\n"
            f"refs/heads/agents-work {sha} refs/heads/agents-work {zero}\n"
        )
        self.assertEqual(self.pre_push(refs), [])


if __name__ == "__main__":
    unittest.main()
