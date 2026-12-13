<?php

namespace App\Consignment;

use App\Models\Item;
use App\Models\Warehouse;

/**
 * Single source of truth for which GL inventory account a given (item, warehouse)
 * pair posts to. A warehouse-level override (e.g. consignment → 1124, transit →
 * 1140) wins; otherwise the item's own inventory account is used. Every stock
 * movement that books inventory value (durusti, transfer, production, consignment)
 * resolves its account here, so a godown's stock always sits on one GL line.
 */
class AccountResolver
{
    public static function accountFor(Item $item, Warehouse $warehouse): int
    {
        $id = self::find($item, $warehouse);

        if (! $id) {
            throw new ConsignmentException("{$item->name} ka stock khata (inventory account) set nahi — admin se rabta karein.");
        }

        return $id;
    }

    /** Same as accountFor(), but null instead of an exception when nothing is set. */
    public static function find(Item $item, Warehouse $warehouse): ?int
    {
        $id = $warehouse->inventory_account_id ?? $item->inventory_account_id;

        return $id ? (int) $id : null;
    }
}
