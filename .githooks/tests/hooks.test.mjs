// Tests for the git hooks in .githooks/ and the agent settings that turn on the review gate.
// Run from the repository root: node --test .githooks/tests/hooks.test.mjs

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { after, describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const COMMIT_MSG = join(ROOT, '.githooks', 'commit-msg');
const FORMAT_LIB = join(ROOT, '.githooks', 'lib', 'format-staged.sh');
const PRE_PUSH = join(ROOT, '.githooks', 'pre-push');
const COMMITS_SKILL = join(ROOT, '.agents', 'skills', 'writing-commits', 'SKILL.md');
const ZERO = '0'.repeat(40);

const scratch = [];
after(() => scratch.forEach((dir) => rmSync(dir, { recursive: true, force: true })));

function tempDir() {
  const dir = mkdtempSync(join(tmpdir(), 'hooks-test-'));
  scratch.push(dir);
  return dir;
}

// The scratch repositories ignore the machine's git config, so a global
// core.hooksPath or commit.gpgsign cannot make the tests fail on one machine.
const ISOLATED_GIT = { GIT_CONFIG_GLOBAL: '/dev/null', GIT_CONFIG_NOSYSTEM: '1' };

function run(command, args, { cwd = ROOT, input, env = {} } = {}) {
  return spawnSync(command, args, { cwd, input, encoding: 'utf8', env: { ...process.env, ...ISOLATED_GIT, ...env } });
}

function git(cwd, ...args) {
  const result = run('git', args, { cwd });
  assert.equal(result.status, 0, result.stderr);
  return result.stdout;
}

function writeFile(path, text, mode) {
  mkdirSync(dirname(path), { recursive: true });
  writeFileSync(path, text);
  if (mode) chmodSync(path, mode);
}

function commitMsg(subject, env = {}) {
  const file = join(tempDir(), 'message.txt');
  writeFile(file, `${subject}\n\n# git comment line\n`);
  return run(COMMIT_MSG, [file], { env });
}

const prTitle = (title) => commitMsg(title, { COMMIT_MSG_PR_TITLE: '1', COMMIT_MSG_MAX_LENGTH: '64' });

describe('commit-msg', () => {
  it('accepts conventional subjects and the subjects git creates', () => {
    for (const subject of [
      'fix(backend): default locker banks to rs485_lock_board (#398)',
      'feat(firmware,backend): SoftAP provisioning (#57)',
      'feat(realtime)!: connect to the advertised Reverb server',
      'chore: bump tooling',
      'Revert "feat(admin): show audit history"',
      "Merge branch 'main' into feature",
      'fixup! fix(backend): typo',
    ]) {
      const result = commitMsg(subject);
      assert.equal(result.status, 0, `${subject}\n${result.stderr}`);
    }
  });

  it('rejects subjects git-cliff would drop or the project does not allow', () => {
    for (const subject of [
      'admin: eager-load the relations Filament tables resolve per row (#412)',
      'adds publiccode.yml',
      'feat(mobile): unknown scope alias',
      'fix(backend):missing space',
      `fix(backend): ${'x'.repeat(70)}`,
    ]) {
      assert.equal(commitMsg(subject).status, 1, subject);
    }
  });

  it('accepts every writing-commits example as a commit and as a PR title', () => {
    const block = readFileSync(COMMITS_SKILL, 'utf8').split('## Examples')[1].split('```')[1];
    const examples = block.split('\n').filter((line) => line.trim());
    assert.ok(examples.length > 0);
    for (const subject of examples) {
      assert.equal(commitMsg(subject).status, 0, subject);
      assert.equal(prTitle(subject).status, 0, subject);
    }
  });
});

describe('PR title check', () => {
  it('leaves room for the squash suffix', () => {
    assert.equal(prTitle('docs(agents): shared agent setup for Claude Code and Cursor').status, 0);
    assert.equal(prTitle(`fix(backend): ${'x'.repeat(51)}`).status, 1);
  });

  it('gives PR titles no merge, revert or fixup exception', () => {
    for (const title of ["Merge branch 'main' into x", 'Revert "feat(admin): x"', 'fixup! fix: x']) {
      assert.equal(prTitle(title).status, 1, title);
    }
  });

  it('accepts the titles Dependabot writes and keeps the limit for people', () => {
    const config = readFileSync(join(ROOT, '.github', 'dependabot.yml'), 'utf8');
    const ecosystems = config.match(/package-ecosystem:/g).length;
    const prefixes = config.match(/^ {6}prefix: "chore\(deps\)"$/gm) ?? [];
    assert.equal(prefixes.length, ecosystems, 'each update needs commit-message prefix "chore(deps)"');
    assert.doesNotMatch(config, /prefix-development|include: scope/, 'these bring back the deps-dev scope');

    const workflow = readFileSync(join(ROOT, '.github', 'workflows', 'pr-title.yml'), 'utf8');
    const limits = workflow.match(/user\.login == 'dependabot\[bot\]' && '(\d+)' \|\| '64'/);
    assert.ok(limits, 'pr-title.yml needs a separate length limit for dependabot[bot]');
    const botTitle = (title) =>
      commitMsg(title, { COMMIT_MSG_PR_TITLE: '1', COMMIT_MSG_MAX_LENGTH: limits[1] });

    const title = 'chore(deps): bump serversideup/php from 8.4.27-fpm-nginx to 8.5.12-fpm-nginx '
      + 'in /locker-backend/docker/8.4 in the docker-images group across 1 directory';
    assert.equal(botTitle(title).status, 0, botTitle(title).stderr);
    assert.equal(botTitle('chore(deps-dev): bump x from 1 to 2').status, 1);
    assert.equal(prTitle('chore(deps): bump @opentelemetry/sdk-logs from 0.222.0 to 0.223.2').status, 1);
  });
});

describe('CI on Dependabot PRs', () => {
  const read = (...path) => readFileSync(join(ROOT, '.github', ...path), 'utf8');

  it('skips the EAS builds, which need EXPO_TOKEN', () => {
    const workflow = read('workflows', 'mobile-app-build.yml');
    for (const job of ['android', 'ios']) {
      const condition = workflow.split(`\n  ${job}:\n`)[1].split('\n    needs:')[0];
      assert.match(condition, /github\.event\.pull_request\.user\.login != 'dependabot\[bot\]'/, job);
    }
  });

  it('does not bump the packages Expo pins', () => {
    const mobile = read('dependabot.yml').split('directory: /mobile-app')[1].split('package-ecosystem')[0];
    // The versions Expo refused in #473, and expo, which changes the pins.
    for (const name of ['expo', 'react', 'react-dom', 'react-native-reanimated', 'react-native-svg', 'react-native-worklets']) {
      assert.match(mobile, new RegExp(`dependency-name: '${name}'\\n`), name);
    }
  });

  it('checks Expo versions against the installed SDK, not online data', () => {
    const workflow = read('workflows', 'mobile-app-ci.yml');
    for (const command of ['expo install --check', 'expo-doctor']) {
      const step = workflow.split('\n      - name: ').find((text) => text.includes(command));
      assert.match(step, /EXPO_OFFLINE: '1'/, command);
    }
  });

  it('labels PRs without pull_request_target, which GitHub blocks', () => {
    const workflow = read('workflows', 'pr-labeler.yml');
    assert.doesNotMatch(workflow.replace(/^#.*$/gm, ''), /pull_request_target/);
  });
});

describe('format_staged in a real pre-commit hook', () => {
  const HOOK = `#!/bin/bash
cd comp || exit 1
source ../.githooks/lib/format-staged.sh
format_staged comp '\\.txt$' sed -i s/bad/good/g
`;

  function makeRepo() {
    const base = tempDir();
    const repo = join(base, 'repo');
    mkdirSync(repo);
    git(repo, 'init', '-q', '-b', 'main');
    git(repo, 'config', 'user.email', 't@example.com');
    git(repo, 'config', 'user.name', 't');
    writeFile(join(repo, '.githooks', 'lib', 'format-staged.sh'), readFileSync(FORMAT_LIB, 'utf8'));
    writeFile(join(repo, '.githooks', 'pre-commit'), HOOK, 0o755);
    writeFile(join(repo, 'comp', 'a.txt'), 'start\n');
    git(repo, 'add', '.');
    git(repo, 'commit', '-qm', 'init');
    git(repo, 'config', 'core.hooksPath', '.githooks');
    return { base, repo };
  }

  function assertFormattedCommit(checkout) {
    assert.equal(git(checkout, 'show', 'HEAD:comp/a.txt'), 'good\n');
    assert.equal(git(checkout, 'status', '--porcelain'), '');
    assert.doesNotMatch(git(checkout, 'ls-tree', '--name-only', 'HEAD'), /a\.txt/);
  }

  it('formats in the main checkout', () => {
    const { repo } = makeRepo();
    writeFile(join(repo, 'comp', 'a.txt'), 'bad\n');
    git(repo, 'add', 'comp/a.txt');
    git(repo, 'commit', '-qm', 'change');
    assertFormattedCommit(repo);
  });

  it('formats in a linked worktree', () => {
    const { base, repo } = makeRepo();
    const tree = join(base, 'tree');
    git(repo, 'worktree', 'add', '-q', '-b', 'feature', tree);
    writeFile(join(tree, 'comp', 'a.txt'), 'bad\n');
    git(tree, 'add', 'comp/a.txt');
    git(tree, 'commit', '-qm', 'change');
    assertFormattedCommit(tree);
  });

  it('formats files whose names git quotes', () => {
    const { repo } = makeRepo();
    for (const name of ['café.txt', 'two words.txt']) writeFile(join(repo, 'comp', name), 'bad\n');
    git(repo, 'add', 'comp');
    git(repo, 'commit', '-qm', 'change');
    assert.equal(git(repo, 'show', 'HEAD:comp/café.txt'), 'good\n');
    assert.equal(git(repo, 'show', 'HEAD:comp/two words.txt'), 'good\n');
    assert.equal(git(repo, 'status', '--porcelain'), '');
  });

  it('has_staged finds only matching staged files of the component', () => {
    const { repo } = makeRepo();
    const hasStaged = () =>
      run('bash', ['-c', "cd comp && source ../.githooks/lib/format-staged.sh && has_staged comp '\\.txt$'"], { cwd: repo }).status;
    writeFile(join(repo, 'comp', 'b.md'), 'x\n');
    writeFile(join(repo, 'other', 'c.txt'), 'x\n');
    git(repo, 'add', '.');
    assert.equal(hasStaged(), 1);
    writeFile(join(repo, 'comp', 'café.txt'), 'x\n');
    git(repo, 'add', '.');
    assert.equal(hasStaged(), 0);
  });

  it('skips partly staged files', () => {
    const { repo } = makeRepo();
    writeFile(join(repo, 'comp', 'a.txt'), 'bad\n');
    git(repo, 'add', 'comp/a.txt');
    writeFile(join(repo, 'comp', 'a.txt'), 'bad unstaged\n');
    git(repo, 'commit', '-qm', 'change');
    assert.equal(git(repo, 'show', 'HEAD:comp/a.txt'), 'bad\n');
    assert.equal(readFileSync(join(repo, 'comp', 'a.txt'), 'utf8'), 'bad unstaged\n');
  });

  it('leaves files and the index consistent in a partial commit', () => {
    const { repo } = makeRepo();
    writeFile(join(repo, 'comp', 'a.txt'), 'bad\n');
    git(repo, 'commit', '-qm', 'change', '--', 'comp/a.txt');
    assert.equal(git(repo, 'show', 'HEAD:comp/a.txt'), 'bad\n');
    assert.equal(git(repo, 'status', '--porcelain'), '');
  });
});

describe('pre-push checks the components of the pushed branch', () => {
  function makeRepo() {
    const repo = tempDir();
    git(repo, 'init', '-q', '-b', 'main');
    git(repo, 'config', 'user.email', 't@example.com');
    git(repo, 'config', 'user.name', 't');
    writeFile(join(repo, '.githooks', 'pre-push'), readFileSync(PRE_PUSH, 'utf8'), 0o755);
    commit(repo, 'mobile-app/a.ts', 'base');
    git(repo, 'update-ref', 'refs/remotes/origin/main', 'HEAD');
    return repo;
  }

  function commit(repo, path, text) {
    writeFile(join(repo, path), text);
    git(repo, 'add', '.');
    git(repo, 'commit', '-qm', 'c');
    return git(repo, 'rev-parse', 'HEAD').trim();
  }

  /** Run the hook in dry-run mode. sailMount is the folder the running Sail
   *  container mounts; by default this checkout's locker-backend/. */
  function runPrePush(repo, refs, sailMount = join(repo, 'locker-backend'), hostPhp = '') {
    const result = run(join(repo, '.githooks', 'pre-push'), ['origin', 'url'], {
      cwd: repo,
      input: refs,
      env: { PRE_PUSH_DRY_RUN: '1', PRE_PUSH_SAIL_MOUNT: sailMount, PRE_PUSH_HOST_PHP: hostPhp, OPEN_LOCKER_AGENT: '', CURSOR_AGENT: '' },
    });
    assert.equal(result.status, 0, result.stderr);
    return result.stdout;
  }

  const checked = (output) => [...output.matchAll(/🚀 pre-push: ([\w-]+):/g)].map((m) => m[1]);

  function backendBranch() {
    const repo = makeRepo();
    git(repo, 'switch', '-qc', 'backend-work');
    const sha = commit(repo, 'locker-backend/a.php', 'x');
    return { repo, sha, refs: `refs/heads/backend-work ${sha} refs/heads/backend-work ${ZERO}\n` };
  }

  it('skips a pushed commit that is not checked out, because the checks read the working tree', () => {
    const { repo, refs } = backendBranch();
    git(repo, 'switch', '-qc', 'client-work', 'main');
    commit(repo, 'locker-client/a.ts', 'x');
    const output = runPrePush(repo, refs);
    assert.deepEqual(checked(output), []);
    assert.match(output, /refs\/heads\/backend-work is not checked out/);
  });

  it('warns when a checked component has uncommitted changes', () => {
    const { repo, refs } = backendBranch();
    writeFile(join(repo, 'locker-backend', 'a.php'), 'fixed only in the working tree');
    const output = runPrePush(repo, refs);
    assert.deepEqual(checked(output), ['locker-backend']);
    assert.match(output, /locker-backend has uncommitted changes/);
  });

  it('checks HEAD and SHA pushes', () => {
    const { repo, sha } = backendBranch();
    for (const local of ['HEAD', sha]) {
      assert.deepEqual(checked(runPrePush(repo, `${local} ${sha} refs/heads/backend-work ${ZERO}\n`)), ['locker-backend']);
    }
  });

  it('runs the backend checks through Sail', () => {
    const { repo, refs } = backendBranch();
    assert.match(runPrePush(repo, refs), /pre-push: locker-backend: \.\/vendor\/bin\/sail composer quality/);
  });

  it('prefers the local PHP over Sail, also when Sail serves another checkout', () => {
    const { repo, refs } = backendBranch();
    for (const sail of [join(repo, 'locker-backend'), tempDir(), '']) {
      const output = runPrePush(repo, refs, sail, '1');
      assert.match(output, /🚀 pre-push: locker-backend: composer quality\n/);
      assert.doesNotMatch(output, /sail/i);
    }
  });

  it('explains the local setup when the local backend checks fail', () => {
    const { repo, refs } = backendBranch();
    const bin = tempDir();
    writeFile(join(bin, 'composer'), '#!/bin/sh\nexit 1\n', 0o755);
    const result = run(join(repo, '.githooks', 'pre-push'), ['origin', 'url'], {
      cwd: repo,
      input: refs,
      env: { PATH: `${bin}:${process.env.PATH}`, PRE_PUSH_HOST_PHP: '1', PRE_PUSH_SAIL_MOUNT: '', OPEN_LOCKER_AGENT: '', CURSOR_AGENT: '' },
    });
    assert.equal(result.status, 1);
    assert.match(result.stderr, /\.\/vendor\/bin\/sail up -d db/);
    assert.match(result.stderr, /locker-backend\/README\.md/);
  });

  it('skips the backend checks when Sail serves another checkout or does not run', () => {
    const { repo, refs } = backendBranch();
    let output = runPrePush(repo, refs, tempDir());
    assert.doesNotMatch(output, /🚀 pre-push: locker-backend/);
    assert.match(output, /not this checkout/);
    output = runPrePush(repo, refs, '');
    assert.doesNotMatch(output, /🚀 pre-push: locker-backend/);
    assert.match(output, /Sail is not running/);
    assert.match(output, /composer install/);
  });

  it('says that nothing ran when it checked no component', () => {
    const { repo, refs } = backendBranch();
    git(repo, 'switch', '-q', 'main');
    const output = runPrePush(repo, refs);
    assert.doesNotMatch(output, /all checks passed/);
    assert.match(output, /CI checks it in the pull request/);
  });

  describe('self-review gate for agents', () => {
    const agentPush = (repo, refs, env = {}) =>
      run(join(repo, '.githooks', 'pre-push'), ['origin', 'url'], {
        cwd: repo,
        input: refs,
        env: { PRE_PUSH_DRY_RUN: '1', PRE_PUSH_SAIL_MOUNT: '', OPEN_LOCKER_AGENT: '1', CURSOR_AGENT: '', ...env },
      });
    const markReviewed = (repo, sha) => {
      const file = git(repo, 'rev-parse', '--git-path', 'open-locker-self-review').trim();
      writeFile(resolve(repo, file), `${sha}\n`);
    };

    it('stops an agent push until the pushed commit is reviewed', () => {
      const { repo, refs } = backendBranch();
      const result = agentPush(repo, refs);
      assert.equal(result.status, 1);
      assert.match(result.stderr, /reviewing-prs/);
      assert.match(result.stderr, /open-locker-self-review/);
    });

    it('lets the push go after the review is recorded for that commit', () => {
      const { repo, sha, refs } = backendBranch();
      markReviewed(repo, sha);
      assert.equal(agentPush(repo, refs).status, 0);
      commit(repo, 'locker-backend/b.php', 'new commit after the review');
      const head = git(repo, 'rev-parse', 'HEAD').trim();
      assert.equal(agentPush(repo, `refs/heads/backend-work ${head} refs/heads/backend-work ${sha}\n`).status, 1);
    });

    it('names the diff to review: the whole branch first, then only the new commits', () => {
      const { repo, sha, refs } = backendBranch();
      const main = git(repo, 'rev-parse', 'main').trim();
      assert.match(agentPush(repo, refs).stderr, new RegExp(`git diff ${main}\\.\\.${sha}`));
      markReviewed(repo, sha);
      commit(repo, 'locker-backend/b.php', 'fix after the review');
      const head = git(repo, 'rev-parse', 'HEAD').trim();
      const result = agentPush(repo, `refs/heads/backend-work ${head} refs/heads/backend-work ${sha}\n`);
      assert.match(result.stderr, new RegExp(`git diff ${sha}\\.\\.${head}`));
    });

    it('prints a record command for the pushed ref, which also works with git before 2.31', () => {
      const { repo, sha, refs } = backendBranch();
      // An old git echoes the unknown --path-format option instead of failing.
      const bin = tempDir();
      writeFile(
        join(bin, 'git'),
        `#!/bin/bash\nfor a in "$@"; do [ "$a" = --path-format=absolute ] && echo "$a"; done\nargs=()\nfor a in "$@"; do [ "$a" != --path-format=absolute ] && args+=("$a"); done\nexec ${run('bash', ['-c', 'command -v git']).stdout.trim()} "\${args[@]}"\n`,
        0o755,
      );
      const oldGit = { PATH: `${bin}:${process.env.PATH}` };
      const record = join(repo, '.git', 'open-locker-self-review');
      const message = agentPush(repo, refs, oldGit).stderr;
      assert.ok(message.includes(`git rev-parse refs/heads/backend-work >> "${record}"`), message);
      writeFile(record, `${sha}\n`);
      assert.equal(agentPush(repo, refs, oldGit).status, 0);
    });

    it('stops a Cursor agent push, which has CURSOR_AGENT=1', () => {
      const { repo, refs } = backendBranch();
      assert.equal(agentPush(repo, refs, { OPEN_LOCKER_AGENT: '', CURSOR_AGENT: '1' }).status, 1);
    });

    it('is turned on for Claude Code, with no after-push hook left', () => {
      const claude = JSON.parse(readFileSync(join(ROOT, '.claude', 'settings.json'), 'utf8'));
      assert.equal(claude.env.OPEN_LOCKER_AGENT, '1');
      assert.ok(!existsSync(join(ROOT, '.cursor', 'hooks.json')));
    });

    it('does not stop people, deletions or tags', () => {
      const { repo, sha, refs } = backendBranch();
      assert.equal(agentPush(repo, refs, { OPEN_LOCKER_AGENT: '' }).status, 0);
      const other = `(delete) ${ZERO} refs/heads/old ${sha}\nrefs/tags/v1 ${sha} refs/tags/v1 ${ZERO}\n`;
      assert.equal(agentPush(repo, other).status, 0);
    });
  });

  it('does not check a branch pushed as a tag', () => {
    const { repo, sha } = backendBranch();
    assert.deepEqual(checked(runPrePush(repo, `refs/heads/backend-work ${sha} refs/tags/t2 ${ZERO}\n`)), []);
  });

  it('checks nothing for tags, deletions and agent files', () => {
    const repo = makeRepo();
    git(repo, 'switch', '-qc', 'agents-work');
    const sha = commit(repo, 'mobile-app/.agents/rules/x.md', 'x');
    const refs =
      `refs/tags/v1 ${sha} refs/tags/v1 ${ZERO}\n` +
      `(delete) ${ZERO} refs/heads/old ${sha}\n` +
      `refs/heads/agents-work ${sha} refs/heads/agents-work ${ZERO}\n`;
    assert.deepEqual(checked(runPrePush(repo, refs)), []);
  });
});
