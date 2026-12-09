# ADR-0090: Each server publishes its own privacy policy

## Status

Proposed

## Date

2026-12-09

## Context

Both app stores require a privacy policy that users can read in the app, not
only on a website (Apple App Review Guideline 5.1.1(i); Google Play User Data
policy). The public beta (#380) needs this.

The app can connect to any Open-Locker server (**Change server**). The operator
of each server is the controller for the data on that server, so one fixed text
in the app is wrong for every self-hosted server. A link to open-locker.org has
the same problem.

The admin panel already manages one legal document, the terms of use
(ADR-0001). Users must accept each new terms version before they can open
compartments. A privacy policy is information (Art. 13 GDPR), not a contract:
users read it, but they do not accept it. People must also be able to read it
before they sign in, because the store and the GDPR require it before data is
collected.

## Decision

1. The backend stores the privacy policy as its own versioned document. An
   admin with `system.configure` publishes a new version in the admin panel
   (**Docs/Legal → Privacy policy**). Published versions are immutable. The
   newest published version is the current one.
2. Publishing records the stored event `PrivacyPolicyVersionPublished` on the
   `PrivacyPolicyAggregate`. The `PrivacyPolicyProjector` writes the
   `privacy_policy_versions` read model. The event shows in the audit log under
   **Terms & Legal**.
3. `GET /api/privacy-policy` returns the current version
   (`version`, `content`, `published_at`) **without authentication**. It returns
   404 when the server has not published a privacy policy. It is throttled to
   60 requests per minute per IP address.
4. The mobile app shows a **Privacy policy** button on the sign-in screen and on
   the account screen. The button opens a screen that loads the text from the
   selected server and renders it like the terms (sanitized HTML in an Expo DOM
   component).
5. There is no acceptance. Publishing a new version sends no emails and does
   not lock users out.
6. `GET /privacy-policy` (web, not `/api`) shows the same current version as
   a public HTML page, without authentication and throttled like the API.
   The backend removes scripts, event handlers and unsafe URLs from the HTML
   before it renders it. It answers 404 with a short notice when nothing is
   published. This URL goes into both store listings, for example
   `https://open-locker.cloud/privacy-policy`. Like the password reset page
   (ADR-0003) and the email verification page (ADR-0011, ADR-0012), it is an
   exception to "API-only, no public views except the admin panel".
7. The privacy policy on open-locker.org covers only the website and links to
   the service's page.

## Rationale

- The text comes from the server that processes the data, so it is correct for
  open-locker.cloud and for self-hosted servers.
- The admin publishes the text once. The app, the public page and the store
  listings show the same version, so there is no second copy to keep in step.
- A change to the text needs no app release.
- The event-sourced path matches the terms and puts each publication in the
  audit log with its actor, at no extra cost.
- A separate document keeps the terms gate unchanged. The terms code assumes
  exactly one document (`oldest('id')`), and every published terms version
  emails all users and locks them out until they accept.

## Alternatives Considered

### Alternative A: Fixed text in the app, copy on the website

- Pros: no backend change; works offline.
- Cons: wrong for self-hosted servers; each change needs an app release and a
  second copy on the website.
- Why not chosen: the controller differs per server.

### Alternative B: A second document kind in the terms tables

- Pros: reuses the terms admin page and versions.
- Cons: the terms gate, the notification reactor and the admin page all assume
  one document that users must accept. Each of them would need a kind filter,
  and a mistake locks users out or emails them for a privacy change.
- Why not chosen: more risk in a security-relevant gate than a small separate
  document.

### Alternative C: Store URL on the website

- Pros: no public HTML page in the backend.
- Cons: a second copy of the text for open-locker.cloud that the operator must
  keep the same as the server's; a self-hoster who publishes the app needs a
  website of their own.
- Why not chosen: the backend already has public pages for the same reason
  (ADR-0003, ADR-0011), and one copy of the text is safer than two.

## Consequences

### Positive

- Every server operator shows their own privacy policy in the app.
- Users can read it before they sign in.

### Negative

- One more public, unauthenticated endpoint and one more public page.
- Two renderers for the same HTML: the app (DOMPurify) and the page (the
  backend's HTML sanitizer).

### Risks

- The endpoint and the page return admin-written HTML. The app sanitizes it
  with DOMPurify, the same as the terms; the page sanitizes it on the server.
  The content is public by design, so it must not contain secrets.
- A server without a published privacy policy shows "This server has not
  published a privacy policy." Operators must publish one before they invite
  users.

## Rollout / Migration

1. Deploy the backend. The migration creates an empty
   `privacy_policy_versions` table.
2. Publish the first version in the admin panel.
3. Enter `https://<server>/privacy-policy` as the privacy policy URL in App
   Store Connect and in the Play Console.
4. Release the app. Older app versions ignore the endpoint.

To roll back, remove the app button and the route. The stored events stay.

## Confirmation

- `PrivacyPolicyTest`: the endpoint answers without a token, returns
  the newest version, and returns 404 when nothing is published.
- `PrivacyPolicyTest`: publishing numbers versions in sequence, keeps old
  versions unchanged, records the audited stored event and notifies nobody;
  only users with `system.configure` reach the admin page, and its action
  publishes a version.
- `PrivacyPolicyTest`: the public page answers without login, shows the newest
  version, removes scripts and event handlers, and answers 404 when nothing is
  published.
- `privacyPolicyState.test.ts` (mobile): the screen state maps loading, 404,
  other errors and content correctly.
- Bench check: on the emulator, the sign-in screen opens the privacy policy of
  the selected server.

## Supersedes / Superseded By

- Supersedes: none
- Superseded by: none

## References

- Related issues: #380
- Related ADRs: ADR-0001 (terms of use as a required document)
- Apple App Review Guidelines 5.1.1(i):
  https://developer.apple.com/app-store/review/guidelines/#data-collection-and-storage
- Google Play User Data policy:
  https://support.google.com/googleplay/android-developer/answer/10144311
