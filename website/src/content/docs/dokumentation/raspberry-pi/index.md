---
title: Raspberry Pi controller
description: What the Raspberry Pi locker client does, how mature it is, and the path through these pages.
sidebar:
  order: 1
  label: Overview
---

A Raspberry Pi at the cabinet runs the locker client in Docker. It takes commands from the
backend over MQTT and drives one RS485 lock panel through a USB-to-RS485 adapter. To compare it
with the ESP32, see [Choose your controller](/dokumentation/esp32/).

:::caution[The RS485 lock panel is not validated on hardware yet]
The client drives only the RS485 lock panel. The earlier, validated build used a Waveshare relay
board, which the client no longer supports
([ADR-0089](https://github.com/Open-Locker/Open-Locker/blob/main/docs/adr/0089-rs485-lock-board-behind-a-protocol-neutral-bus-port.md)).
The checks on real hardware for the panel, such as unlock timing, wiring, protection and a soak
test, are still open. Supervise a new build until they pass.
:::

## What the client does

1. It enrolls once with a one-time token from the admin panel and stores its own MQTT login.
2. It receives the compartment mapping from the backend and stores it.
3. On an open command, it sends one unlock to the panel. It never sends an unlock again on its own.
4. It reads the doors and reports their state, and it sends a heartbeat.

The client speaks the same
[MQTT contract](https://github.com/Open-Locker/Open-Locker/tree/main/docs/asyncapi) as the ESP32
firmware. A bank is driven by one controller, never by both.

## Image versions

| Image tag | Lock hardware | Use it? |
| --- | --- | --- |
| `client-v1.0.0-beta.1` | Waveshare relay board only | Only for an existing Waveshare cabinet |
| `client-v1.0.0-beta.2` | RS485 lock panel | Yes, for a beta or production bank |
| `latest` | RS485 lock panel | For testing. It follows `main` |
| `sha-<commit>` | The state of that `main` commit | Only to test one commit. A release build can publish it again |

## The path through these pages

1. [Parts](/dokumentation/raspberry-pi/parts/): what to get.
2. [Wiring](/dokumentation/raspberry-pi/wiring/): connect the Pi, the adapter, the panel and the locks.
3. [Install the client](/dokumentation/raspberry-pi/install/): operating system, Docker and the client files.
4. [Commission](/dokumentation/raspberry-pi/commissioning/): enroll the client with the backend.
5. [Verify end to end](/dokumentation/raspberry-pi/verify/): open a compartment from the admin panel and the app.

Once the client runs, see [Maintain and update](/dokumentation/raspberry-pi/maintenance/),
[Troubleshooting](/dokumentation/raspberry-pi/troubleshooting/) and the
[Reference](/dokumentation/raspberry-pi/reference/). To work on the client code, start at
[Getting started](/dokumentation/getting-started/#locker-client).
