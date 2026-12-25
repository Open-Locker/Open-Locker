<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Multi-organization mode
    |--------------------------------------------------------------------------
    |
    | Every installation has a default organization that owns all data. This
    | flag only controls organization management and the switcher in the admin
    | panel (ADR-0067). Leave it off for a single-operator installation.
    | With more than one organization, the application does not start while the
    | flag is off.
    |
    */

    'multi_organization' => filter_var(env('MULTI_ORGANIZATION', false), FILTER_VALIDATE_BOOLEAN),

];
