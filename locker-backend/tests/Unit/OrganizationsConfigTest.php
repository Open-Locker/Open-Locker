<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Loads the config file with a real environment value. A test that calls
 * config()->set() does not read the environment.
 */
class OrganizationsConfigTest extends TestCase
{
    private const NAME = 'MULTI_ORGANIZATION';

    /** @var array{server: mixed, env: mixed, putenv: string|false} */
    private array $original;

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = [
            'server' => $_SERVER[self::NAME] ?? null,
            'env' => $_ENV[self::NAME] ?? null,
            'putenv' => getenv(self::NAME),
        ];
        unset($_SERVER[self::NAME], $_ENV[self::NAME]);
        putenv(self::NAME);
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::NAME], $_ENV[self::NAME]);

        if ($this->original['server'] !== null) {
            $_SERVER[self::NAME] = $this->original['server'];
        }
        if ($this->original['env'] !== null) {
            $_ENV[self::NAME] = $this->original['env'];
        }
        putenv($this->original['putenv'] === false ? self::NAME : self::NAME.'='.$this->original['putenv']);

        parent::tearDown();
    }

    #[DataProvider('environmentValues')]
    public function test_the_environment_value_sets_multi_organization_mode(?string $value, bool $expected): void
    {
        if ($value !== null) {
            $_SERVER[self::NAME] = $value;
        }

        $config = require dirname(__DIR__, 2).'/config/organizations.php';

        $this->assertSame($expected, $config['multi_organization']);
    }

    /**
     * @return array<string, array{0: string|null, 1: bool}>
     */
    public static function environmentValues(): array
    {
        return [
            'off' => ['off', false],
            'no' => ['no', false],
            'false' => ['false', false],
            '0' => ['0', false],
            'empty' => ['', false],
            'unset' => [null, false],
            'true' => ['true', true],
            '1' => ['1', true],
            'on' => ['on', true],
            'yes' => ['yes', true],
            'an unknown word' => ['enabled', false],
        ];
    }
}
