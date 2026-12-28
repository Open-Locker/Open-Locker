<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\Auth\WebResetPasswordNotification;
use App\Notifications\Auth\WebVerifyEmailNotification;
use App\Services\AuthService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase, WithFaker;

    public function test_user_can_login()
    {
        $user = User::factory()->create([
            'password' => bcrypt('password123'),
        ]);

        $loginData = [
            'email' => $user->email,
            'password' => 'password123',
        ];

        $response = $this->postJson('/api/login', $loginData);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'token',
                'first_name',
                'last_name',
                'name',
            ])
            ->assertJsonPath('name', $user->fullName());

        $this->assertIsString($response->json('token'));
        $this->assertNotSame('', $response->json('token'));
        $this->assertIsString($response->json('name'));
    }

    public function test_login_returns_a_string_display_name_when_last_name_is_missing(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Ada',
            'last_name' => null,
            'password' => bcrypt('password123'),
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('name', 'Ada')
            ->assertJsonPath('first_name', 'Ada');

        $this->assertIsString($response->json('name'));
        $this->assertIsString($response->json('token'));
    }

    public function test_user_cannot_login_with_invalid_credentials()
    {
        $user = User::factory()->create([
            'password' => bcrypt('password123'),
        ]);

        $loginData = [
            'email' => $user->email,
            'password' => 'wrongpassword',
        ];

        $response = $this->postJson('/api/login', $loginData);

        $response->assertStatus(422);
    }

    public function test_user_can_logout()
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/logout');

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Logged out successfully',
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_user_can_get_their_info()
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson('/api/user');

        $response->assertStatus(200)
            ->assertJson([
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,

            ]);
    }

    public function test_unauthenticated_user_cannot_access_protected_routes()
    {
        $response = $this->getJson('/api/user');

        $response->assertStatus(401);
    }

    public function test_browser_request_to_protected_api_route_returns_unauthenticated_json(): void
    {
        $response = $this->get('/api/user');

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Unauthenticated',
            ]);
    }

    public function test_profile_update_requires_last_name(): void
    {
        $user = User::factory()->create([
            'last_name' => null,
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->putJson('/api/profile', [
            'first_name' => 'Updated',
            'email' => $user->email,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['last_name']);
    }

    public function test_login_validation_rules()
    {
        $response = $this->postJson('/api/login', [
            'email' => 'not-an-email',
            'password' => '',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_user_can_verify_email()
    {
        $user = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $response = $this->actingAs($user)->getJson($verificationUrl);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Email verified',
            ]);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_user_cannot_verify_email_with_invalid_signature()
    {
        $user = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $invalidVerificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->subMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $response = $this->actingAs($user)->getJson($invalidVerificationUrl);

        $response->assertStatus(403);
    }

    public function test_user_can_verify_email_from_public_web_link(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify.web',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $response = $this->get($verificationUrl);

        $response->assertOk()
            ->assertSee('E-Mail erfolgreich bestätigt')
            ->assertSee($user->email);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    /**
     * The link proves only the address that it was sent to. The new address
     * must not count as verified when it replaces the old one at that moment.
     */
    public function test_a_link_does_not_verify_an_address_that_replaces_the_old_one_at_that_moment(): void
    {
        Event::fake([Verified::class]);
        $user = User::factory()->unverified()->create();
        $link = fn (string $route): string => URL::temporarySignedRoute(
            $route,
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );
        $webLink = $link('verification.verify.web');
        $apiLink = $link('verification.verify');
        $isChanged = false;
        DB::listen(function (QueryExecuted $query) use ($user, &$isChanged): void {
            if (! $isChanged && str_starts_with($query->sql, 'select * from "users" where "users"."id" = ?')) {
                $isChanged = true;
                User::query()->whereKey($user->id)->update(['email' => 'new@example.com']);
            }
        });

        $this->get($webLink)->assertForbidden();
        // The signed-in user still has the old address.
        $this->actingAs($user)->getJson($apiLink)->assertForbidden();

        $this->assertTrue($isChanged);
        $this->assertSame('new@example.com', $user->fresh()?->email);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        Event::assertNotDispatched(Verified::class);
    }

    /**
     * The other order: the link verifies the old address after the request of
     * the change read the user.
     */
    public function test_a_changed_address_is_not_verified_when_the_old_one_was_verified_at_that_moment(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        app(AuthService::class)->markEmailAsVerified(User::query()->findOrFail($user->id));

        $changed = app(AuthService::class)->updateProfile($user, 'New', 'Name', 'new@example.com');

        $this->assertSame('new@example.com', $changed->email);
        $this->assertFalse($changed->hasVerifiedEmail());
        Notification::assertSentTo($user, WebVerifyEmailNotification::class);
    }

    /**
     * The tests above run on one connection, so they do not see the waiting.
     * Each of the two changes must lock the account before it saves, and keep
     * the lock in a transaction.
     */
    #[TestWith(['verification'])]
    #[TestWith(['profile change'])]
    public function test_a_verification_and_a_profile_change_lock_the_account_before_they_save(string $change): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $service = app(AuthService::class);
        $outside = DB::transactionLevel();
        $steps = [];
        DB::listen(function (QueryExecuted $query) use (&$steps, $outside): void {
            $step = match (true) {
                str_contains($query->sql, 'from "users"') && str_ends_with($query->sql, 'for no key update') => 'lock',
                str_starts_with($query->sql, 'update "users"') => 'save',
                default => null,
            };
            if ($step !== null) {
                $steps[] = DB::transactionLevel() > $outside ? $step : "$step outside a transaction";
            }
        });

        $change === 'verification'
            ? $service->markEmailAsVerified($user)
            : $service->updateProfile($user, 'New', 'Name', 'new@example.com');

        $this->assertSame(['lock', 'save'], $steps);
    }

    public function test_send_verification_email()
    {
        Notification::fake();

        $user = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $response = $this->actingAs($user)->postJson(Route('verification.send'));

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Email verification link sent',
            ]);

        Notification::assertSentTo(
            [$user],
            WebVerifyEmailNotification::class,
            function ($notification, $channels, $notifiable) {
                $mailMessage = $notification->toMail($notifiable);

                $this->assertStringStartsWith('http://open-locker.test/verify-email/', (string) $mailMessage->actionUrl);

                return true;
            }
        );
    }

    public function test_send_verification_email_already_verified()
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user);

        $response = $this->postJson('/api/email/verification-notification', [], [
            'Accept-Language' => 'de',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'E-Mail bereits bestätigt',
            ]);
    }

    public function test_user_can_request_password_reset_link()
    {
        Notification::fake();

        $user = User::factory()->create();

        $response = $this->postJson(Route('password.email'), [
            'email' => $user->email,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Password reset link sent',
            ]);

        Notification::assertSentTo($user, WebResetPasswordNotification::class, function ($notification) use ($user) {
            $mailMessage = $notification->toMail($user);

            $this->assertStringStartsWith('http://open-locker.test/reset-password?', (string) $mailMessage->actionUrl);
            $this->assertNotContains('open-locker://', [
                (string) $mailMessage->actionUrl,
                ...$mailMessage->introLines,
                ...$mailMessage->outroLines,
            ]);

            return true;
        });
    }

    public function test_user_cannot_request_password_reset_link_with_invalid_email()
    {
        $response = $this->postJson(Route('password.email'), [
            'email' => 'invalid-email@example.com',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_user_can_reset_password()
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();

        $this->post(Route('password.email'), ['email' => $user->email]);

        Notification::assertSentTo($user, WebResetPasswordNotification::class, function ($notification) use ($user) {
            $response = $this->postJson('/api/reset-password', [
                'token' => $notification->token(),
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response->assertStatus(200);
            $this->assertTrue($user->fresh()->hasVerifiedEmail());

            return true;
        });
    }

    public function test_user_cannot_reset_password_with_invalid_token()
    {
        $user = User::factory()->create();

        $response = $this->postJson('/api/reset-password', [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword',
            'password_confirmation' => 'newpassword',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_reset_password_attempts_are_rate_limited(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $user = User::factory()->create();
        $attempt = fn () => $this->postJson('/api/reset-password', [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword',
            'password_confirmation' => 'newpassword',
        ]);

        for ($i = 0; $i < 6; $i++) {
            $attempt()->assertStatus(422);
        }

        $attempt()->assertStatus(429);
    }

    public function test_failed_logins_do_not_block_a_password_reset(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $user = User::factory()->create();

        for ($i = 0; $i < 7; $i++) {
            $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong-password']);
        }

        $this->postJson('/api/reset-password', [
            'token' => 'invalid-token',
            'email' => $user->email,
            'password' => 'newpassword',
            'password_confirmation' => 'newpassword',
        ])->assertStatus(422);
    }

    public function test_password_reset_page_is_publicly_accessible()
    {
        $response = $this->get('/reset-password?token=test-token&email=user@example.com');

        $response->assertOk()
            ->assertSee('Setze dein Passwort zurück')
            ->assertSee('user@example.com')
            ->assertSee('test-token', false);
    }

    public function test_user_can_reset_password_from_public_web_form()
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();

        $this->post(route('password.email'), ['email' => $user->email], ['Accept-Language' => 'de']);

        Notification::assertSentTo($user, WebResetPasswordNotification::class, function ($notification) use ($user) {
            $response = $this->followingRedirects()->from(route('password.reset.form', [
                'token' => $notification->token(),
                'email' => $user->email,
            ]))->post(route('password.reset.web.store'), [
                'token' => $notification->token(),
                'email' => $user->email,
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ]);

            $response->assertOk()
                ->assertSee('Passwort erfolgreich zurückgesetzt')
                ->assertDontSee('name="email"', false)
                ->assertDontSee('<form', false);

            $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
            $this->assertTrue($user->fresh()->hasVerifiedEmail());

            return true;
        });
    }

    public function test_user_can_send_password_reset_link_for_filament_workflow(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $status = $user->sendAdminPasswordResetLink();

        $this->assertSame(Password::RESET_LINK_SENT, $status);
        Notification::assertSentTo($user, WebResetPasswordNotification::class);
    }

    public function test_user_can_send_verification_mail_for_filament_workflow(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();

        $sent = $user->sendAdminVerificationEmail();

        $this->assertTrue($sent);
        Notification::assertSentTo($user, WebVerifyEmailNotification::class);
    }

    public function test_user_can_update_their_profile()
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->putJson('/api/profile', [
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'email' => 'updated@example.com',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'first_name' => 'Updated',
                'last_name' => 'Name',
                'email' => 'updated@example.com',
            ]);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'email' => 'updated@example.com',
        ]);
    }

    public function test_changing_the_email_requires_verifying_it_again(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->putJson('/api/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'changed@example.com',
        ])->assertOk();

        $this->assertNull($user->fresh()?->email_verified_at);
        Notification::assertSentTo($user, WebVerifyEmailNotification::class);
    }

    public function test_user_cannot_update_profile_with_existing_email()
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->putJson('/api/profile', [
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'email' => $other->email,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_updating_email_resets_verification_and_sends_new_verification_email()
    {
        Notification::fake();

        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->putJson('/api/profile', [
            'first_name' => 'Updated',
            'last_name' => 'Name',
            'email' => 'new-address@example.com',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'first_name' => 'Updated',
                'last_name' => 'Name',
                'email' => 'new-address@example.com',
            ]);

        $this->assertNull($user->fresh()->email_verified_at);
        Notification::assertSentTo([$user->fresh()], WebVerifyEmailNotification::class);
    }

    public function test_user_can_change_their_password()
    {
        $user = User::factory()->create([
            'password' => bcrypt('old-password'),
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->putJson('/api/password', [
            'current_password' => 'old-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Password updated successfully',
            ]);

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_user_cannot_change_password_with_wrong_current_password()
    {
        $user = User::factory()->create([
            'password' => bcrypt('old-password'),
        ]);
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->putJson('/api/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);
    }
}
