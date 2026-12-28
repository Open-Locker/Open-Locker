<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class AuthService
{
    /**
     * Send a password reset link to a given email.
     *
     * @return string The status of the password reset attempt
     */
    public function sendResetLink(string $email): string
    {
        return Password::sendResetLink(['email' => $email]);
    }

    /**
     * Reset a password with a broker token. Completing the reset proves the
     * user owns the address, so it also verifies the email.
     *
     * @param  array{email: string, password: string, password_confirmation: string, token: string}  $credentials
     * @return string The password broker status
     */
    public function resetPassword(array $credentials): string
    {
        return Password::reset($credentials, function (User $user) use ($credentials): void {
            $this->setPassword($user, $credentials['password']);
            $this->markEmailAsVerified($user);

            event(new PasswordReset($user));
        });
    }

    public function changePassword(User $user, string $password): void
    {
        $this->setPassword($user, $password);
    }

    /**
     * A changed email address needs verifying again, so it clears the
     * verification and sends a new link.
     */
    public function updateProfile(User $user, string $firstName, string $lastName, string $email): User
    {
        DB::transaction(function () use ($user, $firstName, $lastName, $email): void {
            // A verification at the same moment waits, or this reads its result.
            User::query()->whereKey($user->id)->lock('for no key update')->first(['id']);
            $user->refresh();

            $user->fill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
            ]);

            $emailChanged = $user->isDirty('email');
            if ($emailChanged) {
                $user->email_verified_at = null;
            }

            $user->save();

            if ($emailChanged) {
                // Sent after the commit, so a caller holds no row lock during the send.
                DB::afterCommit(fn () => $user->sendEmailVerificationNotification());
            }
        });

        return $user->fresh() ?? $user;
    }

    /**
     * The caller proved the address of this model. It returns false when the
     * account has another address by now, which nobody proved.
     */
    public function markEmailAsVerified(User $user): bool
    {
        if ($user->hasVerifiedEmail()) {
            return true;
        }

        // The lock makes a change of the address at the same moment wait.
        $isVerified = DB::transaction(fn (): bool => User::query()
            ->whereKey($user->id)
            ->where('email', $user->email)
            ->lock('for no key update')
            ->first(['id']) !== null && $user->markEmailAsVerified());

        if ($isVerified) {
            event(new Verified($user));
        }

        return $isVerified;
    }

    private function setPassword(User $user, string $password): void
    {
        $user->forceFill([
            'password' => Hash::make($password),
            'remember_token' => Str::random(60),
        ])->save();
    }
}
