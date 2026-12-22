#!/usr/bin/env python3
"""A simulated SY-800R lock panel for a unit that has no real one.

    python scripts/panel_sim.py                      # finds the board's native USB port
    python scripts/panel_sim.py --port /dev/ttyACM0  # or any serial port, for example a USB-to-RS485 adapter
    python scripts/panel_sim.py --auto-close 5       # every opened door closes again after 5 s

The unit runs the bench build with the panel bridge (sdkconfig.simpanel), which
sends the bytes of its RS485 line to this tool. With a USB-to-RS485 adapter the
tool answers any unit, with any build.

Type `help` for what you can do to the doors and to the panel. `hwtest.py run
--simulated-panel` uses the same panel without this command line.

The frames and the reply times are those of ADR-0071. This proves the firmware's
logic, not the electrical side: that needs a real panel.
"""

import argparse
import functools
import sys
import threading
import time

NATIVE_USB = (0x303A, 0x1001)  # the USB port in the ESP32-S3 itself

UNLOCK, QUERY, EVENT = 0x8A, 0x80, 0x82
UNLOCK_COMMAND, QUERY_COMMAND = 0x11, 0x33
REQUEST_SIZE = 5
STATUS_BYTES = 3  # as the bench panel answers, although it has 8 channels
# Door-closing feedback: a set bit and 0x11 mean closed, 0x00 means open.
CLOSED, OPENED = 0x11, 0x00
UNLOCK_DELAY_S = 0.26
QUERY_DELAY_S = 0.02
FAULTS = ("silent", "corrupt", "echo")


def frame(*body):
    """The bytes and their XOR checksum."""
    return bytes([*body, functools.reduce(lambda a, b: a ^ b, body, 0)])


class Panel:
    """The panel's logic, with no serial port and no clock: bytes in, (delay, bytes) out."""

    def __init__(self, board=1, channels=8, log=lambda text: None):
        self.board, self.channels, self.log = board, channels, log
        self.closed = dict.fromkeys(range(1, channels + 1), True)
        self.jammed = set()
        self.powered = True
        self.fault = None  # one of FAULTS, for the next request only
        self.releases = dict.fromkeys(range(1, channels + 1), 0)
        self.open_all_requests = 0
        self.unlock_delay_s, self.query_delay_s = UNLOCK_DELAY_S, QUERY_DELAY_S
        self._pending = b""

    def receive(self, data):
        """Feeds bytes from the line. Returns the replies as a list of (delay in s, bytes)."""
        if not self.powered:
            self._pending = b""
            return []
        self._pending += data
        replies = []
        while len(self._pending) >= REQUEST_SIZE:
            request = self._pending[:REQUEST_SIZE]
            if request[0] in (UNLOCK, QUERY) and request == frame(*request[:-1]):
                self._pending = self._pending[REQUEST_SIZE:]
                replies += self._answer(request)
            else:
                self._pending = self._pending[1:]
        return replies

    def _answer(self, request):
        header, board, channel, command, _ = request
        if board != self.board:
            return []
        if (header, command) == (UNLOCK, UNLOCK_COMMAND):
            reply = self._unlock(channel)
            delay = self.unlock_delay_s
        elif (header, command) == (QUERY, QUERY_COMMAND):
            reply = self._status()
            delay = self.query_delay_s
        else:
            return []
        fault, self.fault = self.fault, None
        if fault:
            self.log(f"fault: {fault}")
        if fault == "silent":
            return []
        if fault == "corrupt":
            reply = reply[:-1] + bytes([reply[-1] ^ 0xFF])
        if fault == "echo":
            reply = request
        return [(delay, reply)] if reply else []

    def _unlock(self, channel):
        if channel == 0:
            # The firmware must never send this (codec.c). It opens every lock.
            self.open_all_requests += 1
            self.log("OPEN-ALL REQUEST RECEIVED: this is a firmware error")
            for each in self.closed:
                self._release(each)
            return b""
        if channel not in self.closed:
            return b""
        was_closed = self.closed[channel]
        if channel in self.jammed:
            self.log(f"channel {channel}: unlock, but the door is jammed")
            return frame(UNLOCK, self.board, channel, CLOSED)
        self._release(channel)
        reply = frame(UNLOCK, self.board, channel, OPENED)
        # The door event follows the reply with no gap, as captured on the bench.
        return reply + (frame(EVENT, self.board, channel, OPENED) if was_closed else b"")

    def _release(self, channel):
        self.releases[channel] += 1
        self.closed[channel] = False
        self.log(f"channel {channel}: lock released (number {self.releases[channel]})")

    def _status(self):
        bits = sum(1 << (channel - 1) for channel, closed in self.closed.items() if closed)
        return frame(QUERY, self.board, *bits.to_bytes(STATUS_BYTES, "big"), QUERY_COMMAND)

    def move_door(self, channel, closed):
        """A person opens or closes a door. Returns the bytes the panel sends by itself."""
        if channel not in self.closed:
            raise ValueError(f"channels are 1 to {self.channels}")
        if self.closed[channel] == closed:
            return b""
        self.closed[channel] = closed
        self.log(f"channel {channel}: door {'closed' if closed else 'opened'} by hand")
        return frame(EVENT, self.board, channel, CLOSED if closed else OPENED) if self.powered else b""

    def set_power(self, on):
        self.powered = on
        self.log(f"panel power {'on' if on else 'off'}")


def native_usb_port():
    """The native USB port of an attached ESP32-S3, or None."""
    from serial.tools import list_ports  # pyserial

    return next((p.device for p in list_ports.comports() if (p.vid, p.pid) == NATIVE_USB), None)


class PanelThread(threading.Thread):
    """Runs a Panel on a serial port. The port may go away when the unit restarts."""

    def __init__(self, panel, port=None, auto_close_s=None):
        super().__init__(daemon=True)
        self.panel, self.port, self.auto_close_s = panel, port, auto_close_s
        self.lock = threading.Lock()
        self.connected = threading.Event()
        self._stopped = threading.Event()
        self._serial = None
        self._opened_at = {}

    def _open(self):
        import serial

        link = serial.Serial()
        link.port = self.port or native_usb_port()
        if link.port is None:
            return None
        link.baudrate, link.timeout = 9600, 0.005
        # On the native USB port these two lines restart the chip.
        link.dtr = link.rts = False
        link.open()
        return link

    def run(self):
        while not self._stopped.is_set():
            try:
                self._serial = self._open()
                if self._serial is not None:
                    self.connected.set()
                    self._serve()
            except OSError:  # serial.SerialException is one: the unit restarted
                pass
            self.connected.clear()
            if self._serial is not None:
                self._serial.close()
                self._serial = None
            self._stopped.wait(0.3)

    def _serve(self):
        while not self._stopped.is_set():
            data = self._serial.read(64)
            with self.lock:
                replies = self.panel.receive(data) if data else []
            for delay, reply in replies:
                time.sleep(delay)
                # Power that went off during the delay takes the reply with it.
                if self.panel.powered:
                    self._serial.write(reply)
            self._close_doors()

    def _close_doors(self):
        if self.auto_close_s is None:
            return
        now = time.monotonic()
        for channel, closed in list(self.panel.closed.items()):
            if closed:
                self._opened_at.pop(channel, None)
            elif now - self._opened_at.setdefault(channel, now) >= self.auto_close_s:
                self.move_door(channel, True)

    def move_door(self, channel, closed):
        with self.lock:
            event = self.panel.move_door(channel, closed)
        if event and self._serial is not None:
            try:
                self._serial.write(event)
            except OSError:
                pass  # the unit is restarting; it reads the state with its next query

    def stop(self):
        self._stopped.set()
        self.join(2)


HELP = """\
  close N, open N     a person closes or opens the door of channel N
  jam N, free N       channel N refuses an unlock, or works again
  power on|off        the supply of the panel
  fault silent|corrupt|echo   the next request gets no reply, a bad one, or itself
  delay MS            the reply time of an unlock
  status              doors, jams and released locks
  quit"""


def execute(line, panel, thread):
    """Runs one typed command and returns the text to show."""
    word, *rest = line.split() or [""]
    try:
        if word in ("close", "open"):
            thread.move_door(int(rest[0]), word == "close")
        elif word in ("jam", "free"):
            channel = int(rest[0])
            if channel not in panel.closed:
                raise ValueError(f"channels are 1 to {panel.channels}")
            (panel.jammed.add if word == "jam" else panel.jammed.discard)(channel)
            return f"channel {channel} {'jammed' if word == 'jam' else 'free'}"
        elif word == "power" and rest[0] in ("on", "off"):
            panel.set_power(rest[0] == "on")
        elif word == "fault" and rest[0] in FAULTS:
            panel.fault = rest[0]
            return f"the next request gets: {rest[0]}"
        elif word == "delay":
            panel.unlock_delay_s = int(rest[0]) / 1000
        elif word == "status":
            doors = " ".join(f"{c}:{'closed' if closed else 'OPEN'}{' (jammed)' if c in panel.jammed else ''}"
                             for c, closed in panel.closed.items())
            unit = "connected" if thread.connected.is_set() else "not connected"
            return f"unit {unit}, power {'on' if panel.powered else 'off'}\n{doors}\nreleases {panel.releases}"
        elif word:
            return HELP
    except (IndexError, ValueError) as error:
        return f"{error}\n{HELP}"
    return ""


def main(argv):
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--port", help="default: the native USB port of the attached ESP32-S3")
    parser.add_argument("--board", type=int, default=1, help="the panel's address, 1 to 31")
    parser.add_argument("--channels", type=int, default=8)
    parser.add_argument("--auto-close", type=float, metavar="SECONDS", help="close every opened door after this time")
    args = parser.parse_args(argv)

    panel = Panel(args.board, args.channels, log=lambda text: print(f"{time.strftime('%H:%M:%S')} {text}", flush=True))
    thread = PanelThread(panel, args.port, args.auto_close)
    thread.start()
    print(f"Simulated panel, board {args.board}, {args.channels} channels. Type `help`.", flush=True)
    try:
        for line in sys.stdin:
            if line.strip() == "quit":
                return 0
            text = execute(line, panel, thread)
            if text:
                print(text, flush=True)
        # Without a terminal (stdin closed) the panel runs until it is stopped.
        while True:
            time.sleep(1)
    except KeyboardInterrupt:
        return 0
    finally:
        thread.stop()


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
