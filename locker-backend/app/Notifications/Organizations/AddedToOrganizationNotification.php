<?php

declare(strict_types=1);

namespace App\Notifications\Organizations;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an existing account that an admin added it to an organization
 * (ADR-0067 decision 20). It has no password reset link: the account already
 * has a password, and a link would let the new organization take part in the
 * sign-in of an account it does not own.
 */
class AddedToOrganizationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $organizationName,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('You were added to :organization', ['organization' => $this->organizationName]))
            ->line(__('An administrator added your account to the organization :organization.', ['organization' => $this->organizationName]))
            ->line(__('Sign in with your existing account. You do not need a new password.'));
    }
}
