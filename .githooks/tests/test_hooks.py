"""Tests for the commit-msg git hook and the review-after-push agent hook.

Run from the repository root: python3 -m unittest discover -s .githooks/tests
"""

import json
import pathlib
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[2]
COMMIT_MSG = ROOT / ".githooks" / "commit-msg"
REVIEW_HOOK = ROOT / ".agents" / "hooks" / "review-after-push.py"
FORMAT_LIB = ROOT / ".githooks" / "lib" / "format-staged.sh"


def commit_msg(subject):
    with tempfile.NamedTemporaryFile("w", suffix=".txt", delete=False) as f:
        f.write(subject + "\n\n# git comment line\n")
    return subprocess.run([str(COMMIT_MSG), f.name], cwd=ROOT, capture_output=True, text=True)


def review_hook(event):
    result = subprocess.run(
        ["python3", str(REVIEW_HOOK)], input=json.dumps(event), capture_output=True, text=True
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


class ReviewAfterPushTest(unittest.TestCase):
    def test_claude_successful_push_asks_for_review(self):
        answer = review_hook({
            "hook_event_name": "PostToolUse",
            "tool_input": {"command": "git push -u origin feat/x"},
            "tool_response": {"stdout": "", "stderr": "To github.com:o/r.git\n * [new branch] feat/x"},
        })
        self.assertIn("reviewing-prs", answer["hookSpecificOutput"]["additionalContext"])

    def test_cursor_successful_push_uses_cursor_format(self):
        answer = review_hook({
            "hook_event_name": "postToolUse",
            "tool_input": {"command": "cd repo && git push"},
            "tool_output": "Everything up-to-date",
        })
        self.assertIn("reviewing-prs", answer["additional_context"])

    def test_failed_push_and_other_commands_are_ignored(self):
        self.assertIsNone(review_hook({
            "hook_event_name": "PostToolUse",
            "tool_input": {"command": "git push"},
            "tool_response": {"stderr": "! [rejected] main -> main (fetch first)"},
        }))
        self.assertIsNone(review_hook({
            "hook_event_name": "PostToolUse",
            "tool_input": {"command": "git status"},
            "tool_response": {"stdout": "clean"},
        }))
        self.assertIsNone(review_hook({
            "hook_event_name": "PostToolUse",
            "tool_input": {"command": "cat > notes.txt <<'X'\nrun: cd repo && git push\nX"},
            "tool_response": {"stdout": ""},
        }))


class FormatStagedTest(unittest.TestCase):
    """format_staged formats fully staged files and leaves partly staged ones."""

    def test_formats_staged_files_and_skips_partly_staged_ones(self):
        with tempfile.TemporaryDirectory() as tmp:
            repo = pathlib.Path(tmp)
            git = lambda *a: subprocess.run(["git", *a], cwd=repo, check=True, capture_output=True)
            git("init", "-q")
            git("config", "user.email", "t@example.com")
            git("config", "user.name", "t")
            (repo / ".githooks" / "lib").mkdir(parents=True)
            (repo / ".githooks" / "lib" / "format-staged.sh").write_text(FORMAT_LIB.read_text())
            comp = repo / "comp"
            comp.mkdir()
            (comp / "clean.txt").write_text("bad\n")
            (comp / "partly.txt").write_text("bad\n")
            git("add", ".")
            git("commit", "-qm", "init")
            (comp / "clean.txt").write_text("bad bad\n")
            (comp / "partly.txt").write_text("bad bad\n")
            git("add", "comp")
            (comp / "partly.txt").write_text("bad bad unstaged\n")

            subprocess.run(
                ["bash", "-c", "source ../.githooks/lib/format-staged.sh && "
                 "format_staged comp '\\.txt$' sed -i s/bad/good/g"],
                cwd=comp, check=True, capture_output=True,
            )

            staged = lambda f: subprocess.run(
                ["git", "show", f":comp/{f}"], cwd=repo, capture_output=True, text=True
            ).stdout
            self.assertEqual(staged("clean.txt"), "good good\n")
            self.assertEqual(staged("partly.txt"), "bad bad\n")
            self.assertEqual((comp / "partly.txt").read_text(), "bad bad unstaged\n")


if __name__ == "__main__":
    unittest.main()
