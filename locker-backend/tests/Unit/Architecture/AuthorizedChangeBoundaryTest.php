<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\LockerProvisioningService;
use App\Services\UserAdministrationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A change that needs a right goes through AuthorizedChange, which checks the
 * right under a lock.
 *
 * The test reads the source of each method in the four services below. A method
 * that saves must also call AuthorizedChange. Limits: the test does not see a
 * save outside that call in the same method (createMember() has one for the
 * first admin, without an actor), a save through a method that SAVES does not
 * name, a wrong rule, or a change in another class.
 */
class AuthorizedChangeBoundaryTest extends TestCase
{
    private const SAVES = '/(?:->|::)(?:persist|persistInTransaction|save|update|delete|grantAdmin|makeAdmin)\(|->memberships->(?:addMember|changeRole|removeMember)\(|->authService->updateProfile\(/';

    private const ENTRY_POINT = '$this->authorizedChange->run(';

    /**
     * Methods that save without the entry point, with the reason.
     */
    private const ALLOWED = [
        UserAdministrationService::class => [
            'grantAdmin' => 'Bootstrapping (first admin, seeding) has no actor.',
            'revokeDeprecatedManagerRole' => 'Private; runs inside an authorized change.',
        ],
        CompartmentAccessService::class => [
            'requestOpen' => 'Records the request and the refusal. The open path decides (ADR-0060).',
        ],
        GroupAccessService::class => [],
        LockerProvisioningService::class => [
            'acceptRegistration' => 'A device with a token, no user.',
        ],
    ];

    /**
     * @return iterable<string, array{0: class-string}>
     */
    public static function services(): iterable
    {
        foreach (array_keys(self::ALLOWED) as $service) {
            yield class_basename($service) => [$service];
        }
    }

    /**
     * @param  class-string  $service
     */
    #[DataProvider('services')]
    public function test_a_method_that_saves_uses_the_shared_entry_point(string $service): void
    {
        $class = new ReflectionClass($service);
        $lines = file((string) $class->getFileName()) ?: [];
        $around = [];

        foreach ($class->getMethods() as $method) {
            $start = (int) $method->getStartLine() - 1;
            $source = implode('', array_slice($lines, $start, (int) $method->getEndLine() - $start));

            if (preg_match(self::SAVES, $source) === 1 && ! str_contains($source, self::ENTRY_POINT)) {
                $around[] = $method->getName();
            }
        }

        $this->assertEqualsCanonicalizing(
            array_keys(self::ALLOWED[$service]),
            $around,
            'Save a change that needs a right through AuthorizedChange::run(). It locks the users and checks the right again.',
        );
    }
}
