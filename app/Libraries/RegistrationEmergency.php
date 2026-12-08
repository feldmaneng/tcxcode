<?php
namespace App\Libraries;
use App\Models\EventModel;
use Config\Database;

/** Emergency contacts are stored ONLY on guests, not in CRM, order snapshots or audit bodies. */
class RegistrationEmergency
{
    public static function eventClosed(array $event, ?int $now = null): bool
    {
        $closed = $event['IsClosed'] ?? null;
        if ((int) $closed === 1) return true;
        if ($closed !== null && $closed !== '') return false;
        $end = strtotime((string) ($event['EndDate'] ?? ''));
        return $end !== false && ($now ?? time()) > $end + 7 * 86400;
    }
    public static function detailsVisible(bool $staff, bool $attendee): bool { return $staff || $attendee; }
    public static function purgeEvent(int $eventId): void
    {
        $db = Database::connect('registration');
        if (!$db->fieldExists('EmergencyContactName', 'guests')) return;
        $ids = array_column($db->table('companyguestlists')->select('CompanyID')->where('EventID', $eventId)->get()->getResultArray(), 'CompanyID');
        if ($ids) $db->table('guests')->whereIn('InvitedByCompanyID', $ids)->update(['EmergencyContactName' => null, 'EmergencyContactPhone' => null]);
    }
    public static function purgeClosed(): int
    {
        $events = (new EventModel())->select('EventID,IsClosed,EndDate')->findAll(); $count = 0;
        foreach ($events as $event) if (self::eventClosed($event)) { self::purgeEvent((int) $event['EventID']); $count++; }
        return $count;
    }
    /** Never return values after closure, even if the scheduled cleanup has not run yet. */
    public static function read(array $guest, int $eventId): array
    {
        if ((new EventModel())->isLocked($eventId)) { self::purgeEvent($eventId); return ['name' => '', 'phone' => '', 'provided' => false, 'closed' => true]; }
        $name = (string) ($guest['EmergencyContactName'] ?? ''); $phone = (string) ($guest['EmergencyContactPhone'] ?? '');
        return ['name' => $name, 'phone' => $phone, 'provided' => $name !== '' && $phone !== '', 'closed' => false];
    }
}
