<?php
namespace App\Libraries;

use App\Models\EventGuestModel;

/**
 * Complimentary registration allowances for "Attendee Paid" events.
 *
 * One place that knows the four complimentary types, which guest-list column
 * holds each limit and public token, and how a guest of that type is stored.
 * Limits are strict (no overage allowance) and counted from guests.CompType.
 */
class CompAllowance
{
    public const MODEL_ATTENDEE_PAID    = 'attendee_paid';
    public const MODEL_EXHIBITOR_HOSTED = 'exhibitor_hosted';
    public const MODEL_NONE             = 'none';
    public const MODELS = [self::MODEL_ATTENDEE_PAID, self::MODEL_EXHIBITOR_HOSTED, self::MODEL_NONE];

    /** type => [limit column, token column, public kind, guest Type, Tutorial, event default column, exhibitor column, label] */
    public const TYPES = [
        'prof_tutorial' => [
            'count' => 'ProfTutorialCount', 'token' => 'ProfTutorialToken', 'kind' => 'prof-tutorial',
            'guestType' => EventGuestModel::TYPE_PROFESSIONAL, 'tutorial' => '1',
            'eventDefault' => 'CompProfTutorialDefault', 'exhibitor' => 'ProfTutorialQuantity',
            'label' => 'Professional (with Tutorial)',
        ],
        'prof_no_tutorial' => [
            'count' => 'ProfNoTutorialCount', 'token' => 'ProfNoTutorialToken', 'kind' => 'prof-no-tutorial',
            'guestType' => EventGuestModel::TYPE_PROFESSIONAL, 'tutorial' => '0',
            'eventDefault' => 'CompProfNoTutorialDefault', 'exhibitor' => 'ProfNoTutorialQuantity',
            'label' => 'Professional',
        ],
        'expo_only' => [
            'count' => 'ExpoOnlyCount', 'token' => 'ExpoOnlyToken', 'kind' => 'expo-only',
            'guestType' => EventGuestModel::TYPE_EXPO, 'tutorial' => null,
            'eventDefault' => 'CompExpoOnlyDefault', 'exhibitor' => 'ExpoOnlyQuantity',
            'label' => 'EXPO Only',
        ],
        'staff' => [
            'count' => 'EmployeeCount', 'token' => 'ExhibitorToken', 'kind' => 'exhibitor-staff',
            'guestType' => EventGuestModel::TYPE_EXHIBITOR, 'tutorial' => null,
            'eventDefault' => 'CompStaffDefault', 'exhibitor' => 'StaffQuantity',
            'label' => 'Exhibitor Staff',
        ],
    ];

    public const DEFAULT_STAFF = 2;

    public static function model(?array $event): string
    {
        $m = (string) ($event['RegistrationModel'] ?? '');
        return in_array($m, self::MODELS, true) ? $m : self::MODEL_EXHIBITOR_HOSTED;
    }

    public static function isAttendeePaid(?array $event): bool
    {
        return self::model($event) === self::MODEL_ATTENDEE_PAID;
    }

    public static function isType(?string $t): bool
    {
        return $t !== null && isset(self::TYPES[$t]);
    }

    public static function typeForKind(string $kind): ?string
    {
        foreach (self::TYPES as $t => $def) if ($def['kind'] === $kind) return $t;
        return null;
    }

    /** Event default for a type; staff falls back to 2, the rest to 0. */
    public static function eventDefault(?array $event, string $type): int
    {
        $col = self::TYPES[$type]['eventDefault'];
        $v = $event[$col] ?? null;
        if ($v === null || $v === '') return $type === 'staff' ? self::DEFAULT_STAFF : 0;
        return max(0, (int) $v);
    }

    /** Booth count from BoothType only: 2x8, 2x10, 8+10 and double = 2; anything else = 1. */
    public static function boothMultiplier(?string $boothType): int
    {
        $b = strtolower(trim((string) $boothType));
        return in_array($b, ['2x8', '2x10', '8+10', 'double'], true) ? 2 : 1;
    }

    /**
     * Exhibitor value when > 0, else the event default. The staff default is
     * per booth, so it is multiplied by the BoothType booth count.
     */
    public static function resolveLimit(array $exhibitorRow, ?array $event, string $type): int
    {
        $v = (int) ($exhibitorRow[self::TYPES[$type]['exhibitor']] ?? 0);
        if ($v > 0) return $v;
        $d = self::eventDefault($event, $type);
        return $type === 'staff' ? $d * self::boothMultiplier($exhibitorRow['BoothType'] ?? null) : $d;
    }

    /** @return array<string,int|null> limit per type from a guest-list row */
    public static function limits(array $list): array
    {
        $out = [];
        foreach (self::TYPES as $t => $def) {
            $v = $list[$def['count']] ?? null;
            $out[$t] = ($v === null || $v === '') ? null : (int) $v;
        }
        return $out;
    }

    /** @return array<string,int> used per type (non-deleted guests). */
    public static function used(int $companyGuestListsId, ?int $excludeGuestId = null): array
    {
        $out = array_fill_keys(array_keys(self::TYPES), 0);
        try {
            $rows = db_connect('registration')->table('guests')
                ->select('GuestID, CompType')
                ->where('InvitedByCompanyID', $companyGuestListsId)
                ->where('DeletedAt', null)
                ->where('CompType IS NOT NULL', null, false)
                ->get()->getResultArray();
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ($rows as $r) {
            if ($excludeGuestId !== null && (int) $r['GuestID'] === $excludeGuestId) continue;
            $t = (string) $r['CompType'];
            if (isset($out[$t])) $out[$t]++;
        }
        return $out;
    }

    /** Applies the stored guest Type / Tutorial for a complimentary type. */
    public static function applyToGuest(array $row, string $type): array
    {
        $def = self::TYPES[$type];
        $row['CompType'] = $type;
        $row['Type']     = $def['guestType'];
        $row['Related']  = $type === 'staff' ? 1 : 0;
        if ($def['tutorial'] !== null) $row['Tutorial'] = $def['tutorial'];
        return $row;
    }

    /**
     * Locks the guest-list row (call inside a transaction) and reports whether
     * one more guest of $type fits. Strict: used + 1 must be <= limit.
     *
     * @return array{ok:bool,limit:int|null,used:int}
     */
    public static function lockAndCheck(int $companyGuestListsId, string $type, ?int $excludeGuestId = null): array
    {
        $db = db_connect('registration');
        $list = $db->query('SELECT * FROM companyguestlists WHERE CompanyID = ? FOR UPDATE', [$companyGuestListsId])->getRowArray();
        if (!$list) return ['ok' => false, 'limit' => 0, 'used' => 0];
        $limit = self::limits($list)[$type] ?? null;
        $used  = self::used($companyGuestListsId, $excludeGuestId)[$type] ?? 0;
        $cap   = $limit ?? 0;
        return ['ok' => $used + 1 <= $cap, 'limit' => $cap, 'used' => $used];
    }

    /** Ensures every complimentary token exists on a guest-list row; returns the patch applied. */
    public static function missingTokens(array $list): array
    {
        $patch = [];
        foreach (self::TYPES as $def) {
            if (array_key_exists($def['token'], $list) && empty($list[$def['token']])) {
                $patch[$def['token']] = bin2hex(random_bytes(16));
            }
        }
        return $patch;
    }
}
