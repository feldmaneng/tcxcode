<?php
namespace App\Libraries;

use Config\Database;

/**
 * Best-effort account and page-access tracking. Tracking failures never block
 * sign-in or an otherwise authorized portal page. The controllers call record()
 * only after their existing participant authorization checks succeed.
 */
class PortalAccess
{
    public const EXHIBITOR_ENTRY = 'exhibitor_entry';
    public const GUEST_LIST      = 'guest_list';
    public const PRESENTATION    = 'presentation';
    public const SESSION         = 'session';

    private const TYPES = [
        self::EXHIBITOR_ENTRY,
        self::GUEST_LIST,
        self::PRESENTATION,
        self::SESSION,
    ];

    private static ?bool $loginColumn = null;
    private static ?bool $accessTable = null;

    public static function recordLogin(int $userId): void
    {
        if ($userId <= 0 || !self::loginTrackingAvailable()) return;
        try {
            Database::connect('control')->table('users')
                ->where('UserID', $userId)
                ->update(['LastLoginAt' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            log_message('warning', '[portal-access] login stamp failed: ' . $e->getMessage());
        }
    }

    public static function record(int $userId, string $entityType, int $entityId): void
    {
        if ($userId <= 0 || $entityId <= 0 || !in_array($entityType, self::TYPES, true) || !self::accessTrackingAvailable()) return;
        try {
            Database::connect('control')->query(
                'INSERT INTO portal_entity_access
                    (user_id, entity_type, entity_id, first_accessed_at, last_accessed_at, access_count)
                 VALUES (?, ?, ?, NOW(), NOW(), 1)
                 ON DUPLICATE KEY UPDATE
                    last_accessed_at = NOW(), access_count = access_count + 1',
                [$userId, $entityType, $entityId]
            );
        } catch (\Throwable $e) {
            log_message('warning', '[portal-access] page stamp failed: ' . $e->getMessage());
        }
    }

    /**
     * Contact-linked accounts (authors and exhibitor coordinators).
     * @return array<int,array<int,array<string,mixed>>> [contactId][entityId]
     */
    public static function forContacts(string $entityType, array $contactIds, array $entityIds): array
    {
        $contactIds = self::ids($contactIds);
        $entityIds  = self::ids($entityIds);
        if (!$contactIds || !$entityIds || !in_array($entityType, self::TYPES, true)) return [];

        $loginTracked = self::loginTrackingAvailable();
        $accessTracked = self::accessTrackingAvailable();
        $users = [];
        if ($loginTracked) {
            try {
                $rows = Database::connect('control')->table('users')
                    ->select('UserID, ContactID, LastLoginAt')
                    ->whereIn('ContactID', $contactIds)->get()->getResultArray();
                foreach ($rows as $row) $users[(int) $row['ContactID']] = $row;
            } catch (\Throwable $e) {
                log_message('warning', '[portal-access] contact accounts unavailable: ' . $e->getMessage());
                $loginTracked = false;
            }
        }
        $visits = self::visits($entityType, array_map(fn($u) => (int) $u['UserID'], $users), $entityIds, $accessTracked);

        $out = [];
        foreach ($contactIds as $contactId) {
            $user = $users[$contactId] ?? null;
            foreach ($entityIds as $entityId) {
                $out[$contactId][$entityId] = self::status($user, $visits[(int) ($user['UserID'] ?? 0)][$entityId] ?? null, $loginTracked, $accessTracked);
            }
        }
        return $out;
    }

    /**
     * User-linked assignments (guest-list managers and session coordinators).
     * @return array<int,array<int,array<string,mixed>>> [userId][entityId]
     */
    public static function forUsers(string $entityType, array $userIds, array $entityIds): array
    {
        $userIds   = self::ids($userIds);
        $entityIds = self::ids($entityIds);
        if (!$userIds || !$entityIds || !in_array($entityType, self::TYPES, true)) return [];

        $loginTracked = self::loginTrackingAvailable();
        $accessTracked = self::accessTrackingAvailable();
        $users = [];
        if ($loginTracked) {
            try {
                $rows = Database::connect('control')->table('users')
                    ->select('UserID, LastLoginAt')
                    ->whereIn('UserID', $userIds)->get()->getResultArray();
                foreach ($rows as $row) $users[(int) $row['UserID']] = $row;
            } catch (\Throwable $e) {
                log_message('warning', '[portal-access] user accounts unavailable: ' . $e->getMessage());
                $loginTracked = false;
            }
        }
        $visits = self::visits($entityType, $userIds, $entityIds, $accessTracked);

        $out = [];
        foreach ($userIds as $userId) {
            $user = $users[$userId] ?? null;
            foreach ($entityIds as $entityId) {
                $out[$userId][$entityId] = self::status($user, $visits[$userId][$entityId] ?? null, $loginTracked, $accessTracked);
            }
        }
        return $out;
    }

    private static function status(?array $user, ?array $visit, bool $loginTracked, bool $accessTracked): array
    {
        $lastLogin = $user['LastLoginAt'] ?? null;
        $state = 'unknown';
        if ($loginTracked && $accessTracked) {
            if ($visit) $state = 'opened';
            elseif (!$user) $state = 'no_account';
            elseif ($lastLogin) $state = 'not_opened';
            else $state = 'no_login';
        }
        return [
            'state'             => $state,
            'user_id'           => $user ? (int) $user['UserID'] : null,
            'last_login_at'     => $lastLogin ?: null,
            'first_accessed_at' => $visit['first_accessed_at'] ?? null,
            'last_accessed_at'  => $visit['last_accessed_at'] ?? null,
            'access_count'      => (int) ($visit['access_count'] ?? 0),
        ];
    }

    private static function visits(string $entityType, array $userIds, array $entityIds, bool $available): array
    {
        $userIds = self::ids($userIds);
        if (!$available || !$userIds) return [];
        try {
            $rows = Database::connect('control')->table('portal_entity_access')
                ->select('user_id, entity_id, first_accessed_at, last_accessed_at, access_count')
                ->where('entity_type', $entityType)
                ->whereIn('user_id', $userIds)
                ->whereIn('entity_id', $entityIds)
                ->get()->getResultArray();
            $out = [];
            foreach ($rows as $row) $out[(int) $row['user_id']][(int) $row['entity_id']] = $row;
            return $out;
        } catch (\Throwable $e) {
            log_message('warning', '[portal-access] visits unavailable: ' . $e->getMessage());
            return [];
        }
    }

    private static function loginTrackingAvailable(): bool
    {
        if (self::$loginColumn !== null) return self::$loginColumn;
        try {
            return self::$loginColumn = Database::connect('control')->fieldExists('LastLoginAt', 'users');
        } catch (\Throwable $e) {
            return self::$loginColumn = false;
        }
    }

    private static function accessTrackingAvailable(): bool
    {
        if (self::$accessTable !== null) return self::$accessTable;
        try {
            return self::$accessTable = Database::connect('control')->tableExists('portal_entity_access');
        } catch (\Throwable $e) {
            return self::$accessTable = false;
        }
    }

    /** @return int[] */
    private static function ids(array $values): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $values), fn($id) => $id > 0)));
    }
}
