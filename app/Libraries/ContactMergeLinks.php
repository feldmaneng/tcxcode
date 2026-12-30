<?php
namespace App\Libraries;

use Config\Database;

/**
 * Records outside a contact's own row that point at it by ContactID: guest
 * badges, portal accounts, exhibitor links, assistant links and TestConX.org
 * account logs. Contact Merge re-points them from the deleted contact to the
 * kept one so nothing is left pointing at a contact that no longer exists.
 *
 * The conference (default) tables ride on the caller's transaction; the
 * registration and control databases get their own, opened by begin() and
 * closed by finish().
 */
class ContactMergeLinks
{
    /** key => [database group, table, column] */
    public const LINKS = [
        'badges'                => ['registration', 'guests', 'ContactID'],
        'registered_for_others' => ['registration', 'guests', 'RegisteredByContactID'],
        'exhibitor_entries'     => ['registration', 'expodirectory', 'ContactID'],
        'exhibitor_coordinator' => ['registration', 'expodirectory_coordinators', 'ContactID'],
        'assistant_links'       => ['default', 'presentation_assistants', 'ContactID'],
        'assistant_requests'    => ['default', 'presentation_assistants', 'CreatedByContactID'],
        'site_account_logs'     => ['default', 'WpAccountProvision', 'ContactID'],
        'portal_accounts'       => ['control', 'users', 'ContactID'],
    ];

    private const OWN_TRANSACTIONS = ['registration', 'control'];
    private static bool $open = false;

    private static function db(string $group)
    {
        return $group === 'default' ? Database::connect() : Database::connect($group);
    }

    private static function has($db, string $table, string $column): bool
    {
        try {
            return $db->tableExists($table) && in_array($column, $db->getFieldNames($table), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Portal accounts linked to a contact (users.ContactID is unique, so 0 or 1). */
    public static function accounts(int $contactId): array
    {
        $db = self::db('control');
        if ($contactId <= 0 || !self::has($db, 'users', 'ContactID')) return [];
        return $db->table('users')->select('UserID, UserName')->where('ContactID', $contactId)->get()->getResultArray();
    }

    /** How many records of each kind point at this contact. Reads only. */
    public static function counts(int $contactId): array
    {
        $out = [];
        foreach (self::LINKS as $key => [$group, $table, $column]) {
            $db = self::db($group);
            $out[$key] = self::has($db, $table, $column)
                ? (int) $db->table($table)->where($column, $contactId)->countAllResults()
                : 0;
        }
        $out['portal_usernames'] = array_map(fn($u) => (string) $u['UserName'], self::accounts($contactId));
        return $out;
    }

    /** True when both contacts have a portal account: only one can stay linked. */
    public static function accountConflict(int $fromId, int $toId): ?array
    {
        $from = self::accounts($fromId);
        $to   = self::accounts($toId);
        if (!$from || !$to) return null;
        return [
            'kept'     => array_map(fn($u) => (string) $u['UserName'], $to),
            'unlinked' => array_map(fn($u) => (string) $u['UserName'], $from),
        ];
    }

    public static function begin(): void
    {
        foreach (self::OWN_TRANSACTIONS as $group) self::db($group)->transBegin();
        self::$open = true;
    }

    public static function finish(bool $commit): void
    {
        if (!self::$open) return;
        self::$open = false;
        foreach (self::OWN_TRANSACTIONS as $group) {
            $db = self::db($group);
            if ($commit) $db->transCommit(); else $db->transRollback();
        }
    }

    /**
     * Re-point every link from $fromId to $toId.
     *
     * @return array{moved: array<string,int>, unlinked_accounts: string[]}
     * @throws \RuntimeException portal_account_conflict when both contacts have a
     *         portal account and the caller did not agree to unlink the loser's.
     */
    public static function reassign(int $fromId, int $toId, bool $unlinkConflictingAccount = false): array
    {
        if ($fromId <= 0 || $toId <= 0 || $fromId === $toId) throw new \RuntimeException('invalid_merge_contacts');
        $conflict = self::accountConflict($fromId, $toId);
        if ($conflict && !$unlinkConflictingAccount) throw new \RuntimeException('portal_account_conflict');

        $moved = [];
        foreach (self::LINKS as $key => [$group, $table, $column]) {
            $db = self::db($group);
            if (!self::has($db, $table, $column)) continue;
            if ($key === 'exhibitor_coordinator') {
                $n = self::moveCoordinators($db, $fromId, $toId);
            } else {
                $n = (int) $db->table($table)->where($column, $fromId)->countAllResults();
                if ($n > 0) {
                    // users.ContactID is unique: the kept contact's account stays, the other is unlinked.
                    $value = ($key === 'portal_accounts' && $conflict) ? null : $toId;
                    if ($db->table($table)->where($column, $fromId)->update([$column => $value]) === false) {
                        throw new \RuntimeException('link_reassign_failed:' . $table);
                    }
                    if ($value === null) $n = 0;
                }
            }
            if ($n > 0) $moved[$key] = $n;
        }
        return ['moved' => $moved, 'unlinked_accounts' => $conflict ? $conflict['unlinked'] : []];
    }

    /** (EntryID, ContactID) is unique: where the kept contact already coordinates an entry, drop the duplicate row. */
    private static function moveCoordinators($db, int $fromId, int $toId): int
    {
        $rows = $db->table('expodirectory_coordinators')->where('ContactID', $fromId)->get()->getResultArray();
        foreach ($rows as $row) {
            $entryId = (int) $row['EntryID'];
            $kept = $db->table('expodirectory_coordinators')->where('EntryID', $entryId)->where('ContactID', $toId)->get()->getRowArray();
            if ($kept) {
                if ((int) ($row['IsPrimary'] ?? 0) === 1 && (int) ($kept['IsPrimary'] ?? 0) !== 1) {
                    $db->table('expodirectory_coordinators')->where('EntryID', $entryId)->where('ContactID', $toId)->update(['IsPrimary' => 1]);
                }
                $db->table('expodirectory_coordinators')->where('EntryID', $entryId)->where('ContactID', $fromId)->delete();
            } elseif ($db->table('expodirectory_coordinators')->where('EntryID', $entryId)->where('ContactID', $fromId)->update(['ContactID' => $toId]) === false) {
                throw new \RuntimeException('link_reassign_failed:expodirectory_coordinators');
            }
        }
        return count($rows);
    }
}
