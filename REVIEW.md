# Review instructions

These rules apply to pull request reviews only. Project rules live in
`AGENTS.md` and in each component's `.agents/rules/`. Treat a violation of
those rules as a finding, but do not repeat them here.

## What Important means here

Reserve Important for findings that break behavior, lose data, weaken security,
or break a deployed locker or client:

- `locker-client/` sends an unlock again when the first request may have
  reached the lock board, or lets polling run ahead of a queued unlock.
  The same applies to `locker-firmware/` (ESP32), which also drives the lock
  board and reads the MQTT contract.
- Backend code talks to hardware directly, or publishes MQTT outside the typed
  publishers in `locker-backend/app/Mqtt/` (ADR-0008).
- Code writes a read model directly where an aggregate and event path exists,
  or changes the shape of a stored event without a path for old events.
- An MQTT topic or payload change that a deployed `locker-client` or
  `locker-firmware` cannot read, or code that mixes up message id and
  transaction id (ADR-0002).
- An API response shape changes and the PR does not regenerate the mobile
  client.
- `mobile-app/src/store/generatedApi.ts` changes without a matching backend
  API change. That is a hand edit.
- An endpoint or Filament action has no authorization check, or a user can act
  on another user's compartment.
- Secrets, provisioning tokens, MQTT credentials or personal data appear in
  logs, error messages, MQTT payloads or committed fixtures.
- A migration that is not backward compatible on PostgreSQL.
- A change that needs a Full ADR (see "When an ADR is needed" in `AGENTS.md`)
  and links no ADR PR. A Full ADR is its own PR, opened before the code.

Style, naming, refactoring and wording suggestions are Nit at most.

## Cap the nits

Report at most five Nits per review. Keep the five that help the most.

## Do not report

- Anything CI or the git hooks already enforce: Pint, PHPStan, ESLint,
  Prettier, `tsc`, `expo-doctor`, `expo install --check`, oxlint and oxfmt in
  `locker-client/`, and the Conventional Commits format of commit messages and
  PR titles.
- The content of generated or vendored files: `generatedApi.ts`, `*.lock`,
  `pnpm-lock.yaml`, `locker-backend/public/build/` and KiCad files under
  `hardware/`.
- Missing new documentation in a code PR. New docs go in a separate docs PR.
- Problems in lines the PR does not touch, unless the PR makes them worse.
  Report those as Pre-existing.
- A missing Full ADR for a change to which roles see which admin views or log
  entries. That is not a change to a security boundary.

## Always check

- A bug fix has a regression test that fails without the fix.
- A change to an access rule (who may see, open or receive what) applies at
  every place that reads the same data, also outside the diff. Search for
  each reader of the tables or models behind the rule, not only for the
  callers of the changed function. Readers include broadcasts, alerts,
  Filament resources and API resources. In a self-review, this search is
  part of the review.
- A new role, permission or owner has an answer for its whole life cycle:
  who can give, change and remove it, and what happens to its last holder.
- A new or changed migration still runs when you upgrade from the oldest
  supported release with data. A test covers it.
- A new route parameter, such as an organization slug, cannot match a fixed
  route. A test covers it.
- Backend tests mock the MQTT boundary. No test needs a running
  `locker-client` or lock board.
- A new or changed endpoint uses a Form Request, a JSON Resource and a Policy,
  and Scramble can infer its types.
- New PHP files start with `declare(strict_types=1);`.
- An MQTT topic or payload change updates `docs/asyncapi/mqtt.yaml` and its
  schemas and examples, the canonical contract (ADR-0015).
- New user-facing mobile text uses `t(...)` keys, with both `en` and `de`
  entries in `mobile-app/src/i18n/resources.ts`.
- When the change makes a website page wrong, the PR fixes that page.
- When the change makes an ADR wrong, the PR edits the ADR only while it is
  editable. Otherwise it supersedes the ADR or updates its status line (see
  the `writing-adrs` skill).
- A design trade-off inside one component has a Plan section in the PR
  description.
- A git hook that changes into a component folder runs every git command as
  `git -C "$root" …`. In a linked worktree, git gives hooks an absolute
  `GIT_DIR`, so a plain `git add` in a component folder stages the path at the
  repository root. Hook tests must run in a linked worktree.
- Hook tests that make temporary repositories isolate them from the global
  git config of the machine, for example with `GIT_CONFIG_GLOBAL=/dev/null`
  and `GIT_CONFIG_NOSYSTEM=1`. A global `core.hooksPath` or
  `commit.gpgsign` runs other hooks or signing on each test commit, and the
  tests fail on that machine only.
- A hook or script that runs `./vendor/bin/sail` must check the code of its
  own checkout. Docker Compose names the project after the folder
  (`locker-backend`), and `docker-compose.yml` sets no `name:`. In a linked
  worktree, Sail runs the command in the stack that another checkout started,
  so it checks the code of that checkout.
- A guide that runs `./vendor/bin/sail` or `docker compose up` for the
  development stack runs `composer install` on the host first. The bind mount
  `.:/var/www/html` hides the `vendor/` folder of the image, and the `db`
  service mounts its `testing` database script from `vendor/laravel/sail/`.
  A documented `composer install` outside the stack must pass with only the
  `.env.example` values. Its `post-autoload-dump` script boots the app
  (`php artisan package:discover`), and `routes/channels.php` then needs the
  `REVERB_*` values that only `docker-compose.yml` sets. Without them it exits
  with code 1. Run the command in a clean checkout before you approve. The
  same applies to every `php artisan` command on the host, `composer dev`
  included.
- A `pre-push` hook that reads the refs on stdin selects branches by the
  remote ref, not the local ref. For `git push origin HEAD`, `HEAD:<branch>`
  or `<sha>:<branch>`, git passes `HEAD` or the raw SHA as the local ref.
  Hook tests include a `HEAD` push.
- A Claude Code hook command in `.claude/settings.json` finds project scripts
  through `$CLAUDE_PROJECT_DIR`, not the current directory. The hook runs in
  the session's current directory, which can be another repository.
- A gate that must stop an agent action goes in a git hook with an env
  variable that each agent tool sets (as `OPEN_LOCKER_AGENT` in `pre-push`),
  not in an agent hook that parses the command. git sees every push form; a
  command parser does not. A change to the gate covers Claude Code and
  Cursor.
- A Node hook script that runs only as the main module compares real paths.
  Node resolves `import.meta.url` through symlinks but keeps
  `process.argv[1]` as given, so `process.argv[1] === fileURLToPath(...)` is
  false when the project path contains a symlink, and the hook does nothing.
- Agent hooks stay small: they remind the agent and leave judgment to it.
  Parsing shell commands or git output in a hook to decide what happened
  breaks on every new command form. A reminder hook must match too much,
  not too little: a false reminder costs one skipped step, but a missed
  match skips the review. Test a matcher with quoted values that contain
  spaces (`git -C "my dir" push`, `VAR="a b" git push`) and with
  `(git push)` and `time git push`.
- A doc or hook message that says "CI checks it" must match the workflow
  triggers. The component CI workflows run on `pull_request` and on a push
  to `main` only, and they skip `**/*.md`. A pushed branch without a PR gets
  no CI run.
- A component pre-commit hook formats every `.md` file that the component's
  `format:check` reads, also under `.agents/`. The component CI workflows
  skip `**/*.md` changes and `pre-push` skips `.agents/`, so a badly formatted
  Markdown file fails only the next code PR of that component.
- A change to `.githooks/commit-msg`, `.github/commit-scopes.txt` or the PR
  title check is tested against `git log origin/main --format=%s` and against
  the examples in the `writing-commits` skill. The squash merge adds ` (#PR)`
  to the title.

## Evidence

- A claim about behavior needs a `file:line` citation in the source, not an
  inference from names.
- For MQTT or hardware findings, name the topic or handler and the path the
  message takes.
