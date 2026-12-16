# Changelog

Open-Locker releases each component on its own, with its own tag prefix. The
release workflows generate the notes with [git-cliff](https://git-cliff.org/)
from Conventional Commits (configs in [`.github/git-cliff/`](.github/git-cliff/))
and publish them as a
[GitHub Release](https://github.com/Open-Locker/Open-Locker/releases). Entries
marked "tag only" have no GitHub Release and no release notes.

| Component     | Tag prefix  | Image / artifact                         |
| ------------- | ----------- | ---------------------------------------- |
| Backend       | `backend-v` | `ghcr.io/open-locker/locker-backend`     |
| Locker client | `client-v`  | `ghcr.io/open-locker/locker-client`      |
| Mobile app    | `mobile-v`  | EAS builds                               |

Add a line here when you push a release tag.

## Backend

- [`backend-v1.0.0-beta.2.1`](https://github.com/Open-Locker/Open-Locker/releases/tag/backend-v1.0.0-beta.2.1) (2026-12-09)
- [`backend-v1.0.0-beta.2`](https://github.com/Open-Locker/Open-Locker/releases/tag/backend-v1.0.0-beta.2) (2026-12-08)
- [`backend-v1.0.0-beta.1`](https://github.com/Open-Locker/Open-Locker/releases/tag/backend-v1.0.0-beta.1) (2026-08-24, tag only)

## Locker client

- [`client-v1.0.0-beta.2`](https://github.com/Open-Locker/Open-Locker/releases/tag/client-v1.0.0-beta.2) (2026-12-09)
- [`client-v1.0.0-beta.1`](https://github.com/Open-Locker/Open-Locker/releases/tag/client-v1.0.0-beta.1) (2026-08-24, tag only)

## Mobile app

- [`mobile-v1.0.0-beta.2.1`](https://github.com/Open-Locker/Open-Locker/releases/tag/mobile-v1.0.0-beta.2.1) (2026-12-09, tag only)
- [`mobile-v1.0.0-beta.2`](https://github.com/Open-Locker/Open-Locker/releases/tag/mobile-v1.0.0-beta.2) (2026-12-08, tag only)
- [`mobile-v1.0.0-beta.1.1`](https://github.com/Open-Locker/Open-Locker/releases/tag/mobile-v1.0.0-beta.1.1) (2026-10-27)
- [`mobile-v1.0.0-beta.1`](https://github.com/Open-Locker/Open-Locker/releases/tag/mobile-v1.0.0-beta.1) (2026-08-24, tag only)
