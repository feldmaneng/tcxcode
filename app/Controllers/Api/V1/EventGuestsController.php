<?php
namespace App\Controllers\Api\V1;

use App\Libraries\ApiAuthContext;
use App\Libraries\CompAllowance;
use App\Libraries\RelatedDomains;
use App\Models\CompanyGuestListsManagerModel;
use App\Models\CompanyGuestListsModel;
use App\Models\EventGuestModel;
use App\Models\EventModel;
use App\Models\UserModuleModel;

/**
 * Guest CRUD for one companyguestlists row, backed by the legacy `guests` table.
 *
 * Access:
 *   - Admin (module 'admin') or the event's Event Manager (events.EventManagerID)
 *     → full control, including Related edits, restore, and viewing removed rows.
 *   - Assigned guest-list managers → add/edit/remove their own list's guests.
 *
 * Types: 'Professional' (Invite / Full Conference-EXPO) and 'Exhibitor' (Exhibitor Staff).
 * Enforces InviteCount (Professional) / EmployeeCount (Exhibitor) / BanquetCount.
 * Locked when the matching event (by Year) is locked (auto or forced).
 * Deletes are soft (DeletedAt/DeletedBy/DeletedIP).
 */
class EventGuestsController extends BaseApiController
{
    /** API field => DB column on `guests` */
    private const FIELD_MAP = [
        'id'                     => 'GuestID',
        'company_guest_lists_id' => 'InvitedByCompanyID',
        'given_name'             => 'GivenName',
        'family_name'            => 'FamilyName',
        'nickname'               => 'Nickname',
        'native_name'            => 'NativeName',
        'email'                  => 'Email',
        'company'                => 'Company',
        'cn_company'             => 'CN_Company',
        'title'                  => 'Title',
        'mobile'                 => 'Mobile',
        'wechat_id'              => 'WeChatID',
        'kakao_id'               => 'KakaoID',
        'related'                => 'Related',
        'signup_type'            => 'SignupType',
        'guest_type'             => 'Type',
        'notes'                  => 'OfficeNotes',
        'event_year'             => 'EventYear',
        'added_by'               => 'AddedBy',
        'updated_by'             => 'UpdatedBy',
        'deleted_at'             => 'DeletedAt',
        'deleted_by'             => 'DeletedBy',
        'bounced_at'             => 'BouncedAt',
        'bounce_reason'          => 'BounceReason',
        'complained_at'          => 'ComplainedAt',
        'email_suppressed'       => 'EmailSuppressed',
        'updated'                => 'Stamp',
        'contact_id'             => 'ContactID',
        'no_show'                => 'NoShow',
        'badge_print_count'      => 'BadgePrintCount',
        'business_card'          => 'BusinessCard',
        'tutorial'               => 'Tutorial',
        'paid_amount'            => 'PaidAmount',
        'paid_currency'          => 'PaidCurrency',
        'comp_type'              => 'CompType',
        'work_phone'             => 'WorkPhone',
        'country'                => 'Country',
        'registration_order_id'  => 'RegistrationOrderID',
    ];
    private const READONLY_API_FIELDS = [
        'id', 'company_guest_lists_id', 'event_year',
        'added_by', 'updated_by', 'deleted_at', 'deleted_by', 'updated',
        'bounced_at', 'bounce_reason', 'complained_at', 'email_suppressed',
        'contact_id', 'badge_print_count', 'registration_order_id',
    ];
    /** Only admins / event managers may set these on update. */
    private const PRIVILEGED_API_FIELDS = ['related', 'signup_type', 'notes', 'guest_type', 'no_show', 'business_card', 'tutorial', 'paid_amount', 'paid_currency'];

    private const SIGNUP_TYPES = ['URL', 'Exhibitor Coordinator', 'TestConX Office', 'Other'];

    private function dbToApi(array $row, bool $privileged = true): array
    {
        $out = [];
        foreach (self::FIELD_MAP as $api => $db) {
            if (array_key_exists($db, $row)) $out[$api] = $row[$db];
        }
        if (array_key_exists('Type', $row)) {
            $out['guest_type'] = EventGuestModel::normalizeType($row['Type']);
        }
        if (array_key_exists('BanquetCompanyID', $row)) {
            $out['banquet'] = ((int) $row['BanquetCompanyID']) > 0 ? 1 : 0;
        }
        if (array_key_exists('GolfCompanyID', $row)) {
            $out['golf'] = ((int) $row['GolfCompanyID']) > 0 ? 1 : 0;
        }
        if (array_key_exists('NoShow', $row)) {
            $out['no_show'] = strcasecmp(trim((string) $row['NoShow']), 'Yes') === 0 ? 1 : 0;
        }
        if (array_key_exists('BusinessCard', $row)) {
            $out['business_card'] = strcasecmp(trim((string) $row['BusinessCard']), 'Yes') === 0 ? 1 : 0;
        }
        if (array_key_exists('PaidAmount', $row)) {
            $out['paid_amount'] = ($row['PaidAmount'] === null || $row['PaidAmount'] === '') ? null : (float) $row['PaidAmount'];
        }
        if (array_key_exists('BadgePrintCount', $row)) {
            $out['badge_print_count'] = (int) $row['BadgePrintCount'];
        }
        if ($privileged && (array_key_exists('EmergencyContactName', $row) || array_key_exists('EmergencyContactPhone', $row))) {
            $list = (new CompanyGuestListsModel())->find((int) ($row['InvitedByCompanyID'] ?? 0));
            if ($list) $out['emergency_contact'] = \App\Libraries\RegistrationEmergency::read($row, (int) $list['EventID']);
        }
        $out['deleted'] = !empty($row['DeletedAt']) ? 1 : 0;
        foreach (['id', 'company_guest_lists_id', 'banquet', 'golf', 'added_by', 'updated_by', 'deleted_by', 'related', 'email_suppressed'] as $k) {
            if (array_key_exists($k, $out) && $out[$k] !== null && $out[$k] !== '') {
                $out[$k] = (int) $out[$k];
            }
        }
        if (!$privileged) {
            unset($out['no_show'], $out['badge_print_count'], $out['business_card'], $out['tutorial'], $out['paid_amount'], $out['paid_currency']);
            unset($out['notes'], $out['signup_type'], $out['added_by'], $out['updated_by'], $out['deleted_by']);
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
        // NoShow is enum('No','Yes') in the legacy table.
        if (array_key_exists('NoShow', $out)) {
            $v = $out['NoShow'];
            $out['NoShow'] = ($v === true || $v === 1 || $v === '1' || strcasecmp((string) $v, 'Yes') === 0) ? 'Yes' : 'No';
        }
        // BusinessCard is enum('No','Yes') in the legacy table.
        if (array_key_exists('BusinessCard', $out)) {
            $v = $out['BusinessCard'];
            $out['BusinessCard'] = ($v === true || $v === 1 || $v === '1' || strcasecmp((string) $v, 'Yes') === 0) ? 'Yes' : 'No';
        }
        if (array_key_exists('PaidCurrency', $out)) {
            $c = strtoupper(trim((string) $out['PaidCurrency']));
            $out['PaidCurrency'] = in_array($c, ['USD', 'CNY', 'KRW', 'NTD'], true) ? $c : null;
        }
        if (array_key_exists('PaidAmount', $out)) {
            $a = $out['PaidAmount'];
            $out['PaidAmount'] = ($a === null || $a === '' || !is_numeric($a)) ? null : round((float) $a, 2);
        }
        if (array_key_exists('Tutorial', $out)) {
            $out['Tutorial'] = mb_substr(trim((string) $out['Tutorial']), 0, 3);
        }
        return $out;
    }

    private function clientIp(): string
    {
        return substr((string) $this->request->getIPAddress(), 0, 45);
    }

    private function normalizeGuestText($value): string
    {
        $value = strtolower(trim((string) $value));
        return preg_replace('/\s+/', ' ', $value) ?? $value;
    }

    private function guestEmailKey(array $row): string
    {
        return $this->normalizeGuestText($row['Email'] ?? '');
    }

    private function guestNameKey(array $row): string
    {
        $given = $this->normalizeGuestText($row['GivenName'] ?? '');
        $family = $this->normalizeGuestText($row['FamilyName'] ?? '');
        if ($given === '' && $family === '') return '';
        return $given . '|' . $family;
    }

    private function guestIdentityKey(array $row): string
    {
        $email = $this->guestEmailKey($row);
        if ($email !== '') return 'email:' . $email;
        $name = $this->guestNameKey($row);
        return $name !== '' ? 'name:' . $name : 'row:' . (string) ($row['GuestID'] ?? spl_object_id((object) $row));
    }

    /** Collapse duplicate legacy rows, keeping the highest GuestID as visible. */
    private function dedupeGuestRows(array $rows): array
    {
        $byKey = [];
        foreach ($rows as $row) {
            $key = $this->guestIdentityKey($row);
            $currentId = (int) ($row['GuestID'] ?? 0);
            $existingId = isset($byKey[$key]) ? (int) ($byKey[$key]['GuestID'] ?? 0) : -1;
            if (!isset($byKey[$key]) || $currentId >= $existingId) {
                $byKey[$key] = $row;
            }
        }

        $deduped = array_values($byKey);
        usort($deduped, function (array $a, array $b): int {
            $family = strcasecmp((string) ($a['FamilyName'] ?? ''), (string) ($b['FamilyName'] ?? ''));
            if ($family !== 0) return $family;
            $given = strcasecmp((string) ($a['GivenName'] ?? ''), (string) ($b['GivenName'] ?? ''));
            if ($given !== 0) return $given;
            return ((int) ($a['GuestID'] ?? 0)) <=> ((int) ($b['GuestID'] ?? 0));
        });

        return $deduped;
    }

    /** @return array{professional:int,exhibitor:int,banquet:int,golf:int} */
    private function countsForRows(array $rows): array
    {
        $counts = ['professional' => 0, 'exhibitor' => 0, 'banquet' => 0, 'golf' => 0];
        foreach ($this->dedupeGuestRows($rows) as $row) {
            if (!empty($row['DeletedAt'])) continue;
            if (EventGuestModel::normalizeType($row['Type'] ?? '') === EventGuestModel::TYPE_EXHIBITOR) {
                $counts['exhibitor']++;
            } else {
                $counts['professional']++;
            }
            if (!empty($row['BanquetCompanyID'])) $counts['banquet']++;
            if (!empty($row['GolfCompanyID'])) $counts['golf']++;
        }
        return $counts;
    }




    /** @return array{ok:bool,actorId:int,isAdmin:bool,isPrivileged:bool,company:array,eventLocked:bool}|null */
    private function loadContext(int $companyGuestListsId)
    {
        $actorId = ApiAuthContext::actingUserId();
        if (!$actorId) { $this->response->setStatusCode(401)->setJSON(['error' => 'acting_user_required']); return null; }
        $company = (new CompanyGuestListsModel())->find($companyGuestListsId);
        if (!$company) { $this->response->setStatusCode(404)->setJSON(['error' => 'not_found']); return null; }
        $isAdmin = (new UserModuleModel())->userHasModule($actorId, 'admin');

        $eventModel = new EventModel();
        $year = (int) ($company['Year'] ?? 0);
        // Prefer the list's EventID: several events can share a Year, so a
        // Year-only match can recognize the wrong event's manager.
        $listEventIdForAuth = (int) ($company['EventID'] ?? 0);
        $isEventManager = $listEventIdForAuth > 0
            ? $eventModel->isEventManagerForEvent((int) $actorId, $listEventIdForAuth)
            : ($year > 0 && $eventModel->isEventManagerForYear((int) $actorId, $year));
        $isPrivileged = $isAdmin || $isEventManager;

        if (!$isPrivileged && !(new CompanyGuestListsManagerModel())->userManages($actorId, $companyGuestListsId)) {
            $this->response->setStatusCode(403)->setJSON(['error' => 'forbidden']);
            return null;
        }

        $eventLocked = false;
        $golfEnabled = false;
        // Several events can share a Year, so prefer the list's EventID and only
        // fall back to Year for legacy rows that never got one.
        $listEventId = (int) ($company['EventID'] ?? 0);
        $event = null;
        if ($listEventId > 0) {
            $event = $eventModel->find($listEventId);
        }
        if (!$event && $year > 0) {
            $event = $eventModel->where('Year', $year)->first();
        }
        if (!$isPrivileged && $event && !$eventModel->exhibitorAccessible((int) $event['EventID'])) {
            $this->response->setStatusCode(403)->setJSON(['error' => $eventModel->exhibitorBlockReason((int) $event['EventID'])]);
            return null;
        }
        if ($event) {
            $eventLocked = $eventModel->isLocked((int) $event['EventID']);
            $golfEnabled = (int) ($event['GuestListEnabled'] ?? 0) === 1
                && (int) ($event['GolfEnabled'] ?? 0) === 1;
        }
        return [
            'ok' => true,
            'actorId' => (int) $actorId,
            'isAdmin' => $isAdmin,
            'isPrivileged' => $isPrivileged,
            'company' => $company,
            'eventLocked' => $eventLocked,
            'golfEnabled' => $golfEnabled,
            'attendeePaid' => CompAllowance::isAttendeePaid($event),
            'registrationModel' => CompAllowance::model($event),
        ];
    }

    /**
     * Audit line recorded on OfficeNotes when a removed guest is re-added under
     * a different company list. Returns null when nothing needs noting.
     */
    private function restoreNote(array $deletedRow, int $newCompanyId): ?string
    {
        $orig = (int) ($deletedRow['InvitedByCompanyID'] ?? 0);
        if ($orig === $newCompanyId || $orig <= 0) return null;
        $when = trim((string) ($deletedRow['DeletedAt'] ?? '')) ?: 'an unknown date';
        $by   = (int) ($deletedRow['DeletedBy'] ?? 0);
        $who  = $by > 0 ? 'UserID ' . $by : 'the public form';
        return 'Originally registered to InvitedByCompanyID ' . $orig
            . ' but was deleted on ' . $when . ' by ' . $who . '.';
    }

    private function appendNote(?string $notes, string $line): string
    {
        $existing = trim((string) $notes);
        $stamped  = '[' . date('Y-m-d H:i:s') . '] ' . $line;
        return $existing === '' ? $stamped : $existing . "\n" . $stamped;
    }

    /**

     * Validates required fields on the merged row.
     * @return array<string,string> field => message (empty when valid)
     */
    private function validateRequired(array $row, bool $isAttendeePaid = false): array
    {
        $errors = [];
        $val = fn(string $k) => trim((string) ($row[$k] ?? ''));

        $email = EventGuestModel::normalizeEmail($val('Email'));
        if ($email === '') $errors['email'] = 'Email is required';
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Email is not a valid address';

        // Attendee Paid invitations reserve the complimentary pass; the attendee
        // supplies their job title and mobile while completing registration.
        if (!$isAttendeePaid && $val('Title') === '') $errors['title'] = 'Job title is required';
        if (!$isAttendeePaid && $val('Mobile') === '') $errors['mobile'] = 'Mobile phone is required';
        if ($val('Company') === '' && $val('CN_Company') === '') {
            $errors['company'] = 'Company or Chinese company name is required';
        }
        if ($val('NativeName') === '' && ($val('GivenName') === '' || $val('FamilyName') === '')) {
            $errors['name'] = 'Native name, or both given and family name, is required';
        }
        return $errors;
    }

    /**
     * Attendees of the same event on other guest lists (including paid online
     * registration) whose email matches this list's related domains. Returns
     * only name, company, job title, email and badge type; never order or private contact details.
     *
     * @return list<array{name:string,company:string,title:string,email:string,badge_type:string}>
     */
    private function relatedAttendees(array $list, int $companyGuestListsId, array $domains): array
    {
        $eventId = (int) ($list['EventID'] ?? 0);
        if ($eventId <= 0 || $domains === []) return [];
        try {
            $rows = db_connect('registration')->table('guests g')
                ->select('g.GivenName, g.FamilyName, g.NativeName, g.Company, g.CN_Company, g.Title, g.Email, g.Type')
                ->join('companyguestlists c', 'c.CompanyID = g.InvitedByCompanyID')
                ->where('c.EventID', $eventId)
                ->where('c.DeletedAt', null)
                ->where('g.DeletedAt', null)
                ->where('g.InvitedByCompanyID !=', $companyGuestListsId)
                ->get()->getResultArray();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            if (RelatedDomains::match($r['Email'] ?? '', $domains) === null) continue;
            $key = EventGuestModel::normalizeEmail((string) ($r['Email'] ?? ''));
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $name = trim(implode(', ', array_filter([trim((string) ($r['FamilyName'] ?? '')), trim((string) ($r['GivenName'] ?? ''))])));
            $out[] = [
                'name'    => $name !== '' ? $name : trim((string) ($r['NativeName'] ?? '')),
                'company' => trim((string) ($r['Company'] ?? '')) ?: trim((string) ($r['CN_Company'] ?? '')),
                'title'   => trim((string) ($r['Title'] ?? '')),
                'email'   => EventGuestModel::normalizeEmail((string) ($r['Email'] ?? '')),
                'badge_type' => match (EventGuestModel::normalizeType($r['Type'] ?? '')) {
                    EventGuestModel::TYPE_EXHIBITOR => 'Exhibitor Staff',
                    EventGuestModel::TYPE_EXPO => 'EXPO Only',
                    default => EventGuestModel::normalizeType($r['Type'] ?? ''),
                },
            ];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** GET /api/v1/company-guest-lists/{id}/guests */
    public function index(int $companyGuestListsId)
    {
        $ctx = $this->loadContext($companyGuestListsId);
        if (!$ctx) return $this->response;

        $includeDeleted = $ctx['isPrivileged']
            && in_array((string) $this->request->getGet('include_deleted'), ['1', 'true'], true);

        $model = new EventGuestModel();
        $model->where('InvitedByCompanyID', $companyGuestListsId);
        if (!$includeDeleted) $model->where('DeletedAt', null);
        $rows = $model->orderBy('FamilyName', 'ASC')->orderBy('GivenName', 'ASC')->findAll();

        $liveRows = array_values(array_filter($rows, fn($r) => empty($r['DeletedAt'])));
        $deletedRows = array_values(array_filter($rows, fn($r) => !empty($r['DeletedAt'])));

        $visibleLive = $this->dedupeGuestRows($liveRows);
        $counts = $this->countsForRows($visibleLive);
        $visibleRows = array_merge($visibleLive, $deletedRows);

        $domains = RelatedDomains::forList($ctx['company']);
        $counts['related_full'] = 0;
        foreach ($visibleLive as $r) {
            if (EventGuestModel::normalizeType($r['Type'] ?? '') !== EventGuestModel::TYPE_EXHIBITOR
                && RelatedDomains::match($r['Email'] ?? '', $domains) !== null) $counts['related_full']++;
        }
        $domainList = [];
        foreach ($domains as $d => $why) $domainList[] = ['domain' => $d, 'source' => $why];
        $relatedAttendees = $ctx['registrationModel'] === 'attendee_paid'
            ? $this->relatedAttendees($ctx['company'], $companyGuestListsId, $domains)
            : [];

        return $this->response->setJSON([
            'event_id' => (int) ($ctx['company']['EventID'] ?? 0),
            'data'   => array_map(function ($r) use ($ctx, $domains) {
                $api = $this->withRelated($this->dbToApi($r, $ctx['isPrivileged']), $r, $domains);
                $allowed = $this->canManagePaidGuest($ctx, $r);
                $api['can_edit_profile'] = $allowed;
                $api['can_remove'] = $allowed;
                return $api;
            }, $visibleRows),
            'related_domains' => $domainList,
            'related_attendees' => $relatedAttendees,
            'counts' => $counts,
            'duplicate_count' => max(0, count($liveRows) - count($visibleLive)),
            'limits' => [
                'invite_count'   => $ctx['company']['InviteCount'] !== null ? (int) $ctx['company']['InviteCount'] : null,
                'employee_count' => $ctx['company']['EmployeeCount'] !== null ? (int) $ctx['company']['EmployeeCount'] : null,
                'banquet_count'  => $ctx['company']['BanquetCount'] !== null ? (int) $ctx['company']['BanquetCount'] : null,
                'golf_count'     => ($ctx['company']['GolfCount'] ?? null) !== null ? (int) $ctx['company']['GolfCount'] : null,
            ],
            'golf_enabled' => $ctx['golfEnabled'] ? 1 : 0,
            'registration_model' => $ctx['registrationModel'],
            'comp' => [
                'limits' => CompAllowance::limits($ctx['company']),
                'used'   => CompAllowance::used($companyGuestListsId),
            ],
            'event_locked' => $ctx['eventLocked'],
            'is_privileged' => $ctx['isPrivileged'] ? 1 : 0,
        ]);
    }

    /** Adds related_match (reason or null) for Full Conference guests. */
    private function withRelated(array $api, array $row, array $domains): array
    {
        $api['related_match'] = EventGuestModel::normalizeType($row['Type'] ?? '') === EventGuestModel::TYPE_EXHIBITOR
            ? null
            : RelatedDomains::match($row['Email'] ?? '', $domains);
        return $api;
    }

    /**
     * GET /api/v1/events/{eventId}/guests — every live guest at the event across
     * all live guest lists. Admins and the event's Event Manager only.
     */
    public function eventIndex(int $eventId)
    {
        $actorId = ApiAuthContext::actingUserId();
        if (!$actorId) return $this->jsonError(401, 'acting_user_required');
        $isAdmin = (new UserModuleModel())->userHasModule($actorId, 'admin');
        if (!$isAdmin && !(new EventModel())->isEventManagerForEvent((int) $actorId, $eventId)) {
            return $this->jsonError(403, 'forbidden');
        }
        $lists = (new CompanyGuestListsModel())->where('EventID', $eventId)->findAll();
        if (!$lists) return $this->response->setJSON(['data' => [], 'lists' => []]);
        $byId = [];
        $domainsById = [];
        foreach ($lists as $l) {
            $id = (int) $l['CompanyID'];
            $byId[$id] = $l;
            $domainsById[$id] = RelatedDomains::forList($l);
        }
        // Cancelled/removed (soft-deleted) guests are returned only on request,
        // so badge printing, Mailchimp sync and adjustments keep active rows.
        $includeDeleted = in_array((string) $this->request->getGet('include_deleted'), ['1', 'true'], true);
        $model = (new EventGuestModel())->whereIn('InvitedByCompanyID', array_keys($byId));
        if (!$includeDeleted) $model->where('DeletedAt', null);
        $rows = $model
            ->orderBy('FamilyName', 'ASC')->orderBy('GivenName', 'ASC')->findAll();
        $out = [];
        foreach ($rows as $r) {
            $lid = (int) $r['InvitedByCompanyID'];
            $api = $this->withRelated($this->dbToApi($r, true), $r, $domainsById[$lid] ?? []);
            $api['list_name'] = (string) ($byId[$lid]['Company'] ?: $byId[$lid]['Name'] ?? '');
            $api['added'] = $r['Added'] ?? null;
            $out[] = $api;
        }
        $listOut = [];
        foreach ($byId as $id => $l) $listOut[] = ['id' => $id, 'name' => (string) ($l['Company'] ?: $l['Name'])];
        return $this->response->setJSON(['data' => $out, 'lists' => $listOut]);
    }

    /** POST /api/v1/company-guest-lists/{id}/guests */
    public function create(int $companyGuestListsId)
    {
        $ctx = $this->loadContext($companyGuestListsId);
        if (!$ctx) return $this->response;
        if ($ctx['eventLocked'] && !$ctx['isPrivileged']) return $this->jsonError(423, 'event_locked');

        $payload = (array) $this->request->getJSON(true);
        if ($ctx['attendeePaid'] && !$ctx['isPrivileged']) {
            $payload = array_intersect_key($payload, array_flip([
                'given_name', 'family_name', 'nickname', 'native_name', 'email', 'company', 'comp_type',
            ]));
        }
        $row     = $this->apiToDb($payload);
        if (!$ctx['isPrivileged']) unset($row['NoShow']);
        $row['InvitedByCompanyID'] = $companyGuestListsId;
        $row['EventYear'] = (string) ($ctx['company']['EventYear'] ?? $ctx['company']['Year'] ?? '');
        if (empty($row['Company']) && empty($row['CN_Company']) && !empty($ctx['company']['Company'])) {
            $row['Company'] = $ctx['company']['Company'];
        }

        $row['Type'] = EventGuestModel::normalizeType($row['Type'] ?? EventGuestModel::TYPE_PROFESSIONAL);
        // EXPO may only be chosen by admins / event managers.
        if ($row['Type'] === EventGuestModel::TYPE_EXPO && !$ctx['isPrivileged']) {
            $row['Type'] = EventGuestModel::TYPE_PROFESSIONAL;
        }

        // Attendee Paid: every coordinator entry is a complimentary type with a
        // strict limit; admins / event managers may add non-complimentary rows.
        $compType = null;
        unset($row['CompType']);
        if ($ctx['attendeePaid']) {
            $compType = (string) ($payload['comp_type'] ?? '');
            if ($compType === '' && $ctx['isPrivileged']) {
                $compType = null;
            } elseif (!CompAllowance::isType($compType)) {
                return $this->jsonError(422, 'comp_type_required');
            }
            if ($compType !== null) $row = CompAllowance::applyToGuest($row, $compType);
        }

        // SignupType: privileged users may choose; everyone else is a coordinator entry.
        $signup = (string) ($row['SignupType'] ?? '');
        if (!$ctx['isPrivileged'] || !in_array($signup, self::SIGNUP_TYPES, true)) {
            $signup = 'Exhibitor Coordinator';
        }
        $row['SignupType'] = $signup;

        // Related is derived from Type: Exhibitor Staff => 1, Professional => 0.
        $row['Related'] = $row['Type'] === EventGuestModel::TYPE_EXHIBITOR ? 1 : 0;
        $row['NameOnBadge'] = EventGuestModel::badgeName($row['Nickname'] ?? null, $row['GivenName'] ?? null);
        if ($ctx['attendeePaid']) $row['BanquetCompanyID'] = null;

        if (!array_key_exists('Email', $row) || $row['Email'] === null) $row['Email'] = '';
        $row['Email'] = EventGuestModel::normalizeEmail($row['Email']);

        $errors = $this->validateRequired($row, $ctx['attendeePaid']);
        if ($errors !== []) return $this->jsonError(422, 'validation_failed', $errors);

        $model     = new EventGuestModel();
        $eventYear = (string) $row['EventYear'];

        // One person (by email) per event, across every company list.
        if ($model->liveByEmailInEvent($eventYear, $row['Email'], null, $companyGuestListsId)) {
            return $this->jsonError(409, 'already_attending', ['message' => 'This email is already registered for this event']);
        }

        $banquet = !$ctx['attendeePaid'] && isset($payload['banquet']) && (int) $payload['banquet'] === 1;
        $row['BanquetCompanyID'] = $banquet ? $companyGuestListsId : null;
        $golf = $ctx['golfEnabled'] && isset($payload['golf']) && (int) $payload['golf'] === 1;
        $row['GolfCompanyID'] = $golf ? $companyGuestListsId : null;
        $row['AddedBy']   = $ctx['actorId'];
        $row['UpdatedBy'] = $ctx['actorId'];
        $row['AddedIP']   = $this->clientIp();
        $row['UpdatedIP'] = $row['AddedIP'];
        $row['DeletedAt'] = null;

        if (!$ctx['attendeePaid']) {
            $check = $this->checkLimits($companyGuestListsId, $ctx['company'], $row, null);
            if ($check !== null) return $check;
        }

        // Strict complimentary limit, checked under a row lock on the list so
        // two coordinators cannot both take the last pass.
        $db = db_connect('registration');
        $tx = false;
        if ($compType !== null) {
            $db->transBegin();
            $tx = true;
            $chk = CompAllowance::lockAndCheck($companyGuestListsId, $compType);
            if (!$chk['ok']) {
                $db->transRollback();
                return $this->jsonError(422, 'comp_limit_reached', [
                    'comp_type' => $compType, 'limit' => $chk['limit'], 'current' => $chk['used'],
                    'message' => 'All ' . CompAllowance::TYPES[$compType]['label'] . ' complimentary registrations have been used.',
                ]);
            }
        }
        $result = $this->insertOrRestoreGuest($model, $row, $eventYear, $companyGuestListsId, $ctx);
        if ($tx) {
            if ($this->response->getStatusCode() >= 400) $db->transRollback(); else $db->transCommit();
        }
        return $result;
    }

    /** Inserts the guest, or restores a removed row for the same email. */
    private function insertOrRestoreGuest(EventGuestModel $model, array $row, string $eventYear, int $companyGuestListsId, array $ctx)
    {
        // Re-adding a previously removed person restores their row instead of
        // creating a second one, keeping history and bounce state intact.
        $deleted = $model->deletedByEmailInEvent($eventYear, $row['Email'], $companyGuestListsId);
        if ($deleted) {
            $guestId  = (int) $deleted['GuestID'];
            $note     = $this->restoreNote($deleted, $companyGuestListsId);
            $update   = $row;
            unset($update['AddedBy'], $update['AddedIP']);
            $update['InvitedByCompanyID'] = $companyGuestListsId;
            $update['DeletedAt'] = null;
            $update['DeletedBy'] = null;
            $update['DeletedIP'] = null;
            if ($note !== null) {
                $update['OfficeNotes'] = $this->appendNote($deleted['OfficeNotes'] ?? null, $note);
            }
            if (!$model->update($guestId, $update)) {
                return $this->jsonError(422, 'restore_failed', $model->errors());
            }
            return $this->response->setStatusCode(200)
                ->setJSON(['data' => $this->dbToApi($model->find($guestId), $ctx['isPrivileged']), 'restored' => 1]);
        }

        try {
            $id = $model->insert($row, true);
        } catch (\Throwable $e) {
            log_message('error', 'guests insert failed: ' . $e->getMessage());
            return $this->jsonError(422, 'db_insert_failed', ['message' => $e->getMessage()]);
        }
        if (!$id) return $this->jsonError(422, 'insert_failed', $model->errors());
        return $this->response->setStatusCode(201)
            ->setJSON(['data' => $this->dbToApi($model->find($id), $ctx['isPrivileged'])]);

    }

    /** PUT /api/v1/guests/{id} */
    public function update(int $guestId)
    {
        $model = new EventGuestModel();
        $existing = $model->find($guestId);
        if (!$existing) return $this->jsonError(404, 'not_found');
        $companyId = (int) ($existing['InvitedByCompanyID'] ?? 0);
        if ($companyId <= 0) return $this->jsonError(422, 'guest_not_associated_with_company');
        $ctx = $this->loadContext($companyId);
        if (!$ctx) return $this->response;
        if ($ctx['eventLocked'] && !$ctx['isPrivileged']) return $this->jsonError(423, 'event_locked');
        if (!empty($existing['DeletedAt'])) return $this->jsonError(409, 'guest_removed');

        $payload = (array) $this->request->getJSON(true);

        if ($ctx['attendeePaid'] && !$this->canManagePaidGuest($ctx, $existing)) {
            return $this->jsonError(403, 'registration_manager_scope');
        }
        // Attendee Paid managers edit profile/contact fields only. Package,
        // allotment, banquet/golf, payment and audit fields are never accepted.
        if ($ctx['attendeePaid'] && !$ctx['isPrivileged']) {
            $payload = array_intersect_key($payload, array_flip([
                'given_name', 'family_name', 'nickname', 'native_name', 'email', 'company',
                'cn_company', 'title', 'mobile', 'wechat_id', 'kakao_id',
                'work_phone', 'country',
            ]));
        } elseif (!$ctx['isPrivileged']) {
            foreach (self::PRIVILEGED_API_FIELDS as $f) unset($payload[$f]);
        }

        // Paid registrations (an order and no complimentary type): the pass is
        // changed only through Registration Adjustment so payment stays balanced.
        if (self::isPaidRegistration($existing)) {
            $cur = ['guest_type' => (string) ($existing['Type'] ?? ''), 'tutorial' => (string) ($existing['Tutorial'] ?? ''), 'comp_type' => ''];
            foreach ($cur as $f => $v) {
                if (array_key_exists($f, $payload) && (string) ($payload[$f] ?? '') !== $v) {
                    return $this->jsonError(409, 'paid_registration_locked', ['message' => 'Paid registration — change the pass through Registration Adjustment.']);
                }
            }
        }

        $row = $this->apiToDb($payload);

        if (array_key_exists('Type', $row)) {
            $row['Type'] = EventGuestModel::normalizeType($row['Type']);
        }
        if (array_key_exists('SignupType', $row) && !in_array((string) $row['SignupType'], self::SIGNUP_TYPES, true)) {
            unset($row['SignupType']);
        }
        // Related is derived from Type, never taken from the payload.
        if (array_key_exists('Type', $row)) {
            $row['Related'] = $row['Type'] === EventGuestModel::TYPE_EXHIBITOR ? 1 : 0;
        } else {
            unset($row['Related']);
        }
        if (array_key_exists('banquet', $payload)) {
            $row['BanquetCompanyID'] = ((int) $payload['banquet']) === 1 ? $companyId : null;
        }
        if (array_key_exists('golf', $payload)) {
            $row['GolfCompanyID'] = ($ctx['golfEnabled'] && ((int) $payload['golf']) === 1) ? $companyId : null;
        }
        if (array_key_exists('Email', $row)) {
            $row['Email'] = EventGuestModel::normalizeEmail($row['Email']);
        }

        if (array_key_exists('GivenName',$row) || array_key_exists('Nickname',$row)) $row['NameOnBadge'] = EventGuestModel::badgeName($row['Nickname'] ?? $existing['Nickname'] ?? null, $row['GivenName'] ?? $existing['GivenName'] ?? null);
        $row['UpdatedBy'] = $ctx['actorId'];
        $row['UpdatedIP'] = $this->clientIp();

        // Attendee Paid: the complimentary type decides Type / Tutorial.
        $compChange = null;
        unset($row['CompType']);
        if ($ctx['attendeePaid'] && array_key_exists('comp_type', $payload)) {
            $ct = (string) ($payload['comp_type'] ?? '');
            if ($ct === '' && $ctx['isPrivileged']) {
                $row['CompType'] = null;
            } elseif (!CompAllowance::isType($ct)) {
                return $this->jsonError(422, 'comp_type_required');
            } else {
                $row = CompAllowance::applyToGuest($row, $ct);
                if ($ct !== (string) ($existing['CompType'] ?? '')) $compChange = $ct;
            }
        }
        if ($ctx['attendeePaid'] && !$ctx['isPrivileged']) {
            // Coordinators change the pass only through comp_type.
            if (!array_key_exists('CompType', $row) && !empty($existing['CompType'])) {
                unset($row['Type'], $row['Related'], $row['Tutorial']);
            }
        }

        $candidate = array_merge($existing, $row);

        $errors = $this->validateRequired($candidate, $ctx['attendeePaid']);
        if ($errors !== []) return $this->jsonError(422, 'validation_failed', $errors);

        $clash = $model->liveByEmailInEvent(
            (string) ($candidate['EventYear'] ?? ''),
            (string) $candidate['Email'],
            $guestId,
            $companyId
        );
        if ($clash) {
            return $this->jsonError(409, 'already_attending', ['message' => 'This email is already registered for this event']);
        }


        if (!$ctx['attendeePaid']) {
            $check = $this->checkLimits($companyId, $ctx['company'], $candidate, $guestId);
            if ($check !== null) return $check;
        }

        $db = db_connect('registration');
        if ($compChange !== null) {
            $db->transBegin();
            $chk = CompAllowance::lockAndCheck($companyId, $compChange, $guestId);
            if (!$chk['ok']) {
                $db->transRollback();
                return $this->jsonError(422, 'comp_limit_reached', [
                    'comp_type' => $compChange, 'limit' => $chk['limit'], 'current' => $chk['used'],
                    'message' => 'All ' . CompAllowance::TYPES[$compChange]['label'] . ' complimentary registrations have been used.',
                ]);
            }
            if (!$model->update($guestId, $row)) { $db->transRollback(); return $this->jsonError(422, 'update_failed', $model->errors()); }
            $db->transCommit();
        } elseif (!$model->update($guestId, $row)) {
            return $this->jsonError(422, 'update_failed', $model->errors());
        }
        $badgeChanged = false;
        if ((int) ($existing['BadgePrintCount'] ?? 0) > 0) {
            foreach (['GivenName','FamilyName','Nickname','Company','Email'] as $field) if (array_key_exists($field,$row) && (string)($row[$field]??'') !== (string)($existing[$field]??'')) $badgeChanged = true;
        }
        return $this->response->setJSON(['data' => $this->dbToApi($model->find($guestId), $ctx['isPrivileged']), 'badge_notice'=>$badgeChanged]);
    }

    /** POST /api/v1/guests/{id}/banquet  body: { banquet: 0|1 } */
    public function banquet(int $guestId)
    {
        $model = new EventGuestModel();
        $existing = $model->find($guestId);
        if (!$existing) return $this->jsonError(404, 'not_found');
        $companyId = (int) ($existing['InvitedByCompanyID'] ?? 0);
        $ctx = $this->loadContext($companyId);
        if (!$ctx) return $this->response;
        if ($ctx['eventLocked'] && !$ctx['isPrivileged']) return $this->jsonError(423, 'event_locked');
        if ($ctx['attendeePaid'] && !$ctx['isPrivileged']) return $this->jsonError(403, 'profile_edit_only');
        if (!empty($existing['DeletedAt'])) return $this->jsonError(409, 'guest_removed');

        $payload = (array) $this->request->getJSON(true);
        $on = (int) ($payload['banquet'] ?? 0) === 1;

        $candidate = $existing;
        $candidate['BanquetCompanyID'] = $on ? $companyId : null;
        $check = $this->checkLimits($companyId, $ctx['company'], $candidate, $guestId);
        if ($check !== null) return $check;

        $model->update($guestId, [
            'BanquetCompanyID' => $on ? $companyId : null,
            'UpdatedBy'        => $ctx['actorId'],
            'UpdatedIP'        => $this->clientIp(),
        ]);
        return $this->response->setJSON(['data' => $this->dbToApi($model->find($guestId), $ctx['isPrivileged'])]);
    }

    /** POST /api/v1/guests/{id}/golf  body: { golf: 0|1 } */
    public function golf(int $guestId)
    {
        $model = new EventGuestModel();
        $existing = $model->find($guestId);
        if (!$existing) return $this->jsonError(404, 'not_found');
        $companyId = (int) ($existing['InvitedByCompanyID'] ?? 0);
        $ctx = $this->loadContext($companyId);
        if (!$ctx) return $this->response;
        if (!$ctx['golfEnabled']) return $this->jsonError(422, 'golf_disabled');
        if ($ctx['attendeePaid'] && !$ctx['isPrivileged']) return $this->jsonError(403, 'profile_edit_only');
        if ($ctx['eventLocked'] && !$ctx['isPrivileged']) return $this->jsonError(423, 'event_locked');
        if (!empty($existing['DeletedAt'])) return $this->jsonError(409, 'guest_removed');

        $payload = (array) $this->request->getJSON(true);
        $on = (int) ($payload['golf'] ?? 0) === 1;

        $candidate = $existing;
        $candidate['GolfCompanyID'] = $on ? $companyId : null;
        $check = $this->checkLimits($companyId, $ctx['company'], $candidate, $guestId);
        if ($check !== null) return $check;

        $model->update($guestId, [
            'GolfCompanyID' => $on ? $companyId : null,
            'UpdatedBy'     => $ctx['actorId'],
            'UpdatedIP'     => $this->clientIp(),
        ]);
        return $this->response->setJSON(['data' => $this->dbToApi($model->find($guestId), $ctx['isPrivileged'])]);
    }

    /** DELETE /api/v1/guests/{id} — soft delete */
    public function delete(int $guestId)
    {
        $model = new EventGuestModel();
        $existing = $model->find($guestId);
        if (!$existing) return $this->jsonError(404, 'not_found');
        $ctx = $this->loadContext((int) ($existing['InvitedByCompanyID'] ?? 0));
        if (!$ctx) return $this->response;
        if ($ctx['eventLocked'] && !$ctx['isPrivileged']) return $this->jsonError(423, 'event_locked');
        if ($ctx['attendeePaid'] && !$ctx['isPrivileged']) return $this->jsonError(403, 'use_registration_cancellation', ['message'=>'Contact Office or use the complimentary registration cancellation action before the On-Site date.']);

        $model->update($guestId, [
            'DeletedAt' => date('Y-m-d H:i:s'),
            'DeletedBy' => $ctx['actorId'],
            'DeletedIP' => $this->clientIp(),
        ]);
        return $this->response->setStatusCode(204);
    }

    /**
     * POST /api/v1/guests/{id}/move  {list_id}
     * Admins / event managers move a live guest to another active list of the same event.
     */
    public function move(int $guestId)
    {
        $model = new EventGuestModel();
        $existing = $model->find($guestId);
        if (!$existing || !empty($existing['DeletedAt'])) return $this->jsonError(404, 'not_found');
        $fromId = (int) ($existing['InvitedByCompanyID'] ?? 0);
        $ctx = $this->loadContext($fromId);
        if (!$ctx) return $this->response;
        if (!$ctx['isPrivileged']) return $this->jsonError(403, 'admin_required');

        $toId = (int) (($this->request->getJSON(true) ?? [])['list_id'] ?? 0);
        if ($toId <= 0 || $toId === $fromId) return $this->jsonError(422, 'invalid_list');
        $to = (new CompanyGuestListsModel())->find($toId);
        if (!$to || !empty($to['DeletedAt'])) return $this->jsonError(404, 'list_not_found');
        $fromEvent = (int) ($ctx['company']['EventID'] ?? 0);
        if ($fromEvent <= 0 || (int) ($to['EventID'] ?? 0) !== $fromEvent) return $this->jsonError(422, 'different_event');
        $toCtx = $this->loadContext($toId);
        if (!$toCtx) return $this->response;

        $email = EventGuestModel::normalizeEmail($existing['Email'] ?? '');
        if ($email !== '') {
            $dup = $model->where('InvitedByCompanyID', $toId)->where('DeletedAt', null)
                ->where('LOWER(TRIM(Email))', $email)->where('GuestID !=', $guestId)->countAllResults();
            if ($dup > 0) return $this->jsonError(409, 'already_attending', ['message' => 'That guest list already has this email']);
        }

        $upd = [
            'InvitedByCompanyID' => $toId,
            'BanquetCompanyID'   => !empty($existing['BanquetCompanyID']) ? $toId : null,
            'GolfCompanyID'      => !empty($existing['GolfCompanyID']) ? $toId : null,
            'UpdatedBy'          => $ctx['actorId'],
            'UpdatedIP'          => $this->clientIp(),
        ];
        $sim = array_merge($existing, $upd);
        $force = !empty(($this->request->getJSON(true) ?? [])['force']);
        $compType = (string) ($existing['CompType'] ?? '');
        $db = db_connect('registration');
        $locked = false;
        if ($toCtx['attendeePaid'] && CompAllowance::isType($compType)) {
            // Strict complimentary allotment on the destination list, under its row lock.
            $db->transBegin();
            $locked = true;
            $chk = CompAllowance::lockAndCheck($toId, $compType, $guestId);
            if (!$chk['ok'] && !$force) {
                $db->transRollback();
                return $this->jsonError(422, 'comp_limit_reached', [
                    'comp_type' => $compType, 'limit' => $chk['limit'], 'current' => $chk['used'],
                    'message' => 'That list has used all its ' . CompAllowance::TYPES[$compType]['label'] . ' complimentary registrations.',
                ]);
            }
        } elseif (!$toCtx['attendeePaid'] || $compType === '') {
            if (!$toCtx['attendeePaid']) {
                $check = $this->checkLimits($toId, $to, $sim, $guestId);
                if ($check !== null && !$force) return $check;
            }
        }

        $fromName = (string) ($ctx['company']['Company'] ?: $ctx['company']['Name']);
        $toName   = (string) ($to['Company'] ?: $to['Name']);
        $upd['OfficeNotes'] = $this->appendNote($existing['OfficeNotes'] ?? null,
            sprintf('Moved from guest list "%s" (#%d) to "%s" (#%d) by user %d on %s', $fromName, $fromId, $toName, $toId, $ctx['actorId'], date('Y-m-d H:i')));
        if (!$model->update($guestId, $upd)) {
            if ($locked) $db->transRollback();
            return $this->jsonError(422, 'move_failed', $model->errors());
        }
        if ($locked) $db->transCommit();
        return $this->response->setJSON(['data' => $this->dbToApi($model->find($guestId), true)]);
    }

    /** Attendee Paid managers may touch only their own additions or complimentary guests. */
    private function canManagePaidGuest(array $ctx, array $guest): bool
    {
        if ($ctx['isPrivileged']) return true;
        if (!$ctx['attendeePaid']) return true;
        return (int) ($guest['AddedBy'] ?? 0) === (int) $ctx['actorId']
            || CompAllowance::isType((string) ($guest['CompType'] ?? ''));
    }

    /** A paid registration has an order (or a recorded payment) and no complimentary type. */
    private static function isPaidRegistration(array $g): bool
    {
        if (!empty($g['CompType'])) return false;
        return !empty($g['RegistrationOrderID']) || (float) ($g['PaidAmount'] ?? 0) > 0;
    }

    /** POST /api/v1/guests/{id}/restore — admin / event manager only */
    public function restore(int $guestId)
    {
        $model = new EventGuestModel();
        $existing = $model->find($guestId);
        if (!$existing) return $this->jsonError(404, 'not_found');
        $companyId = (int) ($existing['InvitedByCompanyID'] ?? 0);
        $ctx = $this->loadContext($companyId);
        if (!$ctx) return $this->response;
        if (!$ctx['isPrivileged']) return $this->jsonError(403, 'admin_required');
        if (empty($existing['DeletedAt'])) {
            return $this->response->setJSON(['data' => $this->dbToApi($existing, true)]);
        }

        $candidate = $existing;
        $candidate['DeletedAt'] = null;
        if ($model->liveByEmailInEvent((string) ($candidate['EventYear'] ?? ''), (string) ($candidate['Email'] ?? ''), $guestId, $companyId)) {
            return $this->jsonError(409, 'already_attending', ['message' => 'This email is already registered for this event']);
        }

        $check = $this->checkLimits($companyId, $ctx['company'], $candidate, $guestId);
        if ($check !== null) return $check;

        $model->update($guestId, [
            'DeletedAt' => null,
            'DeletedBy' => null,
            'DeletedIP' => null,
            'UpdatedBy' => $ctx['actorId'],
            'UpdatedIP' => $this->clientIp(),
        ]);
        return $this->response->setJSON(['data' => $this->dbToApi($model->find($guestId), true)]);
    }

    /**
     * POST /api/v1/guests/mark-bounced — service-only HMAC.
     * body: { email, message_id, event?: 'bounced'|'complained'|'unsubscribed',
     *         reason?: string, permanent?: bool }
     * Records the delivery state and returns the guest's list managers so the
     * caller can send them a notice.
     */
    public function markBounced()
    {
        $payload = (array) $this->request->getJSON(true);
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        if ($email === '') return $this->jsonError(400, 'email_required');

        $eventName = strtolower(trim((string) ($payload['event'] ?? 'bounced')));
        $reason    = substr(trim((string) ($payload['reason'] ?? '')), 0, 255);
        $permanent = !empty($payload['permanent']);

        $model = new EventGuestModel();
        $row = $model->where('LOWER(TRIM(Email))', $email)
            ->where('DeletedAt', null)
            ->orderBy('GuestID', 'DESC')
            ->first();
        if (!$row) {
            log_message('info', 'markBounced: no guest found for ' . $email);
            return $this->response->setJSON(['ok' => true, 'marked' => false]);
        }

        $now = date('Y-m-d H:i:s');
        $update = [];
        if ($eventName === 'complained') {
            $update['ComplainedAt'] = $now;
            $update['EmailSuppressed'] = 1;
            $update['BounceReason'] = $reason ?: 'Recipient marked the message as spam';
        } elseif ($eventName === 'unsubscribed') {
            $update['EmailSuppressed'] = 1;
            $update['BounceReason'] = $reason ?: 'Recipient unsubscribed';
        } else {
            $update['BouncedAt'] = $now;
            $update['BounceReason'] = $reason ?: 'Delivery failed';
            if ($permanent) $update['EmailSuppressed'] = 1;
        }
        $model->update((int) $row['GuestID'], $update);
        log_message('info', 'markBounced: GuestID ' . $row['GuestID'] . ' (' . $eventName . ') for ' . $email);

        $companyListId = (int) ($row['InvitedByCompanyID'] ?? 0);
        return $this->response->setJSON([
            'ok'        => true,
            'marked'    => true,
            'guest_id'  => (int) $row['GuestID'],
            'suppressed' => !empty($update['EmailSuppressed']) ? 1 : 0,
            'guest'     => [
                'given_name'  => $row['GivenName'] ?? null,
                'family_name' => $row['FamilyName'] ?? null,
                'native_name' => $row['NativeName'] ?? null,
                'email'       => $row['Email'] ?? null,
                'company'     => $row['Company'] ?? null,
            ],
            'company_guest_lists_id' => $companyListId ?: null,
            'company_name' => $companyListId ? $this->companyListName($companyListId) : null,
            'managers'  => $companyListId ? $this->managerContacts($companyListId) : [],
        ]);
    }

    /** @return array<int, array{name:string,email:string}> */
    private function managerContacts(int $companyGuestListsId): array
    {
        $userIds = (new \App\Models\CompanyGuestListsManagerModel())->userIdsForCompany($companyGuestListsId);
        if (!$userIds) return [];
        $rows = (new \App\Models\UserModel())->whereIn('UserID', $userIds)->findAll();
        $out = [];
        foreach ($rows as $u) {
            $email = trim((string) ($u['Email'] ?? ''));
            if ($email === '') continue;
            $name = trim(((string) ($u['GivenName'] ?? '')) . ' ' . ((string) ($u['FamilyName'] ?? '')));
            $out[] = ['name' => $name !== '' ? $name : $email, 'email' => $email];
        }
        return $out;
    }

    private function companyListName(int $companyGuestListsId): ?string
    {
        $row = (new \App\Models\CompanyGuestListsModel())->find($companyGuestListsId);
        if (!$row) return null;
        $name = $row['Company'] ?? $row['Name'] ?? null;
        return $name !== null && trim((string) $name) !== '' ? (string) $name : null;
    }

    /**
     * Returns a Response with 422 when the write would exceed a limit; null when OK.
     * $simulatedRow uses DB column names on `guests`.
     */
    private function checkLimits(int $companyGuestListsId, array $company, array $simulatedRow, ?int $excludeId)
    {
        if (!empty($simulatedRow['DeletedAt'])) return null;

        $model = new EventGuestModel();
        $rows = $model->where('InvitedByCompanyID', $companyGuestListsId)
            ->where('DeletedAt', null)
            ->findAll();
        if ($excludeId !== null) {
            $rows = array_values(array_filter($rows, fn($row) => (int) ($row['GuestID'] ?? 0) !== $excludeId));
        }
        $simulatedRow['GuestID'] = $excludeId ?? PHP_INT_MAX;
        $rows[] = $simulatedRow;
        $counts  = $this->countsForRows($rows);
        $type    = EventGuestModel::normalizeType($simulatedRow['Type'] ?? '');
        $banquet = !empty($simulatedRow['BanquetCompanyID']);
        $golf    = !empty($simulatedRow['GolfCompanyID']);

        if (EventGuestModel::isInvitedType($type)) {
            // Invite (Full Conference/EXPO) allows up to 150% of InviteCount, rounded up.
            $limit = $company['InviteCount'];
            if ($limit !== null && $limit !== '') {
                $hardCap = (int) ceil((int) $limit * 1.5);
                if ($counts['professional'] > $hardCap) {
                    return $this->jsonError(422, 'invite_limit_reached', ['limit' => $hardCap, 'current' => $counts['professional']]);
                }
            }
        } else {
            $limit = $company['EmployeeCount'];
            if ($limit !== null && $counts['exhibitor'] > (int) $limit) {
                return $this->jsonError(422, 'employee_limit_reached', ['limit' => (int) $limit, 'current' => $counts['exhibitor']]);
            }
        }
        if ($banquet) {
            $limit = $company['BanquetCount'];
            if ($limit !== null && $counts['banquet'] > (int) $limit) {
                return $this->jsonError(422, 'banquet_limit_reached', ['limit' => (int) $limit, 'current' => $counts['banquet']]);
            }
        }
        if ($golf) {
            $limit = $company['GolfCount'] ?? null;
            if ($limit !== null && $limit !== '' && $counts['golf'] > (int) $limit) {
                return $this->jsonError(422, 'golf_limit_reached', ['limit' => (int) $limit, 'current' => $counts['golf']]);
            }
        }
        return null;
    }
}
