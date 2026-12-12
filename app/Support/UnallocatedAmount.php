<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Allocation;

/**
 * The default "Unallocated" system allocation; balance is the pool moved by
 * transaction line nets, not a separate computed figure.
 */
final class UnallocatedAmount
{
    public static function forUserId(int $userId): string
    {
        return Allocation::query()
            ->where('user_id', $userId)
            ->where('is_unallocated', true)
            ->first()?->availableBalance() ?? '0.00';
    }
}
