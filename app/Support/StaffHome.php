<?php

namespace App\Support;

use App\Models\User;

/**
 * Where a person lands after signing in.
 *
 * A cook who signs in to a back-office dashboard has to find the kitchen
 * screen among two dozen menu entries; a captain has to find the tables.
 * People whose role is the floor or the kitchen therefore go straight to
 * their own screen. Anyone who also bills, sells, reports or manages (the
 * owner, a manager, a cashier) keeps the dashboard, because they work across
 * screens and a role-specific landing would only hide the rest from them.
 *
 * Decided by permission, not by role name, so a custom role ("Tandoor cook")
 * lands in the right place without anybody editing this file.
 */
class StaffHome
{
    /** What marks a person as working across the back office rather than on one floor or one pass. */
    private const BACK_OFFICE = [
        'pos.terminal.view',
        'sales.invoices.view',
        'finance.payments.view',
        'reports.sales_report.view',
        'inventory.stock.view',
    ];

    /** The route name to open after sign-in. */
    public static function routeFor(User $user): string
    {
        if ($user->isSuperAdmin()) {
            return 'admin.platform.dashboard';
        }

        foreach (self::BACK_OFFICE as $permission) {
            if ($user->can($permission)) {
                return 'admin.dashboard';
            }
        }

        if ($user->can('pos.tables.view')) {
            return 'admin.table-bills.index';
        }

        if ($user->can('kitchen.tickets.view')) {
            return 'admin.kitchen.index';
        }

        return 'admin.dashboard';
    }
}
