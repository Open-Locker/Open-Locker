<?php

declare(strict_types=1);

namespace App\Enums;

enum LockerAdapterType: string
{
    case Rs485LockBoard = 'rs485_lock_board';

    public function label(): string
    {
        return match ($this) {
            self::Rs485LockBoard => __('RS485 locker board'),
        };
    }
}
