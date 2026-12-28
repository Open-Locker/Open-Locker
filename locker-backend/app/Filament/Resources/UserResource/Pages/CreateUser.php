<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\AuthService;
use App\Services\UserAdministrationService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $tempPassword = Str::random(32);
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $user = app(UserAdministrationService::class)->createMember([
            'email' => (string) $data['email'],
            'first_name' => (string) $data['first_name'],
            'last_name' => (string) $data['last_name'],
            'password' => Hash::make($tempPassword),
        ], $actor);

        // A new account sets its password through the reset link. An existing
        // account keeps its password and gets a notice instead (#490). The
        // admin sees the same notification in both cases (ADR-0067 decision 20).
        $status = $user->wasRecentlyCreated
            ? app(AuthService::class)->sendResetLink($user->email)
            : Password::RESET_LINK_SENT;

        Notification::make()
            ->title(__('User created'))
            ->body($status === Password::RESET_LINK_SENT ? __('The user is a member of this organization.') : trans($status))
            ->success()
            ->send();

        return $user;
    }
}
