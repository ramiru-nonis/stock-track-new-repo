<?php

namespace App\Support;

use App\Models\User;

/**
 * What an API token may do. A token carries the *intersection* of this list and the
 * user's role: the role (policies) decides what the person may do, the token abilities
 * decide what this particular token may do, and a request needs both.
 *
 * The names `stock:read` / `stock:write` already exist on issued staff tokens, so they
 * are kept as they are.
 */
final class TokenAbilities
{
    /** Read products, categories, low stock and the movement list. */
    public const READ = 'stock:read';

    /** Record stock in / stock out. */
    public const WRITE = 'stock:write';

    /** Create, change and delete products and categories (owner only). */
    public const CATALOG = 'catalog:write';

    /** Invite and deactivate staff (owner only). */
    public const STAFF = 'staff:manage';

    /**
     * Listed explicitly rather than '*', so an ability added in future is never granted
     * to tokens that were issued before it existed.
     *
     * @return list<string>
     */
    public static function for(User $user): array
    {
        return $user->isOwner()
            ? [self::READ, self::WRITE, self::CATALOG, self::STAFF]
            : [self::READ, self::WRITE];
    }
}
