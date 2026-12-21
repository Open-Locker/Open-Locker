---
title: Install the client
description: Prepare Raspberry Pi OS, install Docker and set up the locker client files.
sidebar:
  order: 4
---

When you finish this page, the Pi has Docker and a `locker-client` folder that points at your
USB-to-RS485 adapter. You start the client on the [next page](/dokumentation/raspberry-pi/commissioning/),
because it needs a token that is valid for 24 hours only.

## Prepare the operating system

1. Write **Raspberry Pi OS Lite (64-bit)** to the card with
   [Raspberry Pi Imager](https://www.raspberrypi.com/software/). A 32-bit OS does not work, because
   no 32-bit ARM client image is published.
2. In the Imager's settings, set a user, enable SSH, and set the Wi-Fi if you do not use Ethernet.
3. Start the Pi and connect to it with SSH.
4. Update the system:

   ```bash
   sudo apt update && sudo apt full-upgrade -y
   ```

## Install Docker

1. Install Docker Engine and the Compose plugin as described for
   [Debian in the Docker documentation](https://docs.docker.com/engine/install/debian/). Docker
   points 64-bit Raspberry Pi OS to those instructions.
2. Let your user run Docker, then log out and back in:

   ```bash
   sudo usermod -aG docker $USER
   ```

3. Check it:

   ```bash
   docker compose version
   docker info
   ```

   You should see the Compose version, then the daemon details with no permission error.

## Get the client files

```bash
sudo apt install -y git
git clone --depth 1 https://github.com/Open-Locker/Open-Locker.git
cd Open-Locker/locker-client
cp .env.example .env
chmod 600 .env
mkdir -p config data
chmod 700 data
cp locker-config.yml.example config/locker-config.yml
```

Keep `.env` and `data/` private. `.env` will hold the token and the bootstrap password, and `data/` will hold the client's MQTT login. Never use `chmod 777` on them.

## Point the client at the adapter

1. Plug in the adapter and list the serial devices:

   ```bash
   ls -l /dev/serial/by-id/
   ```

   You should see one entry for the adapter, for example
   `usb-FTDI_USB_RS485-if00-port0 -> ../../ttyUSB0`. Use this path, not `/dev/ttyUSB0`, because
   `ttyUSB0` can change after a reboot.

2. In `docker-compose.yml`, change the left side of the `devices` line to your path:

   ```yaml
   devices:
     - /dev/serial/by-id/usb-FTDI_USB_RS485-if00-port0:/dev/ttyACM0
   ```

   The right side is the path inside the container. `config/locker-config.yml` already uses it as
   `serial.port`, so you change nothing there.

## Choose the image

Set `LOCKER_CLIENT_IMAGE_TAG` in `.env`:

- `latest` follows `main`. The Watchtower container in the Compose file checks for a new
  `latest` every 5 minutes and updates the client without asking.
- A release tag such as `client-v1.0.0-beta.2` pins one release. Use one for a beta or production
  bank. Find the tags on the
  [package page](https://github.com/orgs/Open-Locker/packages/container/package/locker-client).
- A `sha-<commit>` tag follows one commit. A release build of that commit publishes the tag again,
  so its image can change and Watchtower then updates the client.

Do not use `client-v1.0.0-beta.1` with the lock panel. That release drives only the Waveshare
relay board.

## Check the files

```bash
docker compose config
```

You should see the full configuration with your device path, and no error. Do not start the
client yet.

## Next

[Commission the client](/dokumentation/raspberry-pi/commissioning/).
