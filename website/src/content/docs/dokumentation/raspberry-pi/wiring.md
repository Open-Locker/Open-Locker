---
title: Wiring
description: Connect the Raspberry Pi, the USB-to-RS485 adapter, the lock panel and the locks.
sidebar:
  order: 3
---

When you finish this page, the Pi reaches the lock panel over RS485 and gets its power from the
cabinet supply. There are no photos of this build yet, so compare terminal names with the
documentation of your own boards.

## Wiring diagram

```mermaid
flowchart LR
    pi[Raspberry Pi] -- USB --> adapter[USB-to-RS485 adapter]
    adapter -- "A to A, B to B, GND to GND" --> panel[RS485 lock panel<br/>DIP address, for example 1]
    psu[12 V supply] -- "12 V" --> panel
    psu -- "12 V" --> dcdc[12 V to 5 V converter]
    dcdc -- "5 V" --> pi
    panel -- "one channel per compartment" --> lock[Lock with door feedback]
```

## Adapter to lock panel

1. Plug the adapter into a USB port of the Pi.
2. Connect A of the adapter to A of the panel, and B to B.
3. If both have a GND terminal, connect them.
4. Set the panel's DIP switches to an address from 1 to 31, and write it down. You enter it in the
   admin panel as **Slave ID**. How the switches map to an address is in the seller's
   documentation for the panel.

The panel fixes the serial settings at 9600 baud, 8N1, and the client uses them. You set nothing
on the adapter. Termination and biasing of the bus have not been tested yet.

## Locks

Connect one lock to each channel you use. Note which channel goes to which compartment: channel 1
is **Address** `0` in the admin panel, channel 2 is `1`, and so on.

## Power

- **Panel and locks:** connect the panel to the 12 V supply. If you use another panel, check its
  voltage in the seller's documentation.
- **Raspberry Pi:** the DC-DC converter connects the Pi to the same 12 V supply. Never connect
  12 V directly to the Pi. A Pi 4 needs 5 V at 3 A; check the
  [power supply table](https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#power-supply)
  for your model. How the converter connects to the Pi is not documented for this build yet.
- **Flyback diodes:** the [hardware list](/dokumentation/hardware/#common-components)
  recommends a 1N4007 across each 12 V lock. Whether this panel needs them has not been tested.

## Before you power on

- [ ] The supply measures 12 V, and that is right for your panel and locks.
- [ ] The converter's output measures 5 V. Measure it before you connect the Pi.
- [ ] A goes to A and B to B.
- [ ] The panel's DIP address is written down.
- [ ] Nothing behind a door can be damaged if its lock releases.

## Next

[Install the client](/dokumentation/raspberry-pi/install/).
