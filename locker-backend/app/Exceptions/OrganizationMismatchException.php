<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a grant or a group membership would connect records of two
 * organizations, or would go to a user who is not a member (ADR-0067
 * decision 3). The composite foreign keys refuse only the first case, so
 * the services must check the membership.
 */
class OrganizationMismatchException extends RuntimeException
{
    public static function compartmentOfAnotherOrganizationThanGroup(): self
    {
        return new self('The compartment belongs to another organization than the group.');
    }

    public static function userNotMemberOfCompartmentOrganization(): self
    {
        return new self('The user is not a member of the organization of the compartment.');
    }

    public static function userNotMemberOfOrganization(): self
    {
        return new self('The user is not a member of the organization.');
    }

    public static function userNotMemberOfGroupOrganization(): self
    {
        return new self('The user is not a member of the organization of the group.');
    }
}
