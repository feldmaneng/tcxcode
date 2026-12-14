<?php
namespace App\Controllers\Api\V1;

use App\Libraries\ApiAuthContext;
use App\Libraries\ContactUserProvisioner;
use App\Libraries\ModuleAccess;
use App\Models\EventModel;
use App\Models\ExpoDirectoryCoordinatorModel;
use App\Models\ExpoDirectoryModel;
use App\Models\ExpoDirectoryTagModel;
use App\Models\ExpoTagModel;
use App\Models\UserModuleModel;

/**
 * Exhibitor directory (expodirectory) — one row per company per event.
 *
 * DATABASES
 *   expodirectory + expodirectory_coordinators -> `registration` group
 *                                                 (bitswork_registration)
 *   events / contacts / companies              -> default (conference) group
 *   users / modules                            -> `control` group
 *
 * Because those live in different databases, NOTHING here joins across groups.
 * Event names and coordinator names/emails are fetched with a second query and
 * merged in PHP.
 *
 * Access:
 *   - module 'admin' or 'expo'  → full CRUD across all exhibitors.
 *   - assigned coordinator      → read/write their own rows on open events
 *                                 (implicit; no module grant needed).
 *   - everyone else             → 403.
 */
class ExpoDirectoryController extends BaseApiController
{
    private const FIELD_MAP = [
        'id'                  => 'EntryID',
        'secret_key'          => 'SecretKey',
        'year'                => 'Year',
        'event'               => 'Event',
        'event_id'            => 'EventID',
        'status'              => 'Status',
        'company_id'          => 'CompanyID',
        'company_name'        => 'CompanyName',
        'directory_name'      => 'DirectoryName',
        'sample_entry'        => 'SampleEntry',
        'line1'               => 'Line1',
        'line2'               => 'Line2',
        'line3'               => 'Line3',
        'line4'               => 'Line4',
        'line5'               => 'Line5',
        'line6'               => 'Line6',
        'description'         => 'Description',
        'url'                 => 'URL',
        'logo_file'           => 'LogoFile',
        'upload'              => 'Upload',
        'expo_application'    => 'EXPOApplication',
        'registration_date'   => 'RegistrationDate',
        'booth_number'        => 'BoothNumber',
        'booth_type'          => 'BoothType',
        'staff_quantity'      => 'StaffQuantity',
        'prof_tutorial_quantity'    => 'ProfTutorialQuantity',
        'prof_no_tutorial_quantity' => 'ProfNoTutorialQuantity',
        'expo_only_quantity'        => 'ExpoOnlyQuantity',
        'staff_reg_code'      => 'StaffRegCode',
        'attendee_code'       => 'AttendeeCode',
        'contact_id'          => 'ContactID',
        'contact_given_name'  => 'ContactGivenName',
        'contact_family_name' => 'ContactFamilyName',
        'contact_email'       => 'ContactEmail',
        'cc_email'            => 'CCEmail',
        'notes'               => 'Notes',
        'company_guest_lists_id' => 'CompanyGuestListsID',
        'deleted_at'          => 'DeletedAt',
        'approved_by'         => 'ApprovedBy',
        'approved_at'         => 'ApprovedAt',
        'payment_status'      => 'PaymentStatus',
    ];

    /** Never writable through the API. */
    private const READONLY_API_FIELDS = ['id', 'secret_key', 'deleted_at', 'approved_by', 'approved_at'];

    /** Only admins / expo-module users may change these. */
    private const PRIVILEGED_API_FIELDS = ['status', 'notes', 'booth_number', 'booth_type', 'staff_quantity', 'prof_tutorial_quantity', 'prof_no_tutorial_quantity', 'expo_only_quantity', 'staff_reg_code', 'attendee_code', 'event_id', 'year', 'event', 'company_guest_lists_id', 'payment_status'];

    /** Listing fields a coordinator may only edit while the listing is a Draft. */
    private const LISTING_API_FIELDS = [
        'company_name', 'directory_name', 'sample_entry', 'description', 'url', 'logo_file',
        'line1', 'line2', 'line3', 'line4', 'line5', 'line6',
    ];

    private const INT_FIELDS = ['id', 'year', 'event_id', 'company_id', 'staff_quantity', 'prof_tutorial_quantity', 'prof_no_tutorial_quantity', 'expo_only_quantity', 'contact_id', 'company_guest_lists_id', 'approved_by'];

    private const SORTABLE = ['company_name', 'directory_name', 'status', 'booth_number', 'year'];

    // ---------------------------------------------------------------- mapping

    private function dbToApi(array $row): array
    {
        $out = [];
        foreach (self::FIELD_MAP as $api => $db) {
            if (array_key_exists($db, $row)) $out[$api] = $row[$db];
        }
        foreach (self::INT_FIELDS as $k) {
            if (array_key_exists($k, $out) && $out[$k] !== null && $out[$k] !== '') $out[$k] = (int) $out[$k];
        }
        if (array_key_exists('Updated', $row)) $out['updated'] = $row['Updated'];
        $out['deleted'] = !empty($row['DeletedAt']) ? 1 : 0;
        return $out;
    }

    private function apiToDb(array $payload, bool $privileged): array
    {
        $out = [];
        foreach ($payload as $k => $v) {
            if (in_array($k, self::READONLY_API_FIELDS, true)) continue;
            if (!$privileged && in_array($k, self::PRIVILEGED_API_FIELDS, true)) continue;
            if (!isset(self::FIELD_MAP[$k])) continue;
            if ($k === 'description' && is_string($v)) $v = mb_substr($v, 0, 330);
            if ($k === 'payment_status') { $v = is_string($v) ? strtolower(trim($v)) : ''; $v = in_array($v, ExpoDirectoryModel::PAYMENT_STATUSES, true) ? $v : null; }
            $out[self::FIELD_MAP[$k]] = $v;
        }
        return $out;
    }

    // ------------------------------------------------------------------ auth

    private function actorId(): ?int
    {
        return ApiAuthContext::actingUserId();
    }

    /** ContactID of the acting user (control DB), 0 when unlinked. */
    private function actorContactId(int $userId): int
    {
        try {
            $row = db_connect('control')->table('users')->select('ContactID')
                ->where('UserID', $userId)->get()->getRowArray();
            return (int) ($row['ContactID'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Admin or holder of the `expo` module = full CRUD. */
    private function isPrivileged(int $userId): bool
    {
        $codes = ModuleAccess::codesForUser($userId);
        if (in_array('admin', $codes, true)) return true;
        // An implicit `expo` grant (coordinator) must NOT confer full CRUD, so
        // check the explicit user_modules rows for `expo`.
        return (new UserModuleModel())->userHasModule($userId, 'expo');
    }

    /**
     * @return array{0:?int,1:bool,2:int} [userId, privileged, contactId]
     *         userId null = trusted service-to-service call.
     */
    private function actorContext(): array
    {
        $userId = $this->actorId();
        if ($userId === null) return [null, true, 0];
        return [$userId, $this->isPrivileged($userId), $this->actorContactId($userId)];
    }

    /** @var array<int,int[]>|null cache of managed EventIDs per user */
    private ?array $managedEventIdCache = null;

    /**
     * EventIDs where the user is the event manager or the general chair.
     * Event chairs are deliberately excluded: they only handle the program.
     *
     * @return int[]
     */
    private function managedEventIds(int $userId): array
    {
        if (isset($this->managedEventIdCache[$userId])) return $this->managedEventIdCache[$userId];
        $ids = [];
        try {
            $rows = (new EventModel())->select('EventID')
                ->groupStart()
                    ->where('EventManagerID', $userId)
                    ->orWhere('GeneralChairID', $userId)
                ->groupEnd()
                ->get()->getResultArray();
            foreach ($rows as $r) $ids[] = (int) $r['EventID'];
        } catch (\Throwable $e) {
            log_message('error', '[expo] managed events lookup failed: ' . $e->getMessage());
        }
        $this->managedEventIdCache[$userId] = $ids;
        return $ids;
    }

    /** Full rights when globally privileged or responsible for this event. */
    private function privilegedForEvent(int $userId, ?int $eventId): bool
    {
        if ($this->isPrivileged($userId)) return true;
        if (!$eventId) return false;
        return in_array((int) $eventId, $this->managedEventIds($userId), true);
    }

    /**
     * Like actorContext(), but privilege is also granted to the event manager
     * / general chair of the event this entry belongs to.
     *
     * @return array{0:?int,1:bool,2:int}
     */
    private function actorContextForEntry(int $entryId): array
    {
        [$userId, $privileged, $contactId] = $this->actorContext();
        if ($userId === null || $privileged) return [$userId, $privileged, $contactId];
        $row = (new ExpoDirectoryModel())->select('EventID')->find($entryId);
        $eventId = ($row['EventID'] ?? null) === null ? null : (int) $row['EventID'];
        return [$userId, $this->privilegedForEvent($userId, $eventId), $contactId];
    }


    /** @var array<int,int[]> */
    private array $designedEventIdCache = [];

    /** EventIDs where the user is the Graphic Designer (read-only access). */
    private function designedEventIds(int $userId): array
    {
        if (!isset($this->designedEventIdCache[$userId])) {
            $this->designedEventIdCache[$userId] = (new EventModel())->designedEventIds($userId);
        }
        return $this->designedEventIdCache[$userId];
    }

    /**
     * Exhibitors (coordinators) may use an event's portal only when the event
     * is not closed AND the admin has opened the Exhibitor Portal. If the
     * ExhibitorPortalOpen column doesn't exist yet, the portal counts as open.
     */
    private array $portalOpenCache = [];
    private function exhibitorAccessible(?int $eventId): bool
    {
        if (!$eventId) return false;
        return $this->portalOpenCache[$eventId] ??= (new EventModel())->exhibitorAccessible($eventId);
    }

    /** 403 reason for a coordinator blocked from an event. */
    private function exhibitorBlockReason(?int $eventId): string
    {
        return (new EventModel())->exhibitorBlockReason($eventId);
    }

    private function eventIsOpen(?int $eventId): bool
    {
        if (!$eventId) return false;
        try {
            return !(new EventModel())->isLocked($eventId);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // -------------------------------------------------------------- hydration

    /** @param array<int,array> $rows api-shaped rows */
    private function hydrate(array $rows): array
    {
        if (!$rows) return $rows;

        $entryIds = array_values(array_filter(array_map(fn($r) => (int) ($r['id'] ?? 0), $rows)));
        $coordsByEntry = (new ExpoDirectoryCoordinatorModel())->forEntries($entryIds);

        // Collect all contact ids across coordinators (conference DB lookup).
        $contactIds = [];
        foreach ($coordsByEntry as $list) {
            foreach ($list as $c) $contactIds[(int) $c['ContactID']] = true;
        }
        $contacts = $this->contactsById(array_keys($contactIds));

        $eventIds = [];
        foreach ($rows as $r) { if (!empty($r['event_id'])) $eventIds[(int) $r['event_id']] = true; }
        $events = $this->eventsById(array_keys($eventIds));

        $tagIdsByEntry = (new ExpoDirectoryTagModel())->tagIdsForEntries($entryIds);
        $tagsById = [];
        foreach ((new ExpoTagModel())->allSorted(false) as $t) {
            $tagsById[(int) $t['TagID']] = [
                'id'       => (int) $t['TagID'],
                'name'     => (string) $t['Name'],
                'category' => (string) ($t['Category'] ?? 'sponsorship'),
                'sort'     => (int) ($t['Sort'] ?? 0),
                'active'   => (int) ($t['Active'] ?? 1),
            ];
        }

        $approverIds = [];
        foreach ($rows as $r) { if (!empty($r['approved_by'])) $approverIds[(int) $r['approved_by']] = true; }
        $approvers = $this->userNamesById(array_keys($approverIds));

        foreach ($rows as &$r) {
            $id = (int) ($r['id'] ?? 0);
            $r['coordinators'] = array_values(array_map(function (array $c) use ($contacts) {
                $cid = (int) $c['ContactID'];
                $ct  = $contacts[$cid] ?? null;
                return [
                    'contact_id'  => $cid,
                    'given_name'  => $ct['GivenName'] ?? null,
                    'family_name' => $ct['FamilyName'] ?? null,
                    'nickname'    => $ct['Nickname'] ?? null,
                    'email'       => $ct['Email'] ?? null,
                    'is_primary'  => (int) ($c['IsPrimary'] ?? 0),
                ];
            }, $coordsByEntry[$id] ?? []));

            $r['tags'] = array_values(array_filter(array_map(
                fn(int $tid) => $tagsById[$tid] ?? null,
                $tagIdsByEntry[$id] ?? []
            )));

            $r['approved_by_name'] = $approvers[(int) ($r['approved_by'] ?? 0)] ?? null;

            $ev = $events[(int) ($r['event_id'] ?? 0)] ?? null;
            $r['event_name'] = $ev['Name'] ?? null;
            $r['event_year'] = isset($ev['Year']) ? (int) $ev['Year'] : null;
        }
        unset($r);
        return $rows;
    }

    /** Display names for control-DB users. @param int[] $ids @return array<int,string> */
    private function userNamesById(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        $out = [];
        try {
            $rows = db_connect('control')->table('users')
                ->select('UserID, GivenName, FamilyName, UserName')
                ->whereIn('UserID', $ids)->get()->getResultArray();
            foreach ($rows as $u) {
                $name = trim(((string) ($u['GivenName'] ?? '')) . ' ' . ((string) ($u['FamilyName'] ?? '')));
                $out[(int) $u['UserID']] = $name !== '' ? $name : (string) ($u['UserName'] ?? '');
            }
        } catch (\Throwable $e) {
            log_message('error', '[expo] approver hydration failed: ' . $e->getMessage());
        }
        return $out;
    }

    /** @param int[] $ids @return array<int,array> keyed by ContactID */
    private function contactsById(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        try {
            $rows = db_connect()->table('contacts')
                ->select('ContactID, GivenName, FamilyName, Nickname, Email')
                ->whereIn('ContactID', $ids)->get()->getResultArray();
        } catch (\Throwable $e) {
            // Older schemas may not have Nickname.
            try {
                $rows = db_connect()->table('contacts')
                    ->select('ContactID, GivenName, FamilyName, Email')
                    ->whereIn('ContactID', $ids)->get()->getResultArray();
            } catch (\Throwable $e2) {
                log_message('error', '[expo] contact hydration failed: ' . $e2->getMessage());
                return [];
            }
        }
        $out = [];
        foreach ($rows as $r) $out[(int) $r['ContactID']] = $r;
        return $out;
    }

    /** @param int[] $ids @return array<int,array> keyed by EventID */
    private function eventsById(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        try {
            $rows = db_connect()->table('events')
                ->select('EventID, Year, Name, IsClosed, EndDate, GuestListEnabled, RegistrationModel, CompFullExpoDefault, CompProfTutorialDefault, CompProfNoTutorialDefault, CompExpoOnlyDefault, CompStaffDefault')
                ->whereIn('EventID', $ids)->get()->getResultArray();
        } catch (\Throwable $e0) {
          try {
            $rows = db_connect()->table('events')
                ->select('EventID, Year, Name, IsClosed, EndDate, GuestListEnabled')
                ->whereIn('EventID', $ids)->get()->getResultArray();
          } catch (\Throwable $e) {
            // Older schemas may not have GuestListEnabled.
            try {
                $rows = db_connect()->table('events')
                    ->select('EventID, Year, Name, IsClosed, EndDate')
                    ->whereIn('EventID', $ids)->get()->getResultArray();
            } catch (\Throwable $e2) {
                return [];
            }
          }
        }

        $out = [];
        foreach ($rows as $r) $out[(int) $r['EventID']] = $r;
        return $out;
    }

    // ------------------------------------------------------------------ CRUD

    /** GET /api/v1/expo-directory */
    public function index()
    {
        [$userId, $privileged, $contactId] = $this->actorContext();
        $eventId = (int) ($this->request->getGet('event_id') ?? 0);

        // Event managers / general chairs get full rights on their own events.
        // Graphic designers get read-only visibility of every entry on theirs.
        $managedEventIds = [];
        $isDesigner = false;
        if ($userId !== null && !$privileged) {
            $managedEventIds = $this->managedEventIds($userId);
            if ($eventId > 0 && in_array($eventId, $managedEventIds, true)) {
                $privileged = true;
                $managedEventIds = [];
            } else {
                $designed = $this->designedEventIds($userId);
                if ($eventId > 0 && in_array($eventId, $designed, true)) {
                    $isDesigner = true;
                } else {
                    $managedEventIds = array_values(array_unique(array_merge($managedEventIds, $designed)));
                }
            }
        }

        $ownIds = null;
        if ($userId !== null && !$privileged && !$isDesigner) {
            $ownIds = (new ExpoDirectoryCoordinatorModel())->entryIdsForContact($contactId);
            if ($ownIds) {
                $rows = (new ExpoDirectoryModel())->builder()->select('EntryID, EventID')
                    ->whereIn('EntryID', $ownIds)->get()->getResultArray();
                $ownIds = [];
                foreach ($rows as $r) {
                    if ($this->exhibitorAccessible($r['EventID'] === null ? null : (int) $r['EventID'])) {
                        $ownIds[] = (int) $r['EntryID'];
                    }
                }
            }
            if (!$ownIds && !$managedEventIds) {
                return $this->response->setJSON(['data' => [], 'page' => 1, 'per_page' => 0, 'total' => 0]);
            }
        }


        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = min(500, max(1, (int) ($this->request->getGet('per_page') ?? 200)));
        $sort    = (string) ($this->request->getGet('sort') ?? 'company_name');
        $desc    = str_starts_with($sort, '-');
        $sortKey = ltrim($sort, '-');
        if (!in_array($sortKey, self::SORTABLE, true)) $sortKey = 'company_name';

        $model   = new ExpoDirectoryModel();
        $builder = $model->builder();

        if ($ownIds !== null) {
            if ($managedEventIds) {
                $builder->groupStart();
                if ($ownIds) $builder->whereIn('EntryID', $ownIds);
                $builder->orWhereIn('EventID', $managedEventIds);
                $builder->groupEnd();
            } else {
                $builder->whereIn('EntryID', $ownIds);
            }
        }

        // Removed entries are hidden unless a privileged caller asks for them.
        $includeDeleted = $privileged
            && in_array((string) ($this->request->getGet('include_deleted') ?? ''), ['1', 'true'], true);
        if (!$includeDeleted) $builder->where('DeletedAt', null);

        if ($eventId > 0) $builder->where('EventID', $eventId);


        $year = (int) ($this->request->getGet('year') ?? 0);
        if ($year > 0) $builder->where('Year', $year);

        $status = trim((string) ($this->request->getGet('status') ?? ''));
        if ($status !== '' && in_array($status, ExpoDirectoryModel::STATUSES, true)) {
            $builder->where('Status', $status);
        }

        $q = trim((string) ($this->request->getGet('q') ?? ''));
        if ($q !== '') {
            $builder->groupStart()
                ->like('CompanyName', $q)
                ->orLike('DirectoryName', $q)
                ->orLike('BoothNumber', $q)
                ->groupEnd();
        }

        $total = (clone $builder)->countAllResults(false);
        $rows  = $builder->orderBy(self::FIELD_MAP[$sortKey], $desc ? 'DESC' : 'ASC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()->getResultArray();

        $data = $this->hydrate(array_map(fn($r) => $this->dbToApi($r), $rows));
        if (!$privileged) $data = array_map(function ($d) { unset($d['payment_status']); return $d; }, $data);

        return $this->response->setJSON([
            'data' => $data, 'page' => $page, 'per_page' => $perPage, 'total' => $total,
            'is_privileged' => $privileged ? 1 : 0,
            'is_designer'   => $isDesigner ? 1 : 0,
        ]);
    }

    /**
     * GET /api/v1/expo-directory/event-counts
     *
     * Exhibitor counts grouped by EventID. The list endpoint is paginated, so
     * counting rows client-side under-reports whenever the directory holds more
     * rows than one page. Removed (soft-deleted) rows are always excluded.
     */
    public function eventCounts()
    {
        [$userId, $privileged, $contactId] = $this->actorContext();

        $builder = (new ExpoDirectoryModel())->builder();

        if ($userId !== null && !$privileged) {
            $managedEventIds = array_values(array_unique(array_merge(
                $this->managedEventIds($userId), $this->designedEventIds($userId))));
            $ownIds = (new ExpoDirectoryCoordinatorModel())->entryIdsForContact($contactId);
            if (!$ownIds && !$managedEventIds) {
                return $this->response->setJSON(['data' => [], 'unlinked' => 0, 'is_privileged' => 0]);
            }
            if ($managedEventIds) {
                $builder->groupStart();
                if ($ownIds) $builder->whereIn('EntryID', $ownIds);
                $builder->orWhereIn('EventID', $managedEventIds);
                $builder->groupEnd();
            } else {
                $builder->whereIn('EntryID', $ownIds);
            }
        }


        $rows = $builder->select('EventID, COUNT(*) AS n', false)
            ->where('DeletedAt', null)
            ->groupBy('EventID')
            ->get()->getResultArray();

        $out = [];
        $unlinked = 0;
        foreach ($rows as $r) {
            $eventId = (int) ($r['EventID'] ?? 0);
            $n       = (int) $r['n'];
            if ($eventId > 0) $out[] = ['event_id' => $eventId, 'count' => $n];
            else $unlinked += $n;
        }

        return $this->response->setJSON([
            'data'          => $out,
            'unlinked'      => $unlinked,
            'is_privileged' => $privileged ? 1 : 0,
        ]);
    }



    /** GET /api/v1/expo-directory/prior-entries?q=&exclude_event_id= */
    public function priorEntries()
    {
        [$userId, $privileged] = $this->actorContext();
        if ($userId !== null && !$privileged && !$this->managedEventIds($userId)) {
            return $this->jsonError(403, 'forbidden');
        }


        $q = trim((string) ($this->request->getGet('q') ?? ''));
        $builder = (new ExpoDirectoryModel())->builder()
            ->select('EntryID, Year, Event, EventID, CompanyName, DirectoryName, BoothNumber, BoothType, Description, Status')
            ->where('DeletedAt', null);
        if ($q !== '') {
            $builder->groupStart()->like('CompanyName', $q)->orLike('DirectoryName', $q)->groupEnd();
        }
        $excludeEvent = (int) ($this->request->getGet('exclude_event_id') ?? 0);
        if ($excludeEvent > 0) $builder->where('(EventID IS NULL OR EventID <> ' . $excludeEvent . ')', null, false);

        $rows = $builder->orderBy('Year', 'DESC')->orderBy('CompanyName', 'ASC')->limit(50)->get()->getResultArray();

        return $this->response->setJSON([
            'data' => array_map(function (array $r) {
                $d = (string) ($r['Description'] ?? '');
                return [
                    'id'             => (int) $r['EntryID'],
                    'year'           => (int) $r['Year'],
                    'event'          => $r['Event'],
                    'event_id'       => $r['EventID'] === null ? null : (int) $r['EventID'],
                    'company_name'   => $r['CompanyName'],
                    'directory_name' => $r['DirectoryName'],
                    'booth_number'   => $r['BoothNumber'] ?? null,
                    'booth_type'     => $r['BoothType'] ?? null,
                    'status'         => $r['Status'],
                    'description'    => mb_substr($d, 0, 140),
                ];
            }, $rows),
        ]);
    }

    // ------------------------------------------------------------ history

    /**
     * History views are restricted to event planners (explicit `expo` module),
     * admins, and the chairs/managers of the relevant event. Exhibitor
     * coordinators never see history.
     *
     * $eventId null = company-scoped history; then the chair/manager check
     * passes when the user holds a chair/manager role on ANY event.
     */
    private function canViewHistory(int $userId, ?int $eventId): bool
    {
        if ($this->isPrivileged($userId)) return true;
        $ev = new EventModel();
        if ($eventId !== null && $eventId > 0) {
            // Event chairs are excluded: they only handle the program.
            $row = $ev->select('EventManagerID, GeneralChairID')->find($eventId);
            if (!$row) return false;
            foreach ($row as $col => $val) {
                if ((int) $val === $userId) return true;
            }
            return false;
        }
        // Company-scoped: any event-manager / general-chair role counts.
        $rows = $ev->select('EventID')
            ->groupStart()
                ->where('EventManagerID', $userId)
                ->orWhere('GeneralChairID', $userId)
            ->groupEnd()
            ->limit(1)->get()->getResultArray();
        return !empty($rows);
    }

    /** Shape one expodirectory row for history output. */
    private function historyRow(array $r, array $tagsByEntry, array $events): array
    {
        $eventId = $r['EventID'] === null ? null : (int) $r['EventID'];
        $ev = $eventId ? ($events[$eventId] ?? null) : null;
        return [
            'entry_id'     => (int) $r['EntryID'],
            'company_id'   => $r['CompanyID'] === null ? null : (int) $r['CompanyID'],
            'company_name' => $r['CompanyName'],
            'year'         => (int) $r['Year'],
            'event'        => $r['Event'],
            'event_id'     => $eventId,
            'event_name'   => $ev['Name'] ?? null,
            'booth_number' => $r['BoothNumber'] ?? null,
            'booth_type'   => $r['BoothType'] ?? null,
            'status'       => $r['Status'],
            'tags'         => $tagsByEntry[(int) $r['EntryID']] ?? [],
        ];
    }

    /** Batch tag hydration for history rows: {entryId: [{id,name,category}]} */
    private function historyTags(array $entryIds): array
    {
        $entryIds = array_values(array_filter(array_map('intval', $entryIds)));
        if (!$entryIds) return [];
        $tagIdsByEntry = (new ExpoDirectoryTagModel())->tagIdsForEntries($entryIds);
        $allIds = [];
        foreach ($tagIdsByEntry as $ids) foreach ($ids as $tid) $allIds[$tid] = true;
        if (!$allIds) return [];
        $tagsById = [];
        foreach ((new ExpoTagModel())->allSorted(false) as $t) {
            $id = (int) $t['TagID'];
            if (!isset($allIds[$id])) continue;
            $tagsById[$id] = ['id' => $id, 'name' => (string) $t['Name'], 'category' => (string) ($t['Category'] ?? 'sponsorship')];
        }
        $out = [];
        foreach ($tagIdsByEntry as $entryId => $ids) {
            $out[$entryId] = array_values(array_filter(array_map(fn($tid) => $tagsById[$tid] ?? null, $ids)));
        }
        return $out;
    }

    /** GET /api/v1/expo-directory/history/(:num) — exhibiting history for one company + its corporate family. */
    public function history($companyId = null)
    {
        [$userId, $privileged] = $this->actorContext();
        if ($userId !== null && !$this->canViewHistory($userId, null)) {
            return $this->jsonError(403, 'forbidden');
        }
        $companyId = (int) $companyId;
        if ($companyId <= 0) return $this->jsonError(400, 'invalid_company_id');

        $family = \App\Libraries\CompanyFamily::familyIds($companyId);
        if (!$family) $family = [$companyId];

        $rows = (new ExpoDirectoryModel())->builder()
            ->select('EntryID, CompanyID, CompanyName, Year, Event, EventID, BoothNumber, BoothType, Status')
            ->whereIn('CompanyID', $family)
            ->where('DeletedAt', null)
            ->orderBy('Year', 'DESC')->orderBy('CompanyName', 'ASC')
            ->get()->getResultArray();

        $eventIds = array_values(array_filter(array_unique(array_map(fn($r) => (int) ($r['EventID'] ?? 0), $rows))));
        $events = $this->eventsById($eventIds);
        $tagsByEntry = $this->historyTags(array_map(fn($r) => (int) $r['EntryID'], $rows));

        $self = [];
        $related = [];
        foreach ($rows as $r) {
            $out = $this->historyRow($r, $tagsByEntry, $events);
            if ((int) $r['CompanyID'] === $companyId) $self[] = $out;
            else $related[] = $out;
        }

        return $this->response->setJSON([
            'data' => [
                'company_id' => $companyId,
                'family_ids' => $family,
                'self'       => $self,
                'related'    => $related,
            ],
        ]);
    }

    /** GET /api/v1/expo-directory/history-report?event_id= — per-exhibitor history for one event. Privileged. */
    public function eventHistoryReport()
    {
        [$userId, $privileged] = $this->actorContext();
        $eventId = (int) ($this->request->getGet('event_id') ?? 0);
        if ($eventId <= 0) return $this->jsonError(400, 'invalid_event_id');
        if ($userId !== null && !$this->canViewHistory($userId, $eventId)) {
            return $this->jsonError(403, 'forbidden');
        }

        $entries = (new ExpoDirectoryModel())->builder()
            ->select('EntryID, CompanyID, CompanyName')
            ->where('EventID', $eventId)
            ->where('DeletedAt', null)
            ->orderBy('CompanyName', 'ASC')
            ->get()->getResultArray();

        // Resolve family ids per company, then fetch all family history rows in
        // one query. Family lookups are level-batched (CompanyFamily), not per row.
        $familyByCompany = [];
        $allFamily = [];
        foreach ($entries as $e) {
            $cid = (int) ($e['CompanyID'] ?? 0);
            if ($cid <= 0) { $familyByCompany[$cid] = []; continue; }
            if (!isset($familyByCompany[$cid])) {
                $familyByCompany[$cid] = \App\Libraries\CompanyFamily::familyIds($cid);
            }
            foreach ($familyByCompany[$cid] as $f) $allFamily[$f] = true;
        }

        $rows = [];
        if ($allFamily) {
            $rows = (new ExpoDirectoryModel())->builder()
                ->select('EntryID, CompanyID, CompanyName, Year, Event, EventID, BoothNumber, BoothType, Status')
                ->whereIn('CompanyID', array_keys($allFamily))
                ->where('DeletedAt', null)
                ->where('(EventID IS NULL OR EventID <> ' . $eventId . ')', null, false)
                ->orderBy('Year', 'DESC')
                ->get()->getResultArray();
        }
        $eventIds = array_values(array_filter(array_unique(array_map(fn($r) => (int) ($r['EventID'] ?? 0), $rows))));
        $events = $this->eventsById($eventIds);
        $tagsByEntry = $this->historyTags(array_map(fn($r) => (int) $r['EntryID'], $rows));

        // Group history rows per exhibiting company of this event.
        $historyByCompany = [];
        foreach ($familyByCompany as $cid => $family) {
            $historyByCompany[$cid] = [];
        }
        $lookup = []; // company_id => [entry company ids in this event]
        foreach ($entries as $e) {
            $cid = (int) ($e['CompanyID'] ?? 0);
            $lookup[$cid][] = (int) $e['EntryID'];
        }
        foreach ($rows as $r) {
            $rowCompany = (int) ($r['CompanyID'] ?? 0);
            foreach ($familyByCompany as $cid => $family) {
                if ($cid > 0 && in_array($rowCompany, $family, true)) {
                    $out = $this->historyRow($r, $tagsByEntry, $events);
                    $out['is_self'] = $rowCompany === $cid ? 1 : 0;
                    $historyByCompany[$cid][] = $out;
                }
            }
        }

        $report = [];
        foreach ($entries as $e) {
            $cid = (int) ($e['CompanyID'] ?? 0);
            $hist = $historyByCompany[$cid] ?? [];
            $years = array_values(array_unique(array_map(fn($h) => (int) $h['year'], $hist)));
            rsort($years);
            $tags = [];
            foreach ($hist as $h) {
                foreach ($h['tags'] as $t) $tags[$t['id']] = $t;
            }
            $report[] = [
                'entry_id'         => (int) $e['EntryID'],
                'company_id'       => $cid > 0 ? $cid : null,
                'company_name'     => $e['CompanyName'],
                'prior_events'     => count($years),
                'first_year'       => $years ? (int) min($years) : null,
                'last_year'        => $years ? (int) max($years) : null,
                'related_entries'  => count(array_filter($hist, fn($h) => $h['is_self'] === 0)),
                'tags'             => array_values($tags),
                'history'          => $hist,
            ];
        }

        return $this->response->setJSON(['data' => $report]);
    }

    /** Fields compared by the directory changes report (api key => DB column). */
    private const CHANGE_FIELDS = [
        'company_name' => 'CompanyName',
        'line1'        => 'Line1',
        'line2'        => 'Line2',
        'line3'        => 'Line3',
        'line4'        => 'Line4',
        'line5'        => 'Line5',
        'line6'        => 'Line6',
        'description'  => 'Description',
        'url'          => 'URL',
        'logo_file'    => 'LogoFile',
        'booth_number' => 'BoothNumber',
        'booth_type'   => 'BoothType',
    ];

    private static function normCompare($v): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", (string) ($v ?? ''));
        return trim(preg_replace('/[ \t]+/', ' ', $s));
    }

    private static function normName($v): string
    {
        return strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) ($v ?? '')));
    }

    /**
     * GET /api/v1/expo-directory/changes-report?event_id=
     *
     * Compares each exhibitor's directory listing with the same company's
     * entry at the prior event of the same name (greatest Year below this one).
     * Visible to admins / expo planners, the event's manager or general chair,
     * and the event's graphic designer.
     */
    public function changesReport()
    {
        [$userId] = $this->actorContext();
        $eventId = (int) ($this->request->getGet('event_id') ?? 0);
        if ($eventId <= 0) return $this->jsonError(400, 'invalid_event_id');
        if ($userId !== null
            && !$this->privilegedForEvent($userId, $eventId)
            && !in_array($eventId, $this->designedEventIds($userId), true)) {
            return $this->jsonError(403, 'forbidden');
        }

        $events = new EventModel();
        $ev = $events->select('EventID, Name, Year')->find($eventId);
        if (!$ev) return $this->jsonError(404, 'event_not_found');

        $prior = null;
        if (!empty($ev['Name']) && !empty($ev['Year'])) {
            $prior = (new EventModel())->select('EventID, Name, Year')
                ->where('Name', $ev['Name'])
                ->where('Year <', (int) $ev['Year'])
                ->orderBy('Year', 'DESC')
                ->first();
        }

        $cols = 'EntryID, CompanyID, Status, SampleEntry, ' . implode(', ', array_values(self::CHANGE_FIELDS));
        $load = function (int $eid) use ($cols): array {
            return (new ExpoDirectoryModel())->builder()->select($cols)
                ->where('EventID', $eid)->where('DeletedAt', null)
                ->orderBy('CompanyName', 'ASC')->get()->getResultArray();
        };
        $current = $load($eventId);
        $previous = $prior ? $load((int) $prior['EventID']) : [];

        // Index prior rows by CompanyID, then by normalised company name.
        $byCompany = [];
        $byName = [];
        foreach ($previous as $i => $p) {
            $cid = (int) ($p['CompanyID'] ?? 0);
            if ($cid > 0 && !isset($byCompany[$cid])) $byCompany[$cid] = $i;
            $n = self::normName($p['CompanyName']);
            if ($n !== '' && !isset($byName[$n])) $byName[$n] = $i;
        }

        $shape = function (array $r): array {
            $out = [
                'entry_id'     => (int) $r['EntryID'],
                'company_id'   => $r['CompanyID'] === null ? null : (int) $r['CompanyID'],
                'status'       => $r['Status'],
                'sample_entry' => $r['SampleEntry'] ?? null,
            ];
            foreach (self::CHANGE_FIELDS as $api => $db) $out[$api] = $r[$db] ?? null;
            return $out;
        };

        $used = [];
        $rows = [];
        foreach ($current as $c) {
            $idx = null;
            $cid = (int) ($c['CompanyID'] ?? 0);
            if ($cid > 0 && isset($byCompany[$cid]) && !isset($used[$byCompany[$cid]])) $idx = $byCompany[$cid];
            if ($idx === null) {
                $n = self::normName($c['CompanyName']);
                if ($n !== '' && isset($byName[$n]) && !isset($used[$byName[$n]])) $idx = $byName[$n];
            }
            $changes = [];
            $priorShape = null;
            if ($idx !== null) {
                $used[$idx] = true;
                $p = $previous[$idx];
                $priorShape = $shape($p);
                foreach (self::CHANGE_FIELDS as $api => $db) {
                    if (self::normCompare($c[$db] ?? '') !== self::normCompare($p[$db] ?? '')) $changes[] = $api;
                }
            }
            $rows[] = [
                'current' => $shape($c),
                'prior'   => $priorShape,
                'changed' => $changes,
            ];
        }

        $notReturning = [];
        foreach ($previous as $i => $p) {
            if (!isset($used[$i])) $notReturning[] = $shape($p);
        }

        return $this->response->setJSON(['data' => [
            'event'         => ['id' => (int) $ev['EventID'], 'name' => $ev['Name'], 'year' => (int) $ev['Year']],
            'prior_event'   => $prior ? ['id' => (int) $prior['EventID'], 'name' => $prior['Name'], 'year' => (int) $prior['Year']] : null,
            'rows'          => $rows,
            'not_returning' => $notReturning,
        ]]);
    }

    /** GET /api/v1/expo-directory/{id} */
    public function show(int $id)
    {

        [$userId, $privileged, $contactId] = $this->actorContextForEntry($id);

        $row = (new ExpoDirectoryModel())->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!empty($row['DeletedAt']) && !$privileged) return $this->jsonError(409, 'entry_removed');

        $canWrite = $privileged;
        $isDesigner = false;
        $isCoordinator = false;
        if ($userId !== null && !$privileged) {
            $coords = new ExpoDirectoryCoordinatorModel();
            $rowEventId = $row['EventID'] === null ? null : (int) $row['EventID'];
            if ($coords->isCoordinator($contactId, $id)) {
                $isCoordinator = true;
                if (!$this->exhibitorAccessible($rowEventId)) {
                    return $this->jsonError(403, $this->exhibitorBlockReason($rowEventId));
                }
                $canWrite = true;
            } elseif ($rowEventId && in_array($rowEventId, $this->designedEventIds($userId), true)) {
                // Graphic designer: read-only.
                if (!empty($row['DeletedAt'])) return $this->jsonError(409, 'entry_removed');
                $isDesigner = true;
                $canWrite = false;
            } else {
                return $this->jsonError(403, 'forbidden');
            }
        }

        if ($userId !== null && $isCoordinator && !$isDesigner && (string) $this->request->getGet('track_access') === '1') {
            \App\Libraries\PortalAccess::record($userId, \App\Libraries\PortalAccess::EXHIBITOR_ENTRY, $id);
        }
        $data = $this->hydrate([$this->dbToApi($row)])[0];
        if (!$privileged) unset($data['payment_status']);
        return $this->response->setJSON([
            'data'          => $data,
            'can_write'     => $canWrite ? 1 : 0,
            'is_privileged' => $privileged ? 1 : 0,
            'is_designer'   => $isDesigner ? 1 : 0,
            'event_locked'  => $this->eventIsOpen($row['EventID'] === null ? null : (int) $row['EventID']) ? false : true,
            'guest_list_info' => $this->guestListPayload($row),
        ]);
    }

    /**
     * POST /api/v1/expo-directory
     * Body: { event_id, company_name?, company_id?, copy_from_entry_id? }
     */
    public function create()
    {
        [$userId, $privileged] = $this->actorContext();

        $payload = (array) $this->request->getJSON(true);
        $eventId = (int) ($payload['event_id'] ?? 0);
        if ($userId !== null && !$privileged) {
            $privileged = $this->privilegedForEvent($userId, $eventId ?: null);
            if (!$privileged) return $this->jsonError(403, 'forbidden');
        }

        if ($eventId <= 0) return $this->jsonError(422, 'validation_failed', ['required' => ['event_id']]);


        $event = $this->eventsById([$eventId])[$eventId] ?? null;
        if (!$event) return $this->jsonError(422, 'unknown_event');

        $model = new ExpoDirectoryModel();
        $insert = [
            'EventID'   => $eventId,
            'Year'      => (int) $event['Year'],
            'Event'     => (string) ($event['Name'] ?? ''),
            'Status'    => 'Draft',
            'SecretKey' => null,
        ];

        // A removed entry for the same company in this event is restored
        // rather than silently duplicated.
        $wantedName = trim((string) ($payload['company_name'] ?? ''));
        if ($wantedName !== '') {
            $removed = $this->findRemovedEntry($eventId, $wantedName);
            if ($removed) {
                return $this->jsonError(409, 'removed_entry_exists', [
                    'entry_id'     => (int) $removed['EntryID'],
                    'company_name' => $removed['CompanyName'],
                    'deleted_at'   => $removed['DeletedAt'],
                ]);
            }
        }

        $copyFrom = (int) ($payload['copy_from_entry_id'] ?? 0);
        $source   = null;
        if ($copyFrom > 0) {
            $source = $model->find($copyFrom);
            if (!$source) return $this->jsonError(422, 'copy_source_not_found');
            foreach (ExpoDirectoryModel::COPY_FIELDS as $f) {
                if (array_key_exists($f, $source)) $insert[$f] = $source[$f];
            }
        }

        // Explicit payload values win over copied ones.
        foreach ($this->apiToDb($payload, true) as $k => $v) {
            if (in_array($k, ['EntryID', 'SecretKey', 'Status', 'EventID', 'Year', 'Event'], true)) continue;
            $insert[$k] = $v;
        }

        if (trim((string) ($insert['CompanyName'] ?? '')) === '') {
            return $this->jsonError(422, 'validation_failed', ['required' => ['company_name']]);
        }

        // Link the exhibitor to the CRM company record. An explicit company_id
        // wins; otherwise resolve by exact name, and create a name-only company
        // when the caller asked for it (admins / event managers only).
        $companyId = (int) ($payload['company_id'] ?? 0);
        if ($companyId <= 0) {
            $name    = (string) $insert['CompanyName'];
            $matched = $this->findCompanyByName($name);
            if ($matched) {
                $companyId = (int) $matched['CompanyID'];
            } elseif (!empty($payload['create_company'])) {
                $companyId = $this->createCompanyByName($name);
                if ($companyId <= 0) return $this->jsonError(422, 'company_create_failed');
            }
        }
        if ($companyId > 0) $insert['CompanyID'] = $companyId;

        // Booth / registration data never carries forward.
        foreach (['BoothNumber', 'BoothType', 'StaffQuantity', 'ProfTutorialQuantity', 'ProfNoTutorialQuantity', 'ExpoOnlyQuantity', 'StaffRegCode', 'AttendeeCode', 'RegistrationDate', 'EXPOApplication', 'Upload', 'Notes'] as $f) {
            $insert[$f] = null;
        }

        $newId = (int) $model->insert($this->filterExisting($insert, 'expodirectory'), true);
        if ($newId <= 0) return $this->jsonError(500, 'insert_failed');

        // Carry coordinators forward from the source entry.
        if ($source) {
            $coords = new ExpoDirectoryCoordinatorModel();
            foreach ($coords->forEntry($copyFrom) as $c) {
                try {
                    $coords->insert([
                        'EntryID'   => $newId,
                        'ContactID' => (int) $c['ContactID'],
                        'IsPrimary' => (int) ($c['IsPrimary'] ?? 0),
                        'SortOrder' => (int) ($c['SortOrder'] ?? 0),
                    ]);
                } catch (\Throwable $e) {}
            }
        }

        // Attendee Paid events: every exhibitor gets its guest list right away.
        $this->autoCreateGuestList($newId, $event);

        $row  = $model->find($newId);
        $data = $this->hydrate([$this->dbToApi($row)])[0];
        return $this->response->setStatusCode(201)->setJSON(['data' => $data]);
    }

    // --------------------------------------------------------------- company

    /** Exact (case-insensitive) company match in the conference DB. */
    private function findCompanyByName(string $name): ?array
    {
        $name = trim($name);
        if ($name === '') return null;
        try {
            $db  = db_connect();
            $row = $db->table('company')->select('CompanyID, Name')
                ->where('LOWER(Name) = ' . $db->escape(mb_strtolower($name)), null, false)
                ->get()->getRowArray();
            return $row ?: null;
        } catch (\Throwable $e) {
            log_message('error', '[expo] company lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Creates a name-only company row; returns its id (0 on failure). */
    private function createCompanyByName(string $name): int
    {
        $name = trim($name);
        if ($name === '') return 0;
        try {
            $db = db_connect();
            $db->table('company')->insert(['Name' => mb_substr($name, 0, 100)]);
            return (int) $db->insertID();
        } catch (\Throwable $e) {
            log_message('error', '[expo] company create failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * GET /api/v1/expo-directory/company-search?q=
     * Name lookup for the "add exhibitor" dialog. Admin / event managers only,
     * so event managers do not need CRM rights to link a company.
     */
    public function companySearch()
    {
        [$userId, $privileged] = $this->actorContext();
        if ($userId !== null && !$privileged && !$this->managedEventIds($userId)) {
            return $this->jsonError(403, 'forbidden');
        }


        $q = trim((string) ($this->request->getGet('q') ?? ''));
        try {
            $builder = db_connect()->table('company')->select('CompanyID, Name, StandardName');
            if ($q !== '') $builder->like('Name', $q);
            $rows = $builder->orderBy('Name', 'ASC')->limit(20)->get()->getResultArray();
        } catch (\Throwable $e) {
            log_message('error', '[expo] company search failed: ' . $e->getMessage());
            $rows = [];
        }

        return $this->response->setJSON([
            'data' => array_map(fn($r) => [
                'id'            => (int) $r['CompanyID'],
                'name'          => (string) $r['Name'],
                'standard_name' => isset($r['StandardName']) ? (int) $r['StandardName'] : null,
            ], $rows),
        ]);
    }

    // ------------------------------------------------------------------ tags

    /** PUT /api/v1/expo-directory/{id}/tags  { tag_ids: number[] } */
    public function setTags(int $id)
    {
        [$userId, $privileged] = $this->actorContextForEntry($id);

        if ($userId !== null && !$privileged) return $this->jsonError(403, 'forbidden');

        $model = new ExpoDirectoryModel();
        $row   = $model->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!empty($row['DeletedAt'])) return $this->jsonError(409, 'entry_removed');

        $payload = (array) $this->request->getJSON(true);
        $tagIds  = array_values(array_filter(array_map('intval', (array) ($payload['tag_ids'] ?? []))));

        if ($tagIds) {
            $known = array_map(fn($t) => (int) $t['TagID'], (new ExpoTagModel())->allSorted(false));
            $tagIds = array_values(array_intersect($tagIds, $known));
        }
        (new ExpoDirectoryTagModel())->setForEntry($id, $tagIds, $userId);

        $data = $this->hydrate([$this->dbToApi($model->find($id))])[0];
        return $this->response->setJSON(['data' => $data]);
    }

    /** A soft-deleted entry for this event + company name, if any. */
    private function findRemovedEntry(int $eventId, string $companyName): ?array
    {
        if ($eventId <= 0 || trim($companyName) === '') return null;
        try {
            $model = new ExpoDirectoryModel();
            $lower = $model->db->escape(mb_strtolower(trim($companyName)));
            $row = $model->builder()
                ->where('EventID', $eventId)
                ->where('DeletedAt IS NOT NULL', null, false)
                ->groupStart()
                    ->where('LOWER(CompanyName) = ' . $lower, null, false)
                    ->orWhere('LOWER(DirectoryName) = ' . $lower, null, false)
                ->groupEnd()
                ->get()->getRowArray();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** PUT /api/v1/expo-directory/{id} */
    public function update(int $id)
    {
        [$userId, $privileged, $contactId] = $this->actorContextForEntry($id);

        $model = new ExpoDirectoryModel();
        $row   = $model->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!empty($row['DeletedAt'])) return $this->jsonError(409, 'entry_removed');

        if ($userId !== null && !$privileged) {
            if (!(new ExpoDirectoryCoordinatorModel())->isCoordinator($contactId, $id)) {
                return $this->jsonError(403, 'forbidden');
            }
            $evId = $row['EventID'] === null ? null : (int) $row['EventID'];
            if (!$this->exhibitorAccessible($evId)) {
                return $this->jsonError(403, $this->exhibitorBlockReason($evId));
            }
        }

        $payload = (array) $this->request->getJSON(true);
        $patch   = $this->apiToDb($payload, $privileged);

        $currentStatus = (string) ($row['Status'] ?? 'Draft');

        if (!$privileged && $userId !== null) {
            // A coordinator may only edit their listing while it is a Draft.
            if ($currentStatus !== 'Draft') {
                foreach (self::LISTING_API_FIELDS as $f) {
                    if (array_key_exists($f, $payload)) return $this->jsonError(409, 'listing_locked');
                }
            }
            // The single status change a coordinator can make: Draft → Approved.
            if (array_key_exists('status', $payload)) {
                $wanted = (string) $payload['status'];
                if ($wanted !== $currentStatus) {
                    if ($currentStatus !== 'Draft' || $wanted !== 'Approved') {
                        return $this->jsonError(403, 'status_change_forbidden');
                    }
                    $patch['Status']     = 'Approved';
                    $patch['ApprovedBy'] = $userId;
                    $patch['ApprovedAt'] = date('Y-m-d H:i:s');
                }
            }
        }

        if (isset($patch['Status']) && !in_array($patch['Status'], ExpoDirectoryModel::STATUSES, true)) {
            return $this->jsonError(422, 'validation_failed', ['status' => 'invalid']);
        }
        if ($privileged && isset($patch['Status']) && $patch['Status'] !== $currentStatus) {
            if ($patch['Status'] === 'Draft') {
                // Reopening the listing clears the approval stamp.
                $patch['ApprovedBy'] = null;
                $patch['ApprovedAt'] = null;
            } elseif ($patch['Status'] === 'Approved' && empty($row['ApprovedAt'])) {
                $patch['ApprovedBy'] = $userId;
                $patch['ApprovedAt'] = date('Y-m-d H:i:s');
            }
        }
        // Keep the legacy Year/Event strings in sync when the event changes.
        if (isset($patch['EventID'])) {
            $ev = $this->eventsById([(int) $patch['EventID']])[(int) $patch['EventID']] ?? null;
            if (!$ev) return $this->jsonError(422, 'unknown_event');
            $patch['Year']  = (int) $ev['Year'];
            $patch['Event'] = (string) ($ev['Name'] ?? '');
        }
        // ContactID stays the source of truth; mirror the legacy name/email columns.
        if (array_key_exists('ContactID', $patch)) {
            $cid = (int) $patch['ContactID'];
            $ct  = $cid > 0 ? ($this->contactsById([$cid])[$cid] ?? null) : null;
            $patch['ContactGivenName']  = $ct['GivenName'] ?? null;
            $patch['ContactFamilyName'] = $ct['FamilyName'] ?? null;
            $patch['ContactEmail']      = $ct['Email'] ?? null;
        }

        if ($patch) $model->update($id, $this->filterExisting($patch, 'expodirectory'));

        $data = $this->hydrate([$this->dbToApi($model->find($id))])[0];
        return $this->response->setJSON(['data' => $data]);
    }

    /**
     * DELETE /api/v1/expo-directory/{id}
     * Soft delete: the row (and its coordinator links) are kept so an admin
     * can restore the entry later.
     */
    public function delete(int $id)
    {
        [$userId, $privileged] = $this->actorContextForEntry($id);

        if ($userId !== null && !$privileged) return $this->jsonError(403, 'forbidden');

        $model = new ExpoDirectoryModel();
        $row   = $model->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!empty($row['DeletedAt'])) return $this->response->setStatusCode(204);

        $model->update($id, $this->filterExisting([
            'DeletedAt' => date('Y-m-d H:i:s'),
            'DeletedBy' => $userId,
            'DeletedIP' => $this->request->getIPAddress(),
        ], 'expodirectory'));

        return $this->response->setStatusCode(204);
    }

    /** POST /api/v1/expo-directory/{id}/restore */
    public function restore(int $id)
    {
        [$userId, $privileged] = $this->actorContextForEntry($id);

        if ($userId !== null && !$privileged) return $this->jsonError(403, 'forbidden');

        $model = new ExpoDirectoryModel();
        $row   = $model->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');

        if (!empty($row['DeletedAt'])) {
            $model->update($id, $this->filterExisting([
                'DeletedAt' => null, 'DeletedBy' => null, 'DeletedIP' => null,
            ], 'expodirectory'));
            $row = $model->find($id);
        }

        $data = $this->hydrate([$this->dbToApi($row)])[0];
        return $this->response->setJSON(['data' => $data]);
    }

    // ---------------------------------------------------------- coordinators

    /** GET /api/v1/expo-directory/{id}/coordinators */
    public function coordinators(int $id)
    {
        [$userId, $privileged, $contactId] = $this->actorContextForEntry($id);

        $entry = (new ExpoDirectoryModel())->find($id);
        if ($userId !== null && !$privileged && $entry
            && (new ExpoDirectoryCoordinatorModel())->isCoordinator($contactId, $id)
            && !in_array((int) ($entry['EventID'] ?? 0), $this->designedEventIds($userId), true)
            && !$this->exhibitorAccessible((int) ($entry['EventID'] ?? 0) ?: null)) {
            return $this->jsonError(403, $this->exhibitorBlockReason((int) ($entry['EventID'] ?? 0) ?: null));
        }
        if ($userId !== null && !$privileged
            && !(new ExpoDirectoryCoordinatorModel())->isCoordinator($contactId, $id)) {
            $eid = (int) ($entry['EventID'] ?? 0);
            if (!$entry || !$eid || !in_array($eid, $this->designedEventIds($userId), true)) {
                return $this->jsonError(403, 'forbidden');
            }
        }
        if (!$entry) return $this->jsonError(404, 'not_found');
        if (!empty($entry['DeletedAt']) && !$privileged) return $this->jsonError(409, 'entry_removed');
        $data = $this->hydrate([$this->dbToApi($entry)])[0];
        return $this->response->setJSON(['data' => $data['coordinators']]);
    }

    /**
     * POST /api/v1/expo-directory/{id}/coordinators  { contact_id, is_primary? }
     * Pre-provisions a user account for the contact when none exists.
     */
    public function addCoordinator(int $id)
    {
        [$userId, $privileged] = $this->actorContextForEntry($id);

        if ($userId !== null && !$privileged) return $this->jsonError(403, 'forbidden');

        $model = new ExpoDirectoryModel();
        $entry = $model->find($id);
        if (!$entry) return $this->jsonError(404, 'not_found');
        if (!empty($entry['DeletedAt'])) return $this->jsonError(409, 'entry_removed');

        $payload   = (array) $this->request->getJSON(true);
        $contactId = (int) ($payload['contact_id'] ?? 0);
        $isPrimary = (int) ($payload['is_primary'] ?? 0) === 1;
        if ($contactId <= 0) return $this->jsonError(422, 'validation_failed', ['required' => ['contact_id']]);

        $prov    = new ContactUserProvisioner();
        $contact = $prov->contact($contactId);
        if (!$contact) return $this->jsonError(422, 'contact_not_found');
        if (trim((string) ($contact['Email'] ?? '')) === '') {
            return $this->jsonError(422, 'contact_email_required');
        }

        $coords  = new ExpoDirectoryCoordinatorModel();
        $current = $coords->forEntry($id);
        foreach ($current as $c) {
            if ((int) $c['ContactID'] === $contactId) {
                return $this->response->setJSON(['data' => ['contact_id' => $contactId, 'already' => true]]);
            }
        }
        if (count($current) >= ExpoDirectoryCoordinatorModel::MAX_COORDINATORS) {
            return $this->jsonError(422, 'max_coordinators_reached', ['max' => ExpoDirectoryCoordinatorModel::MAX_COORDINATORS]);
        }

        // Pre-provision an (unclaimed) WP-SSO account — access is implicit, so
        // no module grant is needed.
        $provisioned = 'existing';
        try {
            if (!$prov->findUserForContact($contact)) {
                $prov->createUserForContact($contact, []);
                $provisioned = 'created';
            }
        } catch (\Throwable $e) {
            log_message('error', '[expo] coordinator provisioning failed: ' . $e->getMessage());
            $provisioned = 'failed';
        }

        $makePrimary = $isPrimary || count($current) === 0;
        if ($makePrimary) {
            $coords->where('EntryID', $id)->set('IsPrimary', 0)->update();
        }
        $coords->insert([
            'EntryID'   => $id,
            'ContactID' => $contactId,
            'IsPrimary' => $makePrimary ? 1 : 0,
            'SortOrder' => count($current),
            'AddedBy'   => $userId,
        ]);

        if ($makePrimary) $this->syncLegacyContactColumns($id, $contactId);

        // Coordinators are guest-list managers by default when this exhibitor
        // is linked to a guest list.
        try {
            $gl = $this->resolveGuestList((new ExpoDirectoryModel())->find($id));
            if ($gl) {
                (new \App\Libraries\GuestListManagerSync())
                    ->ensureContactIsManager((int) $gl['CompanyID'], $contact, $userId);
            }
        } catch (\Throwable $e) {
            log_message('error', '[expo] manager sync on coordinator add failed: ' . $e->getMessage());
        }

        return $this->response->setStatusCode(201)->setJSON([
            'data' => ['contact_id' => $contactId, 'is_primary' => $makePrimary ? 1 : 0, 'provisioned' => $provisioned],
        ]);
    }

    /** POST /api/v1/expo-directory/{id}/coordinators/{contactId}/primary */
    public function setPrimaryCoordinator(int $id, int $contactId)
    {
        [$userId, $privileged] = $this->actorContextForEntry($id);

        if ($userId !== null && !$privileged) return $this->jsonError(403, 'forbidden');

        $coords = new ExpoDirectoryCoordinatorModel();
        if (!$coords->isCoordinator($contactId, $id)) return $this->jsonError(404, 'not_found');
        $coords->where('EntryID', $id)->set('IsPrimary', 0)->update();
        $coords->where('EntryID', $id)->where('ContactID', $contactId)->set('IsPrimary', 1)->update();
        $this->syncLegacyContactColumns($id, $contactId);
        return $this->response->setJSON(['data' => ['contact_id' => $contactId, 'is_primary' => 1]]);
    }

    /** DELETE /api/v1/expo-directory/{id}/coordinators/{contactId} */
    public function removeCoordinator(int $id, int $contactId)
    {
        [$userId, $privileged] = $this->actorContextForEntry($id);

        if ($userId !== null && !$privileged) return $this->jsonError(403, 'forbidden');

        $coords = new ExpoDirectoryCoordinatorModel();
        $row = $coords->where('EntryID', $id)->where('ContactID', $contactId)->first();
        if (!$row) return $this->response->setStatusCode(204);
        $wasPrimary = (int) ($row['IsPrimary'] ?? 0) === 1;
        $coords->where('EntryID', $id)->where('ContactID', $contactId)->delete();

        if ($wasPrimary) {
            $remaining = $coords->forEntry($id);
            if ($remaining) {
                $next = (int) $remaining[0]['ContactID'];
                $coords->where('EntryID', $id)->where('ContactID', $next)->set('IsPrimary', 1)->update();
                $this->syncLegacyContactColumns($id, $next);
            } else {
                (new ExpoDirectoryModel())->update($id, [
                    'ContactID' => null, 'ContactGivenName' => null,
                    'ContactFamilyName' => null, 'ContactEmail' => null,
                ]);
            }
        }
        return $this->response->setStatusCode(204);
    }

    // ------------------------------------------------------------ guest list

    /**
     * Resolves the guest list for an exhibitor entry.
     *   1. explicit CompanyGuestListsID (must still exist)
     *   2. case-insensitive match on companyguestlists.Company / .Name within
     *      the same EventID
     * When matched by name, the link is persisted and coordinators are synced
     * as managers.
     */
    private function resolveGuestList(array $row, bool $persist = true): ?array
    {
        $model   = new \App\Models\CompanyGuestListsModel();
        $entryId = (int) ($row['EntryID'] ?? 0);
        $eventId = ($row['EventID'] ?? null) === null ? 0 : (int) $row['EventID'];

        $explicit = (int) ($row['CompanyGuestListsID'] ?? 0);
        if ($explicit > 0) {
            $gl = $model->find($explicit);
            if ($gl) return $gl;
        }

        $name = trim((string) ($row['CompanyName'] ?? ''));
        if ($name === '' || $eventId <= 0) return null;

        try {
            $db    = $model->db;
            $lower = $db->escape(mb_strtolower($name));
            $gl    = $model->builder()
                ->where('EventID', $eventId)
                ->where('DeletedAt', null)
                ->groupStart()
                    ->where('LOWER(Company) = ' . $lower, null, false)
                    ->orWhere('LOWER(Name) = ' . $lower, null, false)
                ->groupEnd()
                ->get()->getRowArray();
        } catch (\Throwable $e) {
            log_message('error', '[expo] guest list resolution failed: ' . $e->getMessage());
            return null;
        }
        if (!$gl) return null;

        if ($persist && $entryId > 0) {
            $this->linkGuestList($entryId, (int) $gl['CompanyID']);
        }
        return $gl;
    }

    /** Persists the link and syncs coordinators as guest-list managers. */
    private function linkGuestList(int $entryId, int $companyGuestListsId): void
    {
        try {
            (new ExpoDirectoryModel())->update($entryId, ['CompanyGuestListsID' => $companyGuestListsId]);
        } catch (\Throwable $e) {
            log_message('error', '[expo] guest list link failed: ' . $e->getMessage());
            return;
        }
        try {
            $contactIds = array_map(
                fn($c) => (int) $c['ContactID'],
                (new ExpoDirectoryCoordinatorModel())->forEntry($entryId)
            );
            if ($contactIds) {
                (new \App\Libraries\GuestListManagerSync())
                    ->syncContacts($companyGuestListsId, $contactIds, $this->actorId());
            }
        } catch (\Throwable $e) {
            log_message('error', '[expo] coordinator manager sync failed: ' . $e->getMessage());
        }
    }

    private function guestListPayload(array $row): array
    {
        $eventId = ($row['EventID'] ?? null) === null ? 0 : (int) $row['EventID'];
        $event   = $eventId > 0 ? ($this->eventsById([$eventId])[$eventId] ?? null) : null;
        $gl      = $this->resolveGuestList($row);
        return [
            'guest_list_enabled' => (int) ($event['GuestListEnabled'] ?? 0) === 1,
            'registration_model' => \App\Libraries\CompAllowance::model($event),
            'event_id'           => $eventId ?: null,
            'guest_list'         => $gl ? [
                'id'      => (int) $gl['CompanyID'],
                'name'    => $gl['Name'] ?? null,
                'company' => $gl['Company'] ?? null,
            ] : null,
        ];
    }

    /** GET /api/v1/expo-directory/{id}/guest-list */
    public function guestList(int $id)
    {
        [$userId, $privileged, $contactId] = $this->actorContextForEntry($id);

        $row = (new ExpoDirectoryModel())->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!empty($row['DeletedAt'])) return $this->jsonError(409, 'entry_removed');
        if ($userId !== null && !$privileged
            && !(new ExpoDirectoryCoordinatorModel())->isCoordinator($contactId, $id)) {
            return $this->jsonError(403, 'forbidden');
        }
        if ($userId !== null && !$privileged) {
            $gEv = $row['EventID'] === null ? null : (int) $row['EventID'];
            if (!$this->exhibitorAccessible($gEv)) return $this->jsonError(403, $this->exhibitorBlockReason($gEv));
        }
        return $this->response->setJSON(['data' => $this->guestListPayload($row)]);
    }

    /**
     * POST /api/v1/expo-directory/{id}/guest-list
     * Creates a guest list for this exhibitor's company/event (admin or expo
     * module only) and syncs the coordinators as managers.
     */
    public function createGuestList(int $id)
    {
        [$userId, $privileged] = $this->actorContextForEntry($id);

        if ($userId !== null && !$privileged) return $this->jsonError(403, 'forbidden');

        $row = (new ExpoDirectoryModel())->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!empty($row['DeletedAt'])) return $this->jsonError(409, 'entry_removed');

        $existing = $this->resolveGuestList($row);
        if ($existing) {
            return $this->response->setJSON(['data' => $this->guestListPayload((new ExpoDirectoryModel())->find($id))]);
        }

        $eventId = ($row['EventID'] ?? null) === null ? 0 : (int) $row['EventID'];
        if ($eventId <= 0) return $this->jsonError(422, 'entry_has_no_event');
        $event = $this->eventsById([$eventId])[$eventId] ?? null;
        if (!$event) return $this->jsonError(422, 'unknown_event');
        // Staff may set up guest lists while the guest list is still Closed.

        try {
            $newId = $this->insertGuestListForEntry($row, $event);
        } catch (\RuntimeException $e) {
            return $this->jsonError(422, $e->getMessage());
        }

        $this->linkGuestList($id, $newId);

        return $this->response->setStatusCode(201)->setJSON([
            'data' => $this->guestListPayload((new ExpoDirectoryModel())->find($id)),
        ]);
    }

    /** Default Exhibitor Staff allowance when neither exhibitor nor event sets one. */
    private const DEFAULT_STAFF_ALLOWANCE = \App\Libraries\CompAllowance::DEFAULT_STAFF;

    /** Attendee Paid only: creates the exhibitor's guest list; never fails the caller. */
    private function autoCreateGuestList(int $entryId, array $event): void
    {
        if (!\App\Libraries\CompAllowance::isAttendeePaid($event)) return;
        $row = (new ExpoDirectoryModel())->find($entryId);
        if (!$row || !empty($row['DeletedAt']) || $this->resolveGuestList($row)) return;
        try {
            $this->insertGuestListForEntry($row, $event);
        } catch (\Throwable $e) {
            log_message('error', '[expo] auto guest list failed for entry ' . $entryId . ': ' . $e->getMessage());
        }
    }

    /**
     * Creates and links a guest list for one exhibitor entry; coordinators
     * become managers. Each limit = exhibitor value when > 0, else the event
     * default (CompAllowance). Exhibitor Hosted: Invite = event Full
     * Conference/EXPO default; Attendee Paid: the four complimentary types.
     * $defaultStaff overrides the event's staff default (batch dialog).
     */
    private function insertGuestListForEntry(array $row, array $event, ?int $defaultStaff = null): int
    {
        $companyName = trim((string) ($row['CompanyName'] ?? ''));
        if ($companyName === '') throw new \RuntimeException('company_name_required');
        $eventId = (int) $row['EventID'];
        $CA = \App\Libraries\CompAllowance::class;
        if ($defaultStaff !== null) $event['CompStaffDefault'] = $defaultStaff;
        $staff = $CA::resolveLimit($row, $event, 'staff');
        $paid = $CA::isAttendeePaid($event);
        $invite = $paid ? 0 : max(0, (int) ($event['CompFullExpoDefault'] ?? 0));
        $extra = [];
        if ($paid) {
            foreach (['prof_tutorial', 'prof_no_tutorial', 'expo_only'] as $t) {
                $extra[$CA::TYPES[$t]['count']] = $CA::resolveLimit($row, $event, $t);
            }
        }
        foreach (['prof_tutorial', 'prof_no_tutorial', 'expo_only'] as $t) {
            $extra[$CA::TYPES[$t]['token']] = \App\Models\CompanyGuestListsModel::newToken();
        }
        $model = new \App\Models\CompanyGuestListsModel();
        try {
            $newId = (int) $model->insert($this->filterExisting($extra, 'companyguestlists') + [
                'EventID'       => $eventId,
                'Year'          => (int) $event['Year'],
                'EventYear'     => trim((string) ($event['Name'] ?? '')) . (int) $event['Year'],
                'Name'          => $this->uniqueGuestListCode($companyName, $eventId),
                'Company'       => mb_substr($companyName, 0, 50),
                'SecretKey'     => substr(bin2hex(random_bytes(8)), 0, 10),
                'InviteCount'   => $invite,
                'EmployeeCount' => $staff,
                'BanquetCount'  => 0,
                'GolfCount'     => 0,
                'StaffID'       => (int) ($row['ContactID'] ?? 0),
                'FullConfToken'  => \App\Models\CompanyGuestListsModel::newToken(),
                'ExhibitorToken' => \App\Models\CompanyGuestListsModel::newToken(),
            ], true);
        } catch (\Throwable $e) {
            log_message('error', '[expo] guest list create failed: ' . $e->getMessage());
            throw new \RuntimeException('db_insert_failed');
        }
        if ($newId <= 0) throw new \RuntimeException('insert_failed');
        $this->linkGuestList((int) $row['EntryID'], $newId);
        return $newId;
    }

    /**
     * POST /api/v1/expo-directory/generate-guest-lists  {event_id, default_staff?}
     * Admin / event planner only. Creates guest lists for every non-deleted
     * exhibitor of the event that has none yet; existing ones are skipped.
     */
    public function generateGuestLists()
    {
        $body = $this->request->getJSON(true) ?? [];
        $eventId = (int) ($body['event_id'] ?? 0);
        $defaultStaff = isset($body['default_staff']) && $body['default_staff'] !== null && $body['default_staff'] !== ''
            ? max(0, min(100, (int) $body['default_staff'])) : null;
        if ($eventId <= 0) return $this->jsonError(422, 'event_id_required');
        [$userId, $privileged] = $this->actorContext();
        if ($userId !== null && !$privileged && !$this->privilegedForEvent($userId, $eventId)) {
            return $this->jsonError(403, 'forbidden');
        }
        $event = $this->eventsById([$eventId])[$eventId] ?? null;
        if (!$event) return $this->jsonError(422, 'unknown_event');
        // Staff may set up guest lists while the guest list is still Closed.

        $rows = (new ExpoDirectoryModel())->where('EventID', $eventId)->where('DeletedAt', null)->findAll();
        $created = []; $skipped = 0; $failed = [];
        foreach ($rows as $row) {
            if ($this->resolveGuestList($row)) { $skipped++; continue; }
            try {
                $this->insertGuestListForEntry($row, $event, $defaultStaff);
                $created[] = (string) ($row['CompanyName'] ?? '');
            } catch (\RuntimeException $e) {
                $failed[] = ['company' => (string) ($row['CompanyName'] ?? ('Entry ' . $row['EntryID'])), 'error' => $e->getMessage()];
            }
        }
        return $this->response->setJSON(['data' => ['created' => $created, 'skipped' => $skipped, 'failed' => $failed]]);
    }

    /** Short legacy code for companyguestlists.Name, unique within the event. */
    private function uniqueGuestListCode(string $companyName, int $eventId): string
    {
        $base = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $companyName) ?? '');
        if ($base === '') $base = 'EXPO';
        $base = substr($base, 0, 12);
        $model = new \App\Models\CompanyGuestListsModel();
        $candidate = $base;
        $n = 1;
        while ($model->withDeleted()->where('EventID', $eventId)->where('Name', $candidate)->first()) {
            $n++;
            $candidate = substr($base, 0, 10) . $n;
            if ($n > 50) { $candidate = substr($base, 0, 8) . strtoupper(bin2hex(random_bytes(2))); break; }
        }
        return $candidate;
    }


    /** Mirrors the primary coordinator into the legacy Contact* columns. */
    private function syncLegacyContactColumns(int $entryId, int $contactId): void
    {
        $ct = $this->contactsById([$contactId])[$contactId] ?? null;
        (new ExpoDirectoryModel())->update($entryId, [
            'ContactID'         => $contactId,
            'ContactGivenName'  => $ct['GivenName'] ?? null,
            'ContactFamilyName' => $ct['FamilyName'] ?? null,
            'ContactEmail'      => $ct['Email'] ?? null,
        ]);
    }

    /** Drops keys that don't exist on the legacy table (schemas vary by year). */
    private function filterExisting(array $data, string $table): array
    {
        try {
            $cols = db_connect('registration')->getFieldNames($table);
        } catch (\Throwable $e) {
            return $data;
        }
        return array_intersect_key($data, array_flip($cols));
    }
}
