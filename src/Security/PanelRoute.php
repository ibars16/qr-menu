<?php

namespace App\Security;

use App\Entity\User;

/**
 * The panel a logged-in user belongs in, in the order a login settles it
 * (login → /admin/menu, then SubscriptionGate forwards): super-admin
 * (/platform) first, then reseller (/partners), everyone else — owner,
 * staff — the restaurant panel. Pass the CURRENT user: while "Entrando
 * como" (switch_user) that's the restaurant's owner, so the restaurant panel.
 *
 * Shared by SubscriptionGate and HomeController, so the two never disagree.
 */
final class PanelRoute
{
    public const ADMIN = 'admin_dashboard';

    public static function for(User $user): string
    {
        $roles = $user->getRoles();

        return match (true) {
            in_array(User::ROLE_SUPER_ADMIN, $roles, true) => 'platform_index',
            in_array(User::ROLE_RESELLER, $roles, true)    => 'partners_index',
            default                                        => self::ADMIN,
        };
    }
}
