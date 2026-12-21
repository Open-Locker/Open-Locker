# Open-Locker

<p align="center">
  <a href="logo_open_locker.svg">
    <img src="logo_open_locker.svg" alt="Open-Locker Logo" width="160" />
  </a>
</p>

[![Discord](https://img.shields.io/discord/1330191581273260113?style=flat-square&logo=discord&label=Discord&labelColor=%23FFF)](https://discord.gg/rZ74RYKN3H)

<!-- openCode badges: the images are fixed per badge level. When a new badge is
granted, copy its badgeUrl from the report linked below. -->
[![openCode: Krisensichere Wartung](https://badgeapi.opencode.de/api/v1/svg/c34e637c77fea4b8bfb06750cb588ec8.svg)](https://badges.opencode.de/?repositoryUrl=https%3A%2F%2Fgitlab.opencode.de%2FOC000075481431%2Fopen-locker)
[![openCode: Open Source](https://badgeapi.opencode.de/api/v1/svg/ff5e031b4839932510c7af3507d54616.svg)](https://badges.opencode.de/?repositoryUrl=https%3A%2F%2Fgitlab.opencode.de%2FOC000075481431%2Fopen-locker)

Open-Locker is an open source software and hardware platform for public lockers
used to store and share resources. The project includes the cloud services,
mobile experience, on-site controller, public website, and hardware blueprints
needed to run a deployment.

The project began with lockers operated by the county of Hameln-Pyrmont for
lending equipment such as laptops and VR headsets. It is sponsored by
[Smart City Hameln-Pyrmont](https://mitwirkportal.de/informieren) and developed
by a community learning together while building useful public infrastructure.

## Architecture

The mobile app talks to the Laravel backend. The backend sends commands over
MQTT to an on-site controller (a Raspberry Pi or an ESP32), which drives the
RS485 lock boards. [The architecture overview](docs/Architecture.md) describes
the components, the repository structure and the contracts between them.

## Getting started

Use [the installation guide](docs/Installation.md) for backend and Raspberry Pi
setup. Component-specific details live in:

- [Backend documentation](locker-backend/README.md)
- [Locker client documentation](locker-client/README.md)
- [Website documentation](website/README.md)
- [Hardware-free simulator guide](docs/simulator.md)

## Community

Join our weekly meeting every Tuesday at **19:30 CET / 18:30 UTC** on
[Discord](https://discord.gg/rZ74RYKN3H), or participate through GitHub issues,
pull requests, and feedback. New contributors are welcome to listen in, ask
questions, or choose a component that interests them.

The repository is also mirrored on
[openCode](https://gitlab.opencode.de/OC000075481431/open-locker) for Public
Money, Public Code publication.

We also welcome organizations interested in sponsoring or adopting open digital
infrastructure for community resource sharing. Contact the project through
Discord or open a GitHub issue.

Please check out the [Code of Conduct](CODE_OF_CONDUCT.md) to see how to properly interact with our community.

If you want to contact us, you can reach out via
[Discord](https://discord.gg/rZ74RYKN3H) or email us at
[moin@merona.de](mailto:moin@merona.de).

To report a security vulnerability, see [SECURITY.md](SECURITY.md).

## License

Open-Locker is available under the [AGPL v3](LICENSE.md).
