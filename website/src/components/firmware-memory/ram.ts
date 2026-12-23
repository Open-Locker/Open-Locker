import type { MemoryNode } from './model';

// Production build 12a46684, ESP-IDF 6.1: esp_idf_size --format json2 and nm -S.
// Physical ranges: ESP-IDF components/heap/port/esp32s3/memory_layout.c.
// Runtime entries are configured budgets, not a live heap sample. RTC and PSRAM are extra.
const item = (id: string, label: string, bytes: number, kind: MemoryNode['kind'], note: string): MemoryNode =>
	({ id, label, bytes, kind, note });
const group = (id: string, label: string, note: string, children: MemoryNode[]): MemoryNode =>
	({ id, label, note, kind: 'group', bytes: children.reduce((sum, child) => sum + child.bytes, 0), children });

export function ramTree(): MemoryNode {
	const statics = group('ram-statics', 'Static data', 'ELF: .bss + .data + .noinit, including ESP-IDF globals.', [
		item('ram-journal', 'Journal index', 24152, 'payload', 'ELF symbol: journal. 512 transactions and 736 message IDs.'),
		item('ram-commands', 'Command pool', 21760, 'payload', 'ELF symbol: commands; 32 × 680-byte command slots.'),
		item('ram-app', 'Application state', 14184, 'payload', 'ELF symbol: app; includes 64 compartment trackers.'),
		item('ram-assembler', 'MQTT receive', 8208, 'payload', 'ELF symbol: assembler.'),
		item('ram-encoders', 'JSON output buffers', 9216, 'payload', 'Two 4,608-byte encoded buffers linked in this production build.'),
		item('ram-other-statics', 'Other globals', 48860, 'payload', 'Remaining ELF static data.'),
	]);
	const runtime = group('ram-runtime', 'Known runtime budgets', 'Normal MQTT mode; excludes allocator overhead, task control blocks, small queues and variable library allocations.', [
		item('ram-owner-stack', 'Owner stack', 12288, 'payload', 'Allocated stack capacity; high-water usage unmeasured.'),
		item('ram-mqtt-stack', 'MQTT stack', 8192, 'payload', 'Configured stack capacity.'),
		item('ram-console-stack', 'Console stack', 8192, 'payload', 'Console task runs even with bench commands disabled.'),
		item('ram-tracing-stack', 'Trace export stack', 8192, 'payload', 'Only on a unit with a collector.'),
		item('ram-button-stack', 'Button stack', 3072, 'payload', 'Configured reset-button stack capacity.'),
		item('ram-mqtt-buffers', 'MQTT I/O buffers', 4096, 'payload', '2 KiB input + 2 KiB output; excludes outbox and TLS.'),
	]);
	const code = item('ram-code', 'RAM code + vectors', 91648, 'image', 'ELF: 90,371 bytes .text + 1,028 bytes .vectors + 249 bytes of alignment. 16 KiB are in instruction-only RAM.');
	const caches = item('ram-cache', 'Flash and PSRAM caches', 49152, 'reserved', '16 KiB instruction cache + 32 KiB data cache.');
	statics.kind = runtime.kind = 'payload';
	return group('ram', 'RAM', '512 KiB SRAM + 16 KiB RTC. Allocation model; live heap unmeasured. PSRAM is not included.', [
		statics, runtime, code, caches,
		item('ram-unmeasured', 'Other / unmeasured', 512 * 1024 - statics.bytes - runtime.bytes - code.bytes - caches.bytes, 'dynamic', 'Wi-Fi, TLS, outbox, drivers, OS/ROM, overhead and remaining space. Not free heap.'),
		group('ram-rtc', 'RTC RAM', '16 KiB additional RTC memory.', [
			item('ram-rtc-static', 'RTC static data', 60, 'payload', 'ELF: 36 bytes retained + 24 bytes reserved state.'),
			item('ram-rtc-other', 'RTC remainder', 16324, 'dynamic', 'Usage beyond linked data unmeasured.'),
		]),
	]);
}
