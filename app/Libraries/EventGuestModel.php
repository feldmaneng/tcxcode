<?php
namespace App\Models;

use CodeIgniter\Model;

/**
 * Backed by the legacy `guests` table.
 * Mapping:
 *   InvitedByCompanyID  → companyguestlists.CompanyID (the guest list this row belongs to)
 *   Type                → 'Professional' (Invite / Full Conference-EXPO) | 'Exhibitor' (Exhibitor Staff)
 *   BanquetCompanyID    → nonzero => banquet attendee for that company (counts against BanquetCount)
 *   OfficeNotes         → internal notes
 *   EventYear           → copied from companyguestlists.EventYear (or Year) on insert
 *   DeletedAt           → soft delete marker; all normal reads exclude these rows
 *   AddedBy/UpdatedBy   → 0 means the row was written by the public registration form
 */
class EventGuestModel extends Model
{
    protected $DBGroup          = 'registration';
    protected $table            = 'guests';
    protected $primaryKey       = 'GuestID';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps    = false;
    protected $allowedFields    = [
        'EventYear', 'Email', 'InvitedByCompanyID', 'BanquetCompanyID', 'GolfCompanyID',
        'GivenName', 'FamilyName', 'NativeName', 'Company', 'CN_Company',
        'Title', 'Mobile', 'WeChatID', 'KakaoID', 'Related', 'SignupType',
        'OfficeNotes', 'ContactID', 'Type', 'NoShow',
        'BusinessCard', 'Tutorial', 'PaidAmount', 'PaidCurrency', 'CompType',
        'AddedBy', 'UpdatedBy', 'AddedIP', 'UpdatedIP',
        'DeletedAt', 'DeletedBy', 'DeletedIP',
        'BouncedAt', 'BounceReason', 'ComplainedAt', 'EmailSuppressed',
        'Nickname', 'NameOnBadge', 'Source', 'ConfirmationStatus', 'ConfirmationToken',
        'ConfirmationSentAt', 'ConfirmedAt', 'RegistrationOrderID', 'RegisteredByType',
        'RegisteredByContactID', 'ComplimentaryReason', 'ClaimedPresentationID',
        'ReplacedByGuestID', 'ReplacesGuestID',
        'RegistrationOrderAttendeeID',
        'WorkPhone', 'WorkAddress1', 'WorkAddress2', 'WorkCity', 'WorkRegion', 'WorkPostalCode', 'Country',
        'EmergencyContactName', 'EmergencyContactPhone',
    ];

    /** NameOnBadge = Nickname when non-empty, otherwise GivenName. */
    public static function badgeName(?string $nickname, ?string $givenName): string
    {
        $n = trim((string) $nickname);
        return $n !== '' ? $n : trim((string) $givenName);
    }

    /** Guest type constants (stored verbatim in `guests`.`Type`). */
    public const TYPE_PROFESSIONAL = 'Professional';
    public const TYPE_EXHIBITOR    = 'Exhibitor';
    /** Set only by admins / event managers; counts with invited (Full Conference) guests. */
    public const TYPE_EXPO         = 'EXPO';
    public const TYPE_STUDENT      = 'Student';
    public const TYPE_COMPANION    = 'Companion';

    /** Normalizes any stored value to Professional, Exhibitor or EXPO. */
    public static function normalizeType($value): string
    {
        $v = trim((string) $value);
        if (strcasecmp($v, self::TYPE_EXHIBITOR) === 0) return self::TYPE_EXHIBITOR;
        if (strcasecmp($v, self::TYPE_EXPO) === 0) return self::TYPE_EXPO;
        if (strcasecmp($v, self::TYPE_STUDENT) === 0) return self::TYPE_STUDENT;
        if (strcasecmp($v, self::TYPE_COMPANION) === 0) return self::TYPE_COMPANION;
        return self::TYPE_PROFESSIONAL;
    }

    /** Invited / Full Conference bucket (Professional or EXPO), i.e. not exhibitor staff. */
    public static function isInvitedType($value): bool
    {
        return !in_array(self::normalizeType($value), [self::TYPE_EXHIBITOR, self::TYPE_COMPANION], true);
    }

    /**
     * Lossless cleanup applied before an email is stored.
     * Trims, collapses whitespace, unwraps "Name <addr@host>" and lowercases.
     * Deliberately does NOT strip +tags or dots: those are real, deliverable
     * addresses and rewriting them can misdirect mail.
     */
    public static function normalizeEmail($raw): string
    {
        $s = trim((string) $raw);
        if ($s === '') return '';
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $s, $m)) $s = $m[1];
        $s = preg_replace('/\s+/', '', $s) ?? $s;
        return strtolower(trim($s));
    }

    /** Rows for one event scope (EventYear), falling back to one company list. */
    private function eventScopeBuilder(string $eventYear, ?int $fallbackCompanyId)
    {
        $q = $this->builder();
        if ($eventYear !== '') $q->where('EventYear', $eventYear);
        elseif ($fallbackCompanyId) $q->where('InvitedByCompanyID', $fallbackCompanyId);
        return $q;
    }

    /**
     * A person is unique per event by email. Returns the live row already using
     * this email anywhere in the event, or null.
     */
    public function liveByEmailInEvent(string $eventYear, string $email, ?int $excludeGuestId = null, ?int $fallbackCompanyId = null): ?array
    {
        $email = self::normalizeEmail($email);
        if ($email === '') return null;
        $q = $this->eventScopeBuilder($eventYear, $fallbackCompanyId)
            ->where('DeletedAt', null)
            ->where('LOWER(TRIM(Email))', $email);
        if ($excludeGuestId !== null) $q->where('GuestID !=', $excludeGuestId);
        return $q->orderBy('GuestID', 'DESC')->limit(1)->get()->getRowArray() ?: null;
    }

    /**
     * Most recent soft-deleted row for this email in the event, so a re-add can
     * restore the person's history instead of creating a second row.
     */
    public function deletedByEmailInEvent(string $eventYear, string $email, ?int $fallbackCompanyId = null): ?array
    {
        $email = self::normalizeEmail($email);
        if ($email === '') return null;
        return $this->eventScopeBuilder($eventYear, $fallbackCompanyId)
            ->where('DeletedAt IS NOT NULL', null, false)
            ->where('LOWER(TRIM(Email))', $email)
            ->orderBy('GuestID', 'DESC')
            ->limit(1)->get()->getRowArray() ?: null;
    }

    /** Base builder that excludes soft-deleted rows. */
    public function live()
    {
        return $this->where('DeletedAt', null);
    }


    /**
     * Returns counts by category for a given companyguestlists row.
     * Soft-deleted rows are excluded.
     * @return array{professional:int,exhibitor:int,banquet:int,golf:int}
     */
    public function countsForCompany(int $companyGuestListsId, ?int $excludeGuestId = null): array
    {
        $rows = $this->where('InvitedByCompanyID', $companyGuestListsId)
            ->where('DeletedAt', null)
            ->findAll();

        $counts = ['professional' => 0, 'exhibitor' => 0, 'banquet' => 0, 'golf' => 0];
        foreach ($rows as $row) {
            if ($excludeGuestId !== null && (int) $row['GuestID'] === $excludeGuestId) continue;
            if (in_array(self::normalizeType($row['Type'] ?? ''), [self::TYPE_EXHIBITOR, self::TYPE_COMPANION], true)) $counts['exhibitor']++;
            else $counts['professional']++;
            if (!empty($row['BanquetCompanyID'])) $counts['banquet']++;
            if (!empty($row['GolfCompanyID'])) $counts['golf']++;
        }
        return $counts;
    }
}
