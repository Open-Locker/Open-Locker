---
title: Troubleshooting
description: Symptoms, causes and fixes for the Raspberry Pi locker client.
sidebar:
  order: 8
---

Find what you see in the tables below. Quoted text is the exact message from the client log. To
read the log, run this in the `locker-client` folder:

```bash
docker compose logs -f locker-client
```

To see whether the container keeps restarting, run `docker compose ps`.

## Enrollment

| What you see | Cause | Fix |
| --- | --- | --- |
| `PROVISIONING_TOKEN is required for first-time provisioning` | The client has no login yet, and `.env` has no token | Set `PROVISIONING_TOKEN`, then `docker compose up -d` |
| `Invalid or expired provisioning token.` | The token was used, was replaced, or is older than 24 hours | Choose **Restart provisioning**, put the new token in `.env`, and start the client again |
| `Provisioning timed out` | The broker connection worked, but the backend did not answer within 30 seconds | Check `MQTT_BROKER_URL`, the bootstrap user and password, and that the Pi reaches the broker |
| `Missing MQTT_DEFAULT_USERNAME or MQTT_DEFAULT_PASSWORD environment variables` | The bootstrap login is not in `.env` | Set both, from the backend's `MQTT_PROVISIONING_USERNAME` and `MQTT_PROVISIONING_PASSWORD` |
| The log shows a certificate error | The broker's certificate is not from a public CA, or its name does not match the URL | Use a certificate from a public CA. Verification cannot be turned off |

## Lock panel

| What you see | Cause | Fix |
| --- | --- | --- |
| **Hardware** shows unreachable, and the log shows `Board read failed, reporting its doors as unknown until it recovers` | Panel without power, wrong wiring, or a **Slave ID** that is not the panel's DIP address | Check the panel supply, A to A and B to B, and the DIP address |
| `Serial reconnect gave up after final attempt` | The adapter failed 5 times, 5 seconds apart. The client waits 60 seconds, then tries again | Check that the adapter is plugged in. After you plug it back in, run `docker compose up -d --force-recreate locker-client`. A restart keeps the old device. If the adapter has a new name under `/dev`, first update `devices` in `docker-compose.yml` |
| A command fails with `RUNTIME_CONFIG_NOT_APPLIED` | The backend has not sent the mapping yet | Choose **Send config to client** on the bank |
| A command fails with `HARDWARE_ERROR` | The serial port could not open, so the unlock was not sent. Or the panel's reply to the unlock was lost, and the lock may have moved | Look at the lock, then check the adapter and the wiring. The client never sends that unlock again on its own |
| Every door state is the opposite of the real door | Wrong **Lock feedback polarity** | Change it and choose **Send config to client** |
| The wrong door opens | **Address** or **Slave ID** of the compartment is wrong. **Address** is the channel minus 1 | Correct the compartment and choose **Send config to client** |

## Start-up

| What you see | Cause | Fix |
| --- | --- | --- |
| `serial.port is required` | `config/locker-config.yml` has no `serial.port` | Copy the file again from `locker-config.yml.example` |
| `` locker-config.yml: `modbus:` is deprecated, rename it to `serial:` `` | A file from an older version | Rename the block. The client still works meanwhile |
| `... is corrupt or incomplete: /data/...` | A file in `data/` is damaged. The client does not replace it | Stop the client and restore the file from your [backup](/dokumentation/raspberry-pi/maintenance/#back-up-the-client). Do not delete it as a quick fix |
| `docker compose ps` shows the client restarting with exit code 75 | Another client uses the same `data/` folder | Stop the other client. Never run two clients on one `data/` folder |
| `docker compose ps` shows exit code 1 | A fatal error. The log entry `Fatal startup error` carries the cause | Find the cause on this page |

## Get help

Open an [issue on GitHub](https://github.com/Open-Locker/Open-Locker/issues) with the image tag,
the log lines around the error, and what you did. Remove tokens and passwords from the log first.
