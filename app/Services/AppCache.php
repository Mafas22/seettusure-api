<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Centralized cache helper for rarely-changing / read-heavy SeettuSure data
 * (group lists, agreements, dashboards, policy evaluations, notification preferences)
 * with explicit invalidation on every write.
 */
class AppCache
{
    public const TTL_LIST = 300;      // 5 minutes (groups list, dashboard, agreements)
    public const TTL_PREFS = 900;     // 15 minutes (user notification preferences)
    public const TTL_POLICY = 600;    // 10 minutes (policy evaluation & comparisons)

    public static function groupVersion(int $groupId): int
    {
        return (int) Cache::get("seettu:grp_ver:{$groupId}", 1);
    }

    public static function groupKey(int $groupId, string $section, int|string $scope = 'all'): string
    {
        $ver = self::groupVersion($groupId);
        return "seettu:g{$groupId}:v{$ver}:{$section}:{$scope}";
    }

    public static function userGroupsKey(int $userId, string $role): string
    {
        return "seettu:u{$userId}:groups:{$role}";
    }

    public static function userPrefsKey(int $userId): string
    {
        return "seettu:u{$userId}:notif_prefs";
    }

    /**
     * Invalidate all cached read views for a group (and optionally its members' group lists).
     */
    public static function invalidateGroup(int $groupId, bool $alsoUserLists = false): void
    {
        $ver = self::groupVersion($groupId) + 1;
        Cache::put("seettu:grp_ver:{$groupId}", $ver, 86400 * 7);

        if ($alsoUserLists) {
            $memberIds = DB::table('group_user')
                ->where('group_id', $groupId)
                ->pluck('user_id');
            foreach ($memberIds as $uid) {
                self::invalidateUserGroups((int) $uid);
            }
        }
    }

    public static function invalidateUserGroups(int $userId): void
    {
        Cache::forget(self::userGroupsKey($userId, 'member'));
        Cache::forget(self::userGroupsKey($userId, 'organizer'));
    }

    public static function invalidateUserPrefs(int $userId): void
    {
        Cache::forget(self::userPrefsKey($userId));
    }
}
