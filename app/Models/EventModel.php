<?php
namespace App\Models;

use CodeIgniter\Model;

class EventModel extends Model
{
    protected $table            = 'events';
    protected $primaryKey       = 'EventID';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps    = false;
    protected $allowedFields    = [
        'Year', 'Name', 'FullName',
        'StartDate', 'EndDate',
        'City', 'Facility', 'FacilityAddress',
        'EventChair1ID', 'EventChair2ID', 'EventManagerID',
        'GeneralChairID', 'GraphicDesignerID',
        'IsClosed', 'ClosedAt',
        'GuestListEnabled', 'GolfEnabled', 'ExhibitorPortalOpen',
        'GuestFormChinese', 'GuestFormKorean',
        'LogoID',
        'RegistrationOpen', 'RegistrationShortName',
        'RegistrationModel', 'CompFullExpoDefault', 'CompProfTutorialDefault',
        'CompProfNoTutorialDefault', 'CompExpoOnlyDefault', 'CompStaffDefault',
    ];

    /**
     * Lock rule:
     *   - IsClosed = 1 (forced closed), OR
     *   - IsClosed IS NULL AND EndDate IS NOT NULL AND today > EndDate + 7 days.
     * IsClosed = 0 = forced open (suppresses auto-lock).
     */
    public function isLocked(int $eventId): bool
    {
        $row = $this->select('IsClosed, EndDate')->find($eventId);
        if (!$row) return false;
        $isClosed = $row['IsClosed'];
        if ((int) $isClosed === 1) return true;
        if ($isClosed === null || $isClosed === '') {
            $end = $row['EndDate'] ?? null;
            if (!$end) return false;
            $endTs = strtotime((string) $end);
            if ($endTs === false) return false;
            return time() > ($endTs + 7 * 86400);
        }
        return false;
    }

    /**
     * Exhibitors (portal coordinators, guest-list managers, public guest
     * registration) may use an event only when it is not closed AND its
     * Exhibitor Portal is switched on. Missing column => treated as open.
     */
    public function exhibitorAccessible(?int $eventId): bool
    {
        if (!$eventId) return false;
        if ($this->isLocked($eventId)) return false;
        try {
            $r = $this->db->table('events')->select('ExhibitorPortalOpen')
                ->where('EventID', $eventId)->get()->getRowArray();
            return $r ? ((int) ($r['ExhibitorPortalOpen'] ?? 0) === 1) : false;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** 'event_closed' or 'portal_closed' — why exhibitors are blocked. */
    public function exhibitorBlockReason(?int $eventId): string
    {
        return ($eventId && $this->isLocked($eventId)) ? 'event_closed' : 'portal_closed';
    }

    /** Returns all currently-locked event IDs (for scope checks). */
    public function lockedEventIds(): array
    {
        $cutoff = date('Y-m-d', time() - 7 * 86400);
        $rows = $this->builder()
            ->select('EventID')
            ->groupStart()
                ->where('IsClosed', 1)
                ->orGroupStart()
                    ->where('IsClosed', null)
                    ->where('EndDate IS NOT NULL', null, false)
                    ->where('EndDate <', $cutoff)
                ->groupEnd()
            ->groupEnd()
            ->get()->getResultArray();
        return array_map(fn($r) => (int) $r['EventID'], $rows);
    }

    /**
     * Event Manager for a given event year (events.EventManagerID).
     * Used to gate guest-list admin actions (token rotation, Related edits,
     * restoring soft-deleted guests, viewing removed rows).
     */
    public function managerUserIdForYear(int $year): ?int
    {
        if ($year <= 0) return null;
        $row = $this->select('EventManagerID')->where('Year', $year)->first();
        $id  = (int) ($row['EventManagerID'] ?? 0);
        return $id > 0 ? $id : null;
    }

    /** True when $userId is the event manager for $year. */
    public function isEventManagerForYear(int $userId, int $year): bool
    {
        $managerId = $this->managerUserIdForYear($year);
        return $managerId !== null && $managerId === $userId;
    }

    /**
     * EventIDs the user runs as event manager or general chair.
     * Event chairs are excluded: they only handle the program.
     *
     * @return int[]
     */
    public function managedEventIds(int $userId): array
    {
        if ($userId <= 0) return [];
        $rows = $this->select('EventID')
            ->groupStart()
                ->where('EventManagerID', $userId)
                ->orWhere('GeneralChairID', $userId)
            ->groupEnd()
            ->get()->getResultArray();
        return array_map(fn($r) => (int) $r['EventID'], $rows);
    }

    /** True when $userId is the event manager or general chair of $eventId. */
    public function isEventManagerForEvent(int $userId, int $eventId): bool
    {
        if ($userId <= 0 || $eventId <= 0) return false;
        $row = $this->select('EventManagerID, GeneralChairID')->find($eventId);
        if (!$row) return false;
        return (int) ($row['EventManagerID'] ?? 0) === $userId
            || (int) ($row['GeneralChairID'] ?? 0) === $userId;
    }

    /**
     * EventIDs where the user is the Graphic Designer (read-only exhibitor
     * access). Returns [] if the column has not been added yet.
     *
     * @return int[]
     */
    public function designedEventIds(int $userId): array
    {
        if ($userId <= 0) return [];
        try {
            if (!$this->db->fieldExists('GraphicDesignerID', 'events')) return [];
            $rows = $this->select('EventID')->where('GraphicDesignerID', $userId)->get()->getResultArray();
            return array_map(fn($r) => (int) $r['EventID'], $rows);
        } catch (\Throwable $e) {
            log_message('error', '[events] designer lookup failed: ' . $e->getMessage());
            return [];
        }
    }
}
