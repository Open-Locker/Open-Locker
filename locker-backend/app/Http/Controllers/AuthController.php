<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\SendPasswordResetRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\ApiErrorResource;
use App\Http\Resources\TokenResponseResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuthService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\JsonResponse;

class AuthController extends Controller
{
    public function __construct(public readonly AuthService $authService) {}

    /**
     * Verify Email Address
     *
     * @throws \Exception
     */
    public function verifyEmail(EmailVerificationRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        if ($user->hasVerifiedEmail()) {
            return (new ApiErrorResource([
                'message' => __('Email already verified'),
            ]))->response();
        }

        abort_unless($this->authService->markEmailAsVerified($user), 403);

        return response()->json([
            'message' => __('Email verified'),
        ]);
    }

    /**
     * Verify Email Address from a public browser link.
     */
    public function verifyEmailLink(Request $request, string $id, string $hash): View
    {
        $user = User::query()->findOrFail((int) $id);

        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

        $alreadyVerified = $user->hasVerifiedEmail();
        abort_unless($this->authService->markEmailAsVerified($user), 403);

        return view('auth.verify-email', [
            'email' => $user->email,
            'alreadyVerified' => $alreadyVerified,
        ]);
    }

    /**
     * Login
     *
     * @unauthenticated
     */
    public function login(LoginRequest $request): TokenResponseResource
    {
        $validated = $request->validated();

        if (! Auth::attempt($validated)) {
            throw ValidationException::withMessages(['email' => [__('The provided credentials are incorrect.')]]);
        }

        return new TokenResponseResource($request->user());

    }

    /**
     * Logout
     */
    public function logout(Request $request): JsonResponse
    {
        $this->authenticatedUser($request)->currentAccessToken()->delete();

        return response()->json([
            'message' => __('Logged out successfully'),
        ]);
    }

    /**
     * Get current User
     */
    public function user(Request $request): UserResource
    {

        $user = $request->user();

        return new UserResource($user);
    }

    /**
     * Send Email Verification Notification
     */
    public function sendVerificationEmail(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        if ($user->hasVerifiedEmail()) {
            return (new ApiErrorResource([
                'message' => __('Email already verified'),
            ]))->response();
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'message' => __('Email verification link sent'),
        ]);
    }

    /**
     * Send Password E-Mail
     */
    public function sendPasswordEmail(SendPasswordResetRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $status = $this->authService->sendResetLink($validated['email']);

        if ($status == Password::RESET_LINK_SENT) {
            return response()->json([
                'message' => __('Password reset link sent'),
            ]);
        }

        throw ValidationException::withMessages([
            'email' => [trans($status)],
        ]);
    }

    /**
     * Reset Password with Token
     *
     * @response array{message: string}
     */
    public function storeNewPassword(ResetPasswordRequest $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validated();

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        $status = $this->authService->resetPassword([
            'email' => $validated['email'],
            'password' => $validated['password'],
            'password_confirmation' => $validated['password_confirmation'],
            'token' => $validated['token'],
        ]);

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        if ($status == Password::PASSWORD_RESET) {
            if (! $request->expectsJson()) {
                // Managers and admins also sign in to the admin panel, so they get its login link (#372).
                $user = User::findByEmail($validated['email']);
                $adminPanel = Filament::getPanel('admin');
                $adminLoginUrl = $adminPanel !== null && $user?->canAccessPanel($adminPanel)
                    ? $adminPanel->getLoginUrl()
                    : null;

                return redirect()
                    ->route('password.reset.form')
                    ->with('status', $adminLoginUrl === null
                        ? __('Your password has been reset. You can now sign in in the app.')
                        : __('Your password has been reset. You can now sign in to the admin panel or the app.'))
                    ->with('admin_login_url', $adminLoginUrl);
            }

            return response()->json([
                'message' => __('Your password has been reset.'),
            ]);
        }

        throw ValidationException::withMessages([
            'email' => [trans($status)],
        ]);
    }

    /**
     * Update the authenticated user's profile.
     */
    public function updateProfile(UpdateProfileRequest $request): UserResource
    {
        $validated = $request->validated();

        return new UserResource($this->authService->updateProfile(
            $this->authenticatedUser($request),
            $validated['first_name'],
            $validated['last_name'],
            $validated['email'],
        ));
    }

    /**
     * Change the authenticated user's password.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $this->authService->changePassword($this->authenticatedUser($request), $validated['password']);

        return response()->json([
            'message' => __('Password updated successfully'),
        ]);
    }
}
