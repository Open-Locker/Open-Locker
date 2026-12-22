<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Group;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Group>
 */
class GroupFactory extends Factory
{
    protected $model = Group::class;

    public function definition(): array
    {
        return [
            // Like the #489 migration, a group belongs to the default
            // organization unless the caller gives another one.
            'organization_id' => fn (): mixed => Organization::query()->where('slug', Organization::DEFAULT_SLUG)->value('id'),
            'name' => fake()->unique()->words(2, true),
            'description' => null,
        ];
    }
}
