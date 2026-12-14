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
    result = subprocess.run(["node", str(REVIEW_HOOK)], input=json.dumps(event), capture_output=True, text=True)
    assert result.returncode == 0 and not result.stderr, result.stderr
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
    """review-after-push.mjs reminds the agent after any git push command."""

    def test_claude_push_gets_the_reminder(self):
        answer = review_hook({"hook_event_name": "PostToolUse", "tool_input": {"command": "git push -u origin feat/x"}})
        self.assertIn("reviewing-prs", answer["hookSpecificOutput"]["additionalContext"])

    def test_cursor_push_gets_the_reminder_in_cursor_format(self):
        answer = review_hook({"hook_event_name": "postToolUse", "tool_input": {"command": "cd repo && git -C . push"}})
        self.assertIn("reviewing-prs", answer["additional_context"])

    def test_other_commands_and_bad_input_get_nothing(self):
        self.assertIsNone(review_hook({"hook_event_name": "PostToolUse", "tool_input": {"command": "git status"}}))
        result = subprocess.run(["node", str(REVIEW_HOOK)], input="not json", capture_output=True, text=True)
        self.assertEqual((result.returncode, result.stdout), (0, ""))


class FormatStagedTest(unittest.TestCase):
    """format_staged inside a real pre-commit hook, as git runs it."""

    HOOK = """#!/bin/bash
cd comp || exit 1
source ../.githooks/lib/format-staged.sh
format_staged comp '\\.txt$' sed -i s/bad/good/g
"""

    def make_repo(self, tmp):
        repo = pathlib.Path(tmp) / "repo"
        repo.mkdir()
        self.git(repo, "init", "-q", "-b", "main")
        self.git(repo, "config", "user.email", "t@example.com")
        self.git(repo, "config", "user.name", "t")
        lib = repo / ".githooks" / "lib"
        lib.mkdir(parents=True)
        (lib / "format-staged.sh").write_text(FORMAT_LIB.read_text())
        hook = repo / ".githooks" / "pre-commit"
        hook.write_text(self.HOOK)
        hook.chmod(0o755)
        (repo / "comp").mkdir()
        (repo / "comp" / "a.txt").write_text("start\n")
        self.git(repo, "add", ".")
        self.git(repo, "commit", "-qm", "init")
        self.git(repo, "config", "core.hooksPath", ".githooks")
        return repo

    @staticmethod
    def git(cwd, *args):
        return subprocess.run(["git", *args], cwd=cwd, check=True, capture_output=True, text=True).stdout

    def assert_formatted_commit(self, checkout):
        self.assertEqual(self.git(checkout, "show", "HEAD:comp/a.txt"), "good\n")
        self.assertEqual(self.git(checkout, "status", "--porcelain"), "")
        self.assertNotIn("a.txt", self.git(checkout, "ls-tree", "--name-only", "HEAD"))

    def test_formats_in_the_main_checkout(self):
        with tempfile.TemporaryDirectory() as tmp:
            repo = self.make_repo(tmp)
            (repo / "comp" / "a.txt").write_text("bad\n")
            self.git(repo, "add", "comp/a.txt")
            self.git(repo, "commit", "-qm", "change")
            self.assert_formatted_commit(repo)

    def test_formats_in_a_linked_worktree(self):
        with tempfile.TemporaryDirectory() as tmp:
            repo = self.make_repo(tmp)
            tree = pathlib.Path(tmp) / "tree"
            self.git(repo, "worktree", "add", "-q", "-b", "feature", str(tree))
            (tree / "comp" / "a.txt").write_text("bad\n")
            self.git(tree, "add", "comp/a.txt")
            self.git(tree, "commit", "-qm", "change")
            self.assert_formatted_commit(tree)

    def test_skips_partly_staged_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            repo = self.make_repo(tmp)
            (repo / "comp" / "a.txt").write_text("bad\n")
            self.git(repo, "add", "comp/a.txt")
            (repo / "comp" / "a.txt").write_text("bad unstaged\n")
            self.git(repo, "commit", "-qm", "change")
            self.assertEqual(self.git(repo, "show", "HEAD:comp/a.txt"), "bad\n")
            self.assertEqual((repo / "comp" / "a.txt").read_text(), "bad unstaged\n")

    def test_partial_commit_leaves_files_and_index_consistent(self):
        with tempfile.TemporaryDirectory() as tmp:
            repo = self.make_repo(tmp)
            (repo / "comp" / "a.txt").write_text("bad\n")
            self.git(repo, "commit", "-qm", "change", "--", "comp/a.txt")
            self.assertEqual(self.git(repo, "show", "HEAD:comp/a.txt"), "bad\n")
            self.assertEqual(self.git(repo, "status", "--porcelain"), "")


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

    def run_pre_push(self, refs, sail_mount=None):
        """Run the hook in dry-run mode. sail_mount is the folder the running
        Sail container mounts; by default this checkout's locker-backend/."""
        env = {**os.environ, "PRE_PUSH_DRY_RUN": "1",
               "PRE_PUSH_SAIL_MOUNT": str(self.repo / "locker-backend") if sail_mount is None else sail_mount}
        result = subprocess.run(
            [str(self.repo / ".githooks" / "pre-push"), "origin", "url"], cwd=self.repo,
            input=refs, capture_output=True, text=True, env=env,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout

    def pre_push(self, refs, sail_mount=None):
        return re.findall(r"🚀 pre-push: ([\w-]+):", self.run_pre_push(refs, sail_mount))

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

    def test_backend_checks_run_through_sail(self):
        self.git("switch", "-qc", "backend-work")
        sha = self.commit("locker-backend/a.php", "x")
        out = self.run_pre_push(f"refs/heads/backend-work {sha} refs/heads/backend-work {'0' * 40}\n")
        self.assertIn("pre-push: locker-backend: ./vendor/bin/sail composer quality", out)

    def test_backend_checks_skip_when_sail_serves_another_checkout(self):
        self.git("switch", "-qc", "backend-work")
        sha = self.commit("locker-backend/a.php", "x")
        refs = f"refs/heads/backend-work {sha} refs/heads/backend-work {'0' * 40}\n"
        with tempfile.TemporaryDirectory() as other:
            out = self.run_pre_push(refs, sail_mount=other)
        self.assertNotIn("🚀 pre-push: locker-backend", out)
        self.assertIn("not this checkout", out)
        out = self.run_pre_push(refs, sail_mount="")
        self.assertNotIn("🚀 pre-push: locker-backend", out)
        self.assertIn("Sail is not running", out)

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
