---
title: Verify end to end
description: Confirm the commissioned locker bank works from the admin panel and the app.
sidebar:
  order: 6
---

These four checks show that a commissioned Pi works through the real backend: it reports in,
opens a compartment, follows the door and recovers from an outage. Run them for every new bank.
If one fails, see [Troubleshooting](/dokumentation/raspberry-pi/troubleshooting/).

## The bank shows as connected

Open **Locker banks** in the admin panel. The row of your bank should show:

| Column | Expected |
| --- | --- |
| **Status** | online |
| **Hardware** | reachable. If it says unreachable, the client is online but cannot reach the panel |

## Open a compartment

:::caution[This releases a lock]
Stay at the cabinet and keep the door clear.
:::

1. Edit the bank, and in its compartments choose **Open** on each compartment in turn. The lock
   of that compartment, and no other, should release once.
2. Open one compartment from the mobile app with a user who has access to it. The lock should
   release once more.

## Door events reach the app

1. Open and close a door by hand.
2. Watch the admin panel and the app. Both should follow the door.

If the state is always the opposite of the door, the **Lock feedback polarity** of the bank is
wrong. Change it and choose **Send config to client**.

Now open a compartment from the panel and hold the door shut. The client reports the door as
jammed as soon as the panel answers the unlock.

## Power and network loss

1. Unplug the Pi. The bank should show offline once **Heartbeat timeout (seconds)** has passed.
   The default is 30 seconds.
2. Plug it back in. Docker starts the client again, and the bank should show online without
   help. The client sends no unlock at start-up.
3. Disconnect the Pi's network for a minute, then reconnect it. The client should reconnect by
   itself.

## Next

[Maintain and update](/dokumentation/raspberry-pi/maintenance/).
