<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\AuditLogResource;
use App\Filament\Resources\AuditLogResource\Pages\ListAuditLog;
use App\Models\AuditEvent;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\User;
use App\StorableEvents\LockerProvisioningReplyFailed;
use App\Support\Audit\AuditCategory;
use App\Support\Audit\AuditEventPresenter;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\MakesManagers;
use Tests\TestCase;

class AuditLogResourceTest extends TestCase
{
    use MakesManagers;
    use RefreshDatabase;

    public function test_table_configuration_builds(): void
    {
        $livewire = $this->createMock(HasTable::class);

        $this->assertInstanceOf(Table::class, AuditLogResource::table(Table::make($livewire)));
    }

    public function test_whitelist_includes_admin_events_and_excludes_telemetry(): void
    {
        $classes = app(AuditEventPresenter::class)->auditableEventClasses();

        $this->assertContains('App\\StorableEvents\\CompartmentAccessGranted', $classes);
        $this->assertContains('App\\StorableEvents\\GroupArchived', $classes);
        $this->assertContains('App\\StorableEvents\\UserRoleGranted', $classes);

        // High-volume telemetry / internal events must not appear in the audit log.
        $this->assertNotContains('App\\StorableEvents\\HeartbeatReceived', $classes);
        $this->assertNotContains('App\\StorableEvents\\DeviceEventReceived', $classes);
        $this->assertNotContains('App\\StorableEvents\\CommandResponseReceived', $classes);
        $this->assertNotContains('App\\StorableEvents\\CompartmentDoorStateChanged', $classes);
    }

    public function test_presenter_renders_human_readable_description(): void
    {
        $event = new AuditEvent([
            'event_class' => 'App\\StorableEvents\\UserRoleGranted',
            'event_properties' => [
                'userId' => 42,
                'role' => 'manager',
                'actorUserId' => null,
            ],
        ]);

        $presenter = app(AuditEventPresenter::class);

        $description = $presenter->describe($event);

        $this->assertStringContainsString('manager', $description);
        // No actor id => attributed to the system.
        $this->assertNull($presenter->actorName($event));
        $this->assertSame(__('Role granted'), $presenter->label($event->event_class));
    }

    public function test_a_failed_provisioning_reply_is_shown_without_its_raw_reason(): void
    {
        // "Locker provisioned" is recorded before the credentials are sent, so
        // without this entry the log reads as a success for a device that never
        // received its login.
        $bank = LockerBank::factory()->create(['name' => 'Lobby Bank']);
        $event = new AuditEvent([
            'event_class' => LockerProvisioningReplyFailed::class,
            'event_properties' => [
                'lockerBankUuid' => (string) $bank->id,
                'replyToTopic' => 'locker/register/reply',
                'reason' => 'broker unreachable',
            ],
        ]);

        $presenter = app(AuditEventPresenter::class);

        $this->assertContains(LockerProvisioningReplyFailed::class, $presenter->auditableEventClasses());
        $description = $presenter->describe($event);

        $this->assertStringContainsString('Lobby Bank', $description);
        // The raw exception message can carry SQL bindings such as the MQTT
        // credential hash, so it must never reach the audit log.
        $this->assertStringNotContainsString('broker unreachable', $description);
    }

    public function test_presenter_renders_archived_group_with_actor(): void
    {
        $actor = User::factory()->create();
        $group = Group::factory()->create(['name' => 'Logistics']);
        $event = new AuditEvent([
            'event_class' => 'App\\StorableEvents\\GroupArchived',
            'event_properties' => [
                'groupUuid' => (string) $group->id,
                'actorUserId' => $actor->id,
                'archivedAt' => now()->toIso8601String(),
            ],
        ]);

        $presenter = app(AuditEventPresenter::class);

        $this->assertSame(__('Group archived'), $presenter->label($event->event_class));
        $this->assertStringContainsString('Logistics', $presenter->describe($event));
        $this->assertSame($actor->fullName(), $presenter->actorName($event));
    }

    public function test_admin_can_access_audit_log(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        $this->actingAs($admin);

        $this->assertTrue(AuditLogResource::canAccess());

        $this->get(route('filament.admin.resources.audit-logs.index'))
            ->assertOk();
    }

    public function test_actor_filter_limits_results_to_the_selected_user(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();
        $other = User::factory()->create();

        $byAdmin = $this->recordAuditEvent($admin->id);
        $byOther = $this->recordAuditEvent($other->id);

        $this->actingAs($admin);

        Livewire::test(ListAuditLog::class)
            ->filterTable('actor', $admin->id)
            ->assertCanSeeTableRecords([$byAdmin])
            ->assertCanNotSeeTableRecords([$byOther]);
    }

    private function recordAuditEvent(int $actorUserId): AuditEvent
    {
        return $this->recordEvent('App\\StorableEvents\\GroupCreated', [
            'groupUuid' => (string) Str::uuid(),
            'name' => 'Test group',
            'description' => null,
            'actorUserId' => $actorUserId,
            'createdAt' => now()->toIso8601String(),
        ]);
    }

    /**
     * #491: the central log is not split by organization, so a manager does
     * not see it, also with one organization.
     */
    public function test_a_manager_cannot_open_the_audit_log(): void
    {
        $this->actingAs($this->makeManager());

        $this->assertFalse(AuditLogResource::canAccess());
        $this->get(route('filament.admin.resources.audit-logs.index'))->assertForbidden();
        Livewire::test(ListAuditLog::class)->assertForbidden();
    }

    public function test_admin_sees_device_events(): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();

        $deviceEvent = $this->recordDeviceEvent();

        $this->actingAs($admin);

        $this->assertContains(AuditCategory::Devices, AuditLogResource::visibleCategories());

        Livewire::test(ListAuditLog::class)
            ->assertCanSeeTableRecords([$deviceEvent]);
    }

    public function test_non_admin_cannot_access_audit_log(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $this->assertFalse(AuditLogResource::canAccess());

        $this->get(route('filament.admin.resources.audit-logs.index'))
            ->assertForbidden();
    }

    private function recordDeviceEvent(): AuditEvent
    {
        return $this->recordEvent(LockerProvisioningReplyFailed::class, [
            'lockerBankUuid' => (string) Str::uuid(),
            'replyToTopic' => 'locker/register/reply',
            'reason' => 'broker unreachable',
        ]);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function recordEvent(string $eventClass, array $properties): AuditEvent
    {
        return AuditEvent::create([
            'aggregate_uuid' => (string) Str::uuid(),
            'aggregate_version' => 1,
            'event_version' => 1,
            'event_class' => $eventClass,
            'event_properties' => $properties,
            'meta_data' => [],
            'created_at' => now(),
        ]);
    }
}
