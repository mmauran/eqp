<?php
declare(strict_types=1);

namespace App;

/** Roles and permissions. The table in section 2 of the requirements is "proposed": change it here. */
final class Auth
{
    public const ROLES = ['admin' => 'Admin', 'store' => 'Store keeper', 'biomed' => 'Biomedical engineer', 'ward' => 'Ward staff'];

    private const PERMISSIONS = [
        'users.manage'     => ['admin'],
        'settings.manage'  => ['admin'],
        'audit.view'       => ['admin'],
        'equipment.view'   => ['admin', 'store', 'biomed', 'ward'], // ward: own ward only
        'equipment.manage' => ['admin', 'store'],
        'equipment.status' => ['admin', 'store', 'biomed'],
        'maintenance.view'   => ['admin', 'store', 'biomed', 'ward'], // ward: own ward only
        'maintenance.manage' => ['admin', 'biomed'],                  // schedules, records, reminders
        'contracts.view'   => ['admin', 'store', 'biomed'],          // ward staff: none
        'contracts.manage' => ['admin', 'biomed'],                   // also receive expiry alerts
        'parts.view'       => ['admin', 'store', 'biomed', 'ward'],
        'parts.manage'     => ['admin', 'store'],           // parts, receipts, issues, adjustments
        'parts.use'        => ['admin', 'store', 'biomed'], // record use; also see movement history
    ];

    public static function can(?array $user, string $permission): bool
    {
        return $user !== null && in_array($user['role'], self::PERMISSIONS[$permission] ?? [], true);
    }

    /** Ward id the user is restricted to, or null if they see every ward. */
    public static function wardScope(array $user): ?int
    {
        return $user['role'] === 'ward' ? (int)$user['ward_id'] : null;
    }
}
