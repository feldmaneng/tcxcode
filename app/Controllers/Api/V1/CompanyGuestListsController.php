<?php
namespace App\Controllers\Api\V1;

use App\Libraries\ApiAuthContext;
use App\Models\CompanyGuestListsModel;
use App\Models\CompanyGuestListsManagerModel;
use App\Models\UserModuleModel;
use App\Models\EventModel;

/**
 * Per-event, per-company invite limits + primary contact assignment.
 *
 * Access:
 *   - Admin (module 'admin')  → full CRUD.
 *   - Assigned manager        → read only (their assigned rows).
 *   - Everyone else           → 403.
 */
class CompanyGuestListsController extends BaseApiController
{
    private const FIELD_MAP = [
        'id'             => 'CompanyID',
        'event_year'     => 'EventYear',
        'year'           => 'Year',
        'name'           => 'Name',
        'secret_key'     => 'SecretKey',
        'company'        => 'Company',
        'invite_count'   => 'InviteCount',
        'employee_count' => 'EmployeeCount',
        'banquet_count'  => 'BanquetCount',
        'golf_count'     => 'GolfCount',
        'staff_id'       => 'StaffID',
        'event_id'       => 'EventID',
        'full_conf_token'  => 'FullConfToken',
        'exhibitor_token'  => 'ExhibitorToken',
        'cc_primary_on_registration' => 'CcPrimaryOnRegistration',
        'deleted_at'     => 'DeletedAt',
        'related_domains'  => 'RelatedDomains',
        'excluded_domains' => 'ExcludedDomains',
        'prof_tutorial_count'    => 'ProfTutorialCount',
        'prof_no_tutorial_count' => 'ProfNoTutorialCount',
        'expo_only_count'        => 'ExpoOnlyCount',
        'prof_tutorial_token'    => 'ProfTutorialToken',
        'prof_no_tutorial_token' => 'ProfNoTutorialToken',
        'expo_only_token'        => 'ExpoOnlyToken',
    ];
    private const READONLY_API_FIELDS = ['id', 'full_conf_token', 'exhibitor_token', 'prof_tutorial_token', 'prof_no_tutorial_token', 'expo_only_token', 'deleted_at'];

    private const FILTERABLE = ['year', 'staff_id'];
    private const SORTABLE   = ['id', 'year', 'name', 'company'];

    private function dbToApi(array $row): array
    {
        $out = [];
        foreach (self::FIELD_MAP as $api => $db) {
            if (array_key_exists($db, $row)) $out[$api] = $row[$db];
        }
        foreach (['id', 'year', 'invite_count', 'employee_count', 'banquet_count', 'golf_count', 'staff_id', 'event_id', 'cc_primary_on_registration', 'prof_tutorial_count', 'prof_no_tutorial_count', 'expo_only_count'] as $k) {
            if (array_key_exists($k, $out) && $out[$k] !== null && $out[$k] !== '') {
                $out[$k] = (int) $out[$k];
            }
        }

        return $out;
    }


    private function apiToDb(array $payload): array
    {
        $out = [];
        foreach ($payload as $k => $v) {
            if (in_array($k, self::READONLY_API_FIELDS, true)) continue;
            if (!isset(self::FIELD_MAP[$k])) continue;
            $out[self::FIELD_MAP[$k]] = $v;
        }
        return $out;
    }

    private function actorId(): ?int
    {
        return ApiAuthContext::actingUserId();
    }

    private function isAdmin(int $actorId): bool
    {
        return (new UserModuleModel())->userHasModule($actorId, 'admin');
    }

    /**
     * True when the user runs the list's event (event manager or general
     * chair). Matches on EventID first because several events can share a
     * Year; falls back to Year for legacy lists with no EventID yet.
     */
    private function isEventManagerForList(int $actorId, array $row): bool
    {
        $ev = new EventModel();
        $eventId = (int) ($row['EventID'] ?? 0);
        if ($eventId > 0) return $ev->isEventManagerForEvent($actorId, $eventId);
        $year = (int) ($row['Year'] ?? 0);
        return $year > 0 && $ev->isEventManagerForYear($actorId, $year);
    }

    private function requireActor(): ?int
    {
        $id = $this->actorId();
        if (!$id) { $this->response->setStatusCode(401)->setJSON(['error' => 'acting_user_required']); return null; }
        return $id;
    }

    private function requireAdmin(): bool
    {
        $id = $this->requireActor();
        if (!$id) return false;
        if (!$this->isAdmin($id)) {
            $this->response->setStatusCode(403)->setJSON(['error' => 'admin_required']);
            return false;
        }
        return true;
    }

    public function index()
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;
        $isAdmin = $this->isAdmin($actorId);

        $req     = $this->request;
        $page    = max(1, (int) $req->getGet('page') ?: 1);
        $perPage = max(1, min(200, (int) ($req->getGet('per_page') ?: 100)));
        $q       = trim((string) $req->getGet('q'));
        $sort    = (string) ($req->getGet('sort') ?: '-year,company');

        $builder = (new CompanyGuestListsModel())->builder();
        $includeDeleted = (string) $req->getGet('include_deleted') === '1';
        if (!$includeDeleted) {
            $builder->where('DeletedAt', null);
        } elseif (!$isAdmin) {
            // Only event managers see deleted lists, and only for their own events.
            $mgd = (new EventModel())->managedEventIds($actorId);
            $builder->groupStart()->where('DeletedAt', null);
            if ($mgd) $builder->orWhereIn('EventID', $mgd);
            $builder->groupEnd();
        }
        foreach (self::FILTERABLE as $apiCol) {
            $val = $req->getGet($apiCol);
            if ($val === null || $val === '') continue;
            $builder->where(self::FIELD_MAP[$apiCol], $val);
        }
        // Several events can share a Year, so scope by EventID when given.
        // Legacy rows with no EventID still match on the event's Year until
        // they are backfilled.
        $eventId = (int) $req->getGet('event_id');
        if ($eventId > 0) {
            $event     = (new EventModel())->where('EventID', $eventId)->first();
            $eventYear = (int) ($event['Year'] ?? 0);
            $builder->groupStart()
                ->where('EventID', $eventId);
            if ($eventYear > 0) {
                $builder->orGroupStart()
                    ->groupStart()->where('EventID IS NULL', null, false)->orWhere('EventID', 0)->groupEnd()
                    ->where('Year', $eventYear)
                    ->groupEnd();
            }
            $builder->groupEnd();
        }
        if ($q !== '') {
            $builder->groupStart()
                ->like('Company', $q)
                ->orLike('Name', $q)
                ->groupEnd();
        }

        if (!$isAdmin) {
            $ids = (new CompanyGuestListsManagerModel())->companyIdsForUser($actorId);
            // Event managers / general chairs see every list for their events,
            // not only lists they are personally assigned to.
            $managedEventIds = (new EventModel())->managedEventIds($actorId);
            $managedYears = [];
            if ($managedEventIds) {
                $yearRows = (new EventModel())->select('Year')->whereIn('EventID', $managedEventIds)->get()->getResultArray();
                $managedYears = array_values(array_filter(array_map(fn($r) => (int) $r['Year'], $yearRows)));
            }
            if ($ids) $ids = $this->filterAccessibleLists($ids, $managedEventIds);
            if (!$ids && !$managedEventIds) {
                return $this->response->setJSON(['data' => [], 'page' => $page, 'per_page' => $perPage, 'total' => 0]);
            }
            $builder->groupStart();
            if ($ids) $builder->whereIn('CompanyID', $ids);
            if ($managedEventIds) {
                $builder->orWhereIn('EventID', $managedEventIds);
                // Legacy lists with no EventID yet still match their event's Year.
                if ($managedYears) {
                    $builder->orGroupStart()
                        ->groupStart()->where('EventID IS NULL', null, false)->orWhere('EventID', 0)->groupEnd()
                        ->whereIn('Year', $managedYears)
                        ->groupEnd();
                }
            }
            $builder->groupEnd();
        }
        foreach (explode(',', $sort) as $s) {
            $s = trim($s);
            if ($s === '') continue;
            $dir = 'ASC';
            if (str_starts_with($s, '-')) { $dir = 'DESC'; $s = substr($s, 1); }
            if (!in_array($s, self::SORTABLE, true)) continue;
            $builder->orderBy(self::FIELD_MAP[$s], $dir);
        }
        $total = $builder->countAllResults(false);
        $rows  = $builder->limit($perPage, ($page - 1) * $perPage)->get()->getResultArray();

        return $this->response->setJSON([
            'data'     => array_map(fn($r) => $this->dbToApi($r), $rows),
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
        ]);
    }

    /**
     * GET /api/v1/company-guest-lists/guest-counts?ids=1,2,3
     *
     * Live (non-deleted) guest counts per guest list, so the event summary
     * page can show used-vs-limit without loading every list separately.
     * Returns { data: { "<companyGuestListsId>": {professional, exhibitor, banquet, golf} } }
     */
    public function guestCounts()
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;

        $raw = (string) $this->request->getGet('ids');
        $ids = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $raw)),
            fn($n) => $n > 0,
        )));
        if (!$ids) return $this->response->setJSON(['data' => (object) []]);

        if (!$this->isAdmin($actorId)) {
            $mine = array_map('intval', (new CompanyGuestListsManagerModel())->companyIdsForUser($actorId));
            $listRows = (new CompanyGuestListsModel())->builder()
                ->select('CompanyID, EventID, Year')->whereIn('CompanyID', $ids)->where('DeletedAt', null)->get()->getResultArray();
            $allowed = [];
            foreach ($listRows as $lr) {
                $lid = (int) $lr['CompanyID'];
                if (in_array($lid, $mine, true) || $this->isEventManagerForList($actorId, $lr)) $allowed[] = $lid;
            }
            $ids = array_values(array_intersect($ids, $allowed));
            if (!$ids) return $this->response->setJSON(['data' => (object) []]);
        }

        $out = [];
        foreach ($ids as $id) {
            $out[(string) $id] = ['professional' => 0, 'exhibitor' => 0, 'banquet' => 0, 'golf' => 0, 'related_full' => 0, 'related' => 0, 'total' => 0,
                'comp' => \App\Libraries\CompAllowance::used($id)];
        }
        $domainsByList = [];
        foreach ((new CompanyGuestListsModel())->withDeleted()->whereIn('CompanyID', $ids)->findAll() as $lr) {
            $domainsByList[(string) (int) $lr['CompanyID']] = \App\Libraries\RelatedDomains::forList($lr);
        }

        $rows = (new \App\Models\EventGuestModel())->builder()
            ->select('InvitedByCompanyID, Type, BanquetCompanyID, GolfCompanyID, Email')
            ->whereIn('InvitedByCompanyID', $ids)
            ->where('DeletedAt', null)
            ->get()->getResultArray();

        foreach ($rows as $r) {
            $key = (string) (int) $r['InvitedByCompanyID'];
            if (!isset($out[$key])) continue;
            if (\App\Models\EventGuestModel::normalizeType($r['Type'] ?? null) === \App\Models\EventGuestModel::TYPE_EXHIBITOR) {
                $out[$key]['exhibitor']++;
                $out[$key]['related']++;
            } else {
                $out[$key]['professional']++;
                if (\App\Libraries\RelatedDomains::match($r['Email'] ?? '', $domainsByList[$key] ?? []) !== null) {
                    $out[$key]['related_full']++;
                    $out[$key]['related']++;
                }
            }
            $out[$key]['total']++;
            if (!empty($r['BanquetCompanyID'])) $out[$key]['banquet']++;
            if (!empty($r['GolfCompanyID']))    $out[$key]['golf']++;
        }

        return $this->response->setJSON(['data' => $out]);
    }

    /** Event a guest list belongs to (EventID, else the Year's guest-list event). */
    private function eventIdForList(array $row): ?int
    {
        $eid = (int) ($row['EventID'] ?? 0);
        if ($eid > 0) return $eid;
        $year = (int) ($row['Year'] ?? 0);
        if ($year <= 0) return null;
        $em = new EventModel();
        $ev = $em->where('Year', $year)->where('GuestListEnabled', 1)->first() ?: $em->where('Year', $year)->first();
        return $ev ? (int) $ev['EventID'] : null;
    }

    /** Drop lists whose event is closed or whose Exhibitor Portal is off (unless the user manages that event). */
    private function filterAccessibleLists(array $ids, array $managedEventIds): array
    {
        $rows = (new CompanyGuestListsModel())->builder()->select('CompanyID, EventID, Year')
            ->whereIn('CompanyID', $ids)->where('DeletedAt', null)->get()->getResultArray();
        $em = new EventModel();
        $cache = [];
        $keep = [];
        foreach ($rows as $r) {
            $evId = $this->eventIdForList($r);
            if ($evId === null) { $keep[] = (int) $r['CompanyID']; continue; }
            if (in_array($evId, $managedEventIds, true)) { $keep[] = (int) $r['CompanyID']; continue; }
            $cache[$evId] ??= $em->exhibitorAccessible($evId);
            if ($cache[$evId]) $keep[] = (int) $r['CompanyID'];
        }
        return $keep;
    }

    public function show(int $id)
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;
        $model = new CompanyGuestListsModel();
        $row = $model->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        $isAdmin = $this->isAdmin($actorId);
        $isManager = (new CompanyGuestListsManagerModel())->userManages($actorId, $id);
        $isEventManager = $this->isEventManagerForList($actorId, $row);
        if (!$isAdmin && !$isManager && !$isEventManager) {
            return $this->jsonError(403, 'forbidden');
        }
        if (!$isAdmin && !$isEventManager) {
            $evId = $this->eventIdForList($row);
            $em = new EventModel();
            if ($evId && !$em->exhibitorAccessible($evId)) {
                return $this->jsonError(403, $em->exhibitorBlockReason($evId));
            }
        }
        $row = $this->ensureTokens($model, $row);
        $row = $this->bindEventId($model, $row);
        $isGlobalExpoStaff = (new UserModuleModel())->userHasModule($actorId, 'expo');
        if ($isManager && !$isAdmin && !$isEventManager && !$isGlobalExpoStaff && (string) $this->request->getGet('track_access') === '1') {
            \App\Libraries\PortalAccess::record($actorId, \App\Libraries\PortalAccess::GUEST_LIST, $id);
        }
        return $this->response->setJSON(['data' => $this->dbToApi($row)]);
    }

    /**
     * Records which event this guest list belongs to, using the ?event_id= the
     * internal guest-list page always sends. Public registration links then
     * resolve the correct event (and its language toggles) even when the link
     * itself carries no event hint.
     */
    private function bindEventId(CompanyGuestListsModel $model, array $row): array
    {
        $eventId = (int) $this->request->getGet('event_id');
        if ($eventId <= 0 || (int) ($row['EventID'] ?? 0) === $eventId) return $row;
        $model->update((int) $row['CompanyID'], ['EventID' => $eventId]);
        $row['EventID'] = $eventId;
        return $row;
    }


    /** Lazily backfills public registration tokens for legacy rows. */
    private function ensureTokens(CompanyGuestListsModel $model, array $row): array
    {
        $patch = [];
        if (empty($row['FullConfToken']))  $patch['FullConfToken']  = CompanyGuestListsModel::newToken();
        if (empty($row['ExhibitorToken'])) $patch['ExhibitorToken'] = CompanyGuestListsModel::newToken();
        $patch += \App\Libraries\CompAllowance::missingTokens($row);
        if ($patch === []) return $row;
        $model->update((int) $row['CompanyID'], $patch);
        return array_merge($row, $patch);
    }

    /**
     * POST /api/v1/company-guest-lists/{id}/rotate-token  body: { kind: 'full_conf'|'exhibitor' }
     * Invalidates the old public registration link. Admin / event manager only.
     */
    public function rotateToken(int $id)
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;
        $model = new CompanyGuestListsModel();
        $row = $model->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');

        $privileged = $this->isAdmin($actorId)
            || $this->isEventManagerForList((int) $actorId, $row);
        if (!$privileged) return $this->jsonError(403, 'admin_required');

        $body = (array) $this->request->getJSON(true);
        $kind = (string) ($body['kind'] ?? '');
        $col  = match ($kind) {
            'exhibitor'        => 'ExhibitorToken',
            'prof_tutorial'    => 'ProfTutorialToken',
            'prof_no_tutorial' => 'ProfNoTutorialToken',
            'expo_only'        => 'ExpoOnlyToken',
            default            => 'FullConfToken',
        };
        $model->update($id, [$col => CompanyGuestListsModel::newToken()]);
        return $this->response->setJSON(['data' => $this->dbToApi($model->find($id))]);
    }


    /**
     * Legacy EventYear format: event short name + 4-digit year, e.g. "TestConX2026".
     * Falls back to the bare year when no matching event row is found.
     */
    private function buildEventYear(int $eventId, int $year): string
    {
        $events = new EventModel();
        $event  = null;
        if ($eventId > 0) {
            $event = $events->where('EventID', $eventId)->first();
        }
        if (!$event && $year > 0) {
            $event = $events->where('Year', $year)->where('GuestListEnabled', 1)->first()
                ?: $events->where('Year', $year)->first();
        }
        $name = trim((string) ($event['Name'] ?? ''));
        $yr   = (int) ($event['Year'] ?? $year);
        if ($name === '' || $yr <= 0) return (string) $year;
        return $name . $yr;
    }

    public function create()
    {
        if (!$this->requireAdmin()) return $this->response;
        $payload = (array) $this->request->getJSON(true);
        $row     = $this->apiToDb($payload);
        if (empty($row['Year']) || empty($row['Name'])) {
            return $this->jsonError(422, 'validation_failed', ['required' => ['year', 'name']]);
        }
        // Legacy table has NOT NULL columns w/o defaults — fill sensible defaults.
        // EventYear is the event short name concatenated with the 4-digit year
        // (e.g. TestConX2026); fall back to the bare year only if no event matches.
        if (empty($row['EventYear'])) {
            $row['EventYear'] = $this->buildEventYear(
                isset($row['EventID']) ? (int) $row['EventID'] : 0,
                (int) $row['Year']
            );
        }
        if (empty($row['SecretKey']))     $row['SecretKey']     = substr(bin2hex(random_bytes(8)), 0, 10);
        foreach (['InviteCount', 'EmployeeCount', 'BanquetCount', 'GolfCount'] as $c) {
            if (!isset($row[$c]) || $row[$c] === '' || $row[$c] === null) $row[$c] = 0;
        }
        if (!array_key_exists('StaffID', $row)) $row['StaffID'] = 0;

        $model = new CompanyGuestListsModel();
        try {
            $id = $model->insert($row, true);
        } catch (\Throwable $e) {
            log_message('error', 'companyguestlists insert failed: ' . $e->getMessage());
            return $this->jsonError(422, 'db_insert_failed', ['message' => $e->getMessage()]);
        }
        if (!$id) return $this->jsonError(422, 'insert_failed', $model->errors());
        return $this->response->setStatusCode(201)->setJSON(['data' => $this->dbToApi($model->find($id))]);
    }


    /** GET /api/v1/company-guest-lists/{id}/notes — admins and that event's Event Manager only. */
    public function notes(int $id)
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;
        $row = (new CompanyGuestListsModel())->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!$this->isAdmin($actorId) && !$this->isEventManagerForList($actorId, $row)) return $this->jsonError(403, 'forbidden');
        return $this->response->setJSON(['data' => ['notes' => (string) ($row['Notes'] ?? '')]]);
    }

    /** PUT /api/v1/company-guest-lists/{id}/notes {notes} */
    public function saveNotes(int $id)
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;
        $model = new CompanyGuestListsModel();
        $row = $model->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!$this->isAdmin($actorId) && !$this->isEventManagerForList($actorId, $row)) return $this->jsonError(403, 'forbidden');
        $notes = (string) (($this->request->getJSON(true) ?? [])['notes'] ?? '');
        if (mb_strlen($notes) > 20000) return $this->jsonError(422, 'too_long');
        $model->builder()->where('CompanyID', $id)->update(['Notes' => $notes === '' ? null : $notes]);
        return $this->response->setJSON(['data' => ['notes' => $notes]]);
    }

    public function update(int $id)
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;
        $model = new CompanyGuestListsModel();
        $existing = $model->find($id);
        if (!$existing) return $this->jsonError(404, 'not_found');
        $isAdmin = $this->isAdmin($actorId);
        if (!$isAdmin && !$this->isEventManagerForList($actorId, $existing)) {
            return $this->jsonError(403, 'admin_required');
        }
        $payload = (array) $this->request->getJSON(true);
        $row     = $this->apiToDb($payload);
        if (!$isAdmin) {
            // Event managers may change limits, primary contact and related
            // domains; moving a list between events/years stays admin-only.
            foreach (['EventID', 'EventYear', 'Year', 'SecretKey'] as $f) unset($row[$f]);
            if ($row === []) return $this->jsonError(422, 'nothing_to_update');
        }

        // Primary contact must have an email: they are cc'd on registration
        // emails and pre-provisioned into a user account by email.
        $newStaffId = array_key_exists('StaffID', $row) ? (int) $row['StaffID'] : null;
        $staffChanged = $newStaffId !== null && $newStaffId !== (int) ($existing['StaffID'] ?? 0);
        $contact = null;
        if ($staffChanged && $newStaffId > 0) {
            $provisioner = new \App\Libraries\ContactUserProvisioner();
            $contact = $provisioner->contact($newStaffId);
            if (!$contact) return $this->jsonError(404, 'contact_not_found');
            if (trim((string) ($contact['Email'] ?? '')) === '') {
                return $this->jsonError(422, 'primary_contact_email_required');
            }
        }

        if (!$model->update($id, $row)) return $this->jsonError(422, 'update_failed', $model->errors());

        $managerStatus = null;
        if ($contact) {
            $managerStatus = $this->ensurePrimaryContactManager($id, $contact);
        }

        $out = ['data' => $this->dbToApi($model->find($id))];
        if ($managerStatus !== null) $out['primary_contact_manager'] = $managerStatus;
        return $this->response->setJSON($out);
    }

    /**
     * Adds the primary contact as a guest-list manager, pre-provisioning a user
     * account when the contact has none. Never fails the StaffID save.
     *
     * @return string one of: added | created_and_added | already | limit_reached | failed
     */
    private function ensurePrimaryContactManager(int $companyGuestListsId, array $contact): string
    {
        try {
            $provisioner = new \App\Libraries\ContactUserProvisioner();
            $user   = $provisioner->findUserForContact($contact);
            $status = 'added';
            if ($user) {
                $userId = (int) $user['UserID'];
            } else {
                $userId = $provisioner->createUserForContact($contact, []);
                $status = 'created_and_added';
            }
            if ($userId <= 0) return 'failed';

            $mgrs    = new CompanyGuestListsManagerModel();
            $current = $mgrs->userIdsForCompany($companyGuestListsId);
            if (in_array($userId, $current, true)) return 'already';
            if (count($current) >= 4) return 'limit_reached';

            $mgrs->insert([
                'CompanyGuestListsID' => $companyGuestListsId,
                'UserID'              => $userId,
                'AddedBy'             => $this->actorId(),
            ]);

            (new \App\Models\AdminAuditLogModel())->log(
                (int) $this->actorId(),
                'guestlist.primary_contact_manager_added',
                'companyguestlists',
                (string) $companyGuestListsId,
                ['user_id' => $userId, 'contact_id' => (int) ($contact['ContactID'] ?? 0), 'created' => $status === 'created_and_added'],
                $this->request->getIPAddress()
            );
            return $status;
        } catch (\Throwable $e) {
            log_message('error', '[CompanyGuestLists] primary contact manager failed: ' . $e->getMessage());
            return 'failed';
        }
    }


    /**
     * DELETE — hides the list (soft delete). Its active guests are removed with
     * the same timestamp, which marks them as "removed with the list" so a
     * restore brings back exactly those guests.
     */
    public function delete(int $id)
    {
        if (!$this->requireAdmin()) return $this->response;
        $model = new CompanyGuestListsModel();
        if (!$model->find($id)) return $this->jsonError(404, 'not_found');

        $actor = (int) $this->actorId();
        $now   = date('Y-m-d H:i:s');
        $db    = db_connect('registration');
        try {
            $db->transException(true)->transStart();
            $removed = 0;
            $db->table('guests')
                ->where('InvitedByCompanyID', $id)
                ->where('DeletedAt', null)
                ->update(['DeletedAt' => $now, 'DeletedBy' => $actor]);
            $removed = $db->affectedRows();
            $db->table('companyguestlists')->where('CompanyID', $id)
                ->update(['DeletedAt' => $now, 'DeletedBy' => $actor]);
            $db->transComplete();
            $this->audit($actor, 'guestlist.deleted', $id, ['guests_removed' => $removed]);
            return $this->response->setStatusCode(204);
        } catch (\Throwable $e) {
            log_message('error', '[CompanyGuestLists] delete ' . $id . ' failed: ' . $e->getMessage());
            $reason = mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 400);
            return $this->jsonError(500, 'delete_failed', ['message' => 'The guest list could not be deleted. Reason: ' . $reason]);
        }
    }

    /**
     * POST /{id}/restore — admin or event manager of the list's event.
     * Brings back the list and the guests removed with it, skipping anyone who
     * has since moved to another list or whose email is active elsewhere in
     * the event.
     */
    public function restore(int $id)
    {
        $actorId = $this->requireActor();
        if (!$actorId) return $this->response;
        $model = new CompanyGuestListsModel();
        $row = $model->withDeleted()->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        if (!$this->isAdmin($actorId) && !$this->isEventManagerForList($actorId, $row)) {
            return $this->jsonError(403, 'forbidden');
        }
        $deletedAt = $row['DeletedAt'] ?? null;
        if ($deletedAt === null || $deletedAt === '') {
            return $this->response->setJSON(['data' => ['restored' => 0, 'skipped' => []]]);
        }

        $db = db_connect('registration');
        $gm = new \App\Models\EventGuestModel();
        $eventYear = (string) ($row['EventYear'] ?? '');
        $restored = 0;
        $skipped  = [];
        try {
            $db->transException(true)->transStart();
            $db->table('companyguestlists')->where('CompanyID', $id)
                ->update(['DeletedAt' => null, 'DeletedBy' => null]);

            // Guests moved to another list since then have a different
            // InvitedByCompanyID, so they are not picked up here.
            $guests = $db->table('guests')
                ->where('InvitedByCompanyID', $id)
                ->where('DeletedAt', $deletedAt)
                ->get()->getResultArray();
            foreach ($guests as $g) {
                $name  = trim(($g['GivenName'] ?? '') . ' ' . ($g['FamilyName'] ?? ''));
                $email = (string) ($g['Email'] ?? '');
                $live  = $email !== '' ? $gm->liveByEmailInEvent((string) ($g['EventYear'] ?? '') ?: $eventYear, $email, (int) $g['GuestID'], $id) : null;
                if ($live) {
                    $other = (new CompanyGuestListsModel())->withDeleted()->find((int) ($live['InvitedByCompanyID'] ?? 0));
                    $skipped[] = [
                        'name'       => $name !== '' ? $name : $email,
                        'email'      => $email,
                        'other_list' => $other ? (string) ($other['Company'] ?: $other['Name']) : null,
                    ];
                    continue;
                }
                $db->table('guests')->where('GuestID', (int) $g['GuestID'])
                    ->update(['DeletedAt' => null, 'DeletedBy' => null]);
                $restored++;
            }
            $db->transComplete();
        } catch (\Throwable $e) {
            log_message('error', '[CompanyGuestLists] restore ' . $id . ' failed: ' . $e->getMessage());
            $reason = mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 400);
            return $this->jsonError(500, 'restore_failed', ['message' => 'The guest list could not be restored. Reason: ' . $reason]);
        }
        $this->audit($actorId, 'guestlist.restored', $id, ['restored' => $restored, 'skipped' => count($skipped)]);
        return $this->response->setJSON(['data' => ['restored' => $restored, 'skipped' => $skipped]]);
    }

    private function audit(int $actorId, string $action, int $id, array $meta): void
    {
        try {
            (new \App\Models\AdminAuditLogModel())->log($actorId, $action, 'companyguestlists', (string) $id, $meta, $this->request->getIPAddress());
        } catch (\Throwable $e) {}
    }
}
