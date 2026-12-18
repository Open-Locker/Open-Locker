<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Add each user to the default organization, as the backfill and
     * UserAdministrationService do for real users. Without a membership a
     * user gets no compartments (ADR-0067 decision 4).
     */
    public function configure(): static
    {
        return $this->afterCreating(function (User $user): void {
            $default = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->first();

            if ($default !== null) {
                app(OrganizationMembershipService::class)->addMember($default, $user);
            }
        });
    }

    /**
     * Create the user without any organization membership. This drops all
     * after-creating callbacks, so call it before other states that add one.
     */
    public function withoutOrganization(): static
    {
        return $this->newInstance(['afterCreating' => new Collection]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
