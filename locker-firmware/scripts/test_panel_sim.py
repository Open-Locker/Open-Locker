"""Tests for the simulated panel, scripts/panel_sim.py, against the frames of ADR-0071."""

import unittest
from unittest import mock

from panel_sim import Panel, execute, frame

UNLOCK_1 = bytes.fromhex("8A 01 01 11 9B")
QUERY_1 = bytes.fromhex("80 01 00 33 B2")


def sent(replies):
    return b"".join(reply for _, reply in replies)


class PanelTest(unittest.TestCase):
    def test_S8_H01_the_replies_are_the_frames_captured_from_the_real_panel(self):
        panel = Panel()
        # Latch closed: the reply and the door event come in one burst.
        self.assertEqual(sent(panel.receive(UNLOCK_1)), bytes.fromhex("8A 01 01 00 8A 82 01 01 00 82"))
        # Latch already open: the reply alone.
        self.assertEqual(sent(panel.receive(UNLOCK_1)), bytes.fromhex("8A 01 01 00 8A"))
        self.assertEqual(panel.move_door(1, True), bytes.fromhex("82 01 01 11 93"))
        # Every door open reads as zero in all three status bytes.
        for channel in panel.closed:
            panel.closed[channel] = False
        self.assertEqual(sent(panel.receive(QUERY_1)), bytes.fromhex("80 01 00 00 00 33 B2"))

    def test_S8_H02_a_jammed_door_answers_failed_and_stays_closed(self):
        panel = Panel()
        panel.jammed.add(1)
        self.assertEqual(sent(panel.receive(UNLOCK_1)), frame(0x8A, 1, 1, 0x11))
        self.assertTrue(panel.closed[1])
        self.assertEqual(panel.releases[1], 0)

    def test_S8_H03_a_panel_without_power_and_another_board_stay_silent(self):
        panel = Panel()
        panel.set_power(False)
        self.assertEqual(panel.receive(UNLOCK_1), [])
        panel.set_power(True)
        self.assertEqual(panel.receive(frame(0x80, 2, 0, 0x33)), [])
        self.assertEqual(sum(panel.releases.values()), 0)

    def test_S8_H04_an_open_all_request_is_counted_as_a_firmware_error(self):
        messages = []
        panel = Panel(log=messages.append)
        panel.receive(frame(0x8A, 1, 0, 0x11))
        self.assertEqual(panel.open_all_requests, 1)
        self.assertIn("firmware error", messages[0])

    def test_a_request_is_found_in_pieces_and_behind_noise(self):
        panel = Panel()
        self.assertEqual(panel.receive(b"\x00\x8a" + QUERY_1[:2]), [])
        self.assertEqual(len(panel.receive(QUERY_1[2:])), 1)

    def test_a_fault_hits_the_next_request_only(self):
        panel = Panel()
        panel.fault = "silent"
        self.assertEqual(panel.receive(QUERY_1), [])
        panel.fault = "echo"
        self.assertEqual(sent(panel.receive(QUERY_1)), QUERY_1)
        good = sent(panel.receive(QUERY_1))
        panel.fault = "corrupt"
        self.assertNotEqual(sent(panel.receive(QUERY_1)), good)
        self.assertEqual(sent(panel.receive(QUERY_1)), good)

    def test_commands_change_the_panel_and_a_bad_one_shows_the_help(self):
        panel, thread = Panel(), mock.Mock()
        execute("jam 3", panel, thread)
        execute("power off", panel, thread)
        execute("delay 900", panel, thread)
        execute("close 2", panel, thread)
        self.assertEqual((panel.jammed, panel.powered, panel.unlock_delay_s), ({3}, False, 0.9))
        thread.move_door.assert_called_once_with(2, True)
        self.assertIn("3:closed (jammed)", execute("status", panel, thread))
        for line in ("jam", "jam 99", "power maybe", "nonsense"):
            self.assertIn("fault silent", execute(line, panel, thread))


if __name__ == "__main__":
    unittest.main()
