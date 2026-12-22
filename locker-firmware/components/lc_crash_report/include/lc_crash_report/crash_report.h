#pragma once

/*
 * Logs why the last run ended, when it did not end on purpose: a crash, a
 * watchdog or a supply that was too low. A build with core dumps also logs
 * where it crashed (ADR-0094). Call it after the log goes to the collector.
 */
void lc_crash_report_log(void);
