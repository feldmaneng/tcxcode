<?php
namespace App\Controllers\Api\V1;

use App\Models\CompanyGuestListsManagerModel;
use App\Models\CompanyGuestListsModel;
use App\Models\ContactModel;
use App\Models\EventGuestModel;
use App\Models\EventModel;
use App\Models\LogoModel;
use App\Models\UserModel;


/**
 * Public guest registration — accessed via a unique token, no acting user.
 *
 * The endpoints sit behind the HMAC service-key filter so only the TanStack
 * server can call them. The token itself is the only credential.
 */
class PublicGuestRegistrationController extends BaseApiController
{
    private const KIND_FULL_CONF = 'full-conference';
    private const KIND_EXHIBITOR = 'exhibitor-staff';
    /** Attendee Paid complimentary kinds (exhibitor-staff is shared). */
    private const COMP_KINDS = ['prof-tutorial', 'prof-no-tutorial', 'expo-only'];
    private const KINDS = [self::KIND_FULL_CONF, self::KIND_EXHIBITOR, 'prof-tutorial', 'prof-no-tutorial', 'expo-only'];

    private const INPUT_FIELD_MAP = [
        'given_name'  => 'GivenName',
        'family_name' => 'FamilyName',
        'native_name' => 'NativeName',
        'email'       => 'Email',
        'company'     => 'Company',
        'cn_company'  => 'CN_Company',
        'title'       => 'Title',
        'mobile'      => 'Mobile',
        'wechat_id'   => 'WeChatID',
        'kakao_id'    => 'KakaoID',
    ];

    private const OUTPUT_FIELD_MAP = [
        'id'                     => 'GuestID',
        'company_guest_lists_id' => 'InvitedByCompanyID',
        'given_name'             => 'GivenName',
        'family_name'            => 'FamilyName',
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
    ];

    private function guestDbToApi(array $row): array
    {
        $out = [];
        foreach (self::OUTPUT_FIELD_MAP as $api => $db) {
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
        $out['deleted'] = !empty($row['DeletedAt']) ? 1 : 0;
        foreach (['id', 'company_guest_lists_id', 'banquet', 'golf', 'added_by', 'updated_by', 'deleted_by', 'related'] as $k) {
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
            if (!isset(self::INPUT_FIELD_MAP[$k])) continue;
            $out[self::INPUT_FIELD_MAP[$k]] = $v;
        }
        return $out;
    }

    private function clientIp(): string
    {
        return substr((string) $this->request->getIPAddress(), 0, 45);
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function normalizeGuestText($value): string
    {
        $value = strtolower(trim((string) $value));
        return preg_replace('/\s+/', ' ', $value) ?? $value;
    }

    private function loadCompany(string $token, string $kind): ?array
    {
        $model = new CompanyGuestListsModel();
        $type = \App\Libraries\CompAllowance::typeForKind($kind);
        $col = $type !== null
            ? \App\Libraries\CompAllowance::TYPES[$type]['token']
            : 'FullConfToken';
        try {
            $row = $model->where($col, $token)->first();
        } catch (\Throwable $e) {
            return null;
        }
        return $row ?: null;
    }

    /**
     * Resolves the event behind a public registration token.
     *
     * Several events can share the same Year (e.g. Mesa / China / Korea 2026),
     * so a bare Year lookup can return the wrong row and, with it, the wrong
     * guest-form language toggles. Order of preference:
     *   1. explicit event_id from the caller (link generated with ?e=)
     *   2. companyguestlists.EventID recorded by the internal guest-list page
     *   3. the year's guest-list-enabled event, then the first match
     */
    private function loadEvent(int $year, ?int $eventId = null, ?array $company = null): ?array
    {
        $model = new EventModel();

        foreach ([$eventId, isset($company['EventID']) ? (int) $company['EventID'] : 0] as $candidate) {
            $candidate = (int) $candidate;
            if ($candidate <= 0) continue;
            $row = $model->where('EventID', $candidate)->first();
            // Year is only a sanity check; a recorded EventID wins when it matches.
            if ($row && ($year <= 0 || (int) ($row['Year'] ?? 0) === $year)) return $row;
        }

        if ($year <= 0) return null;

        $row = $model->where('Year', $year)->where('GuestListEnabled', 1)->first();
        if ($row) return $row;

        return $model->where('Year', $year)->first() ?: null;
    }


    /** Optional ?event_id= disambiguator sent by the public registration page. */
    private function requestedEventId(): ?int
    {
        $raw = $this->request->getGet('event_id');
        $id  = (int) $raw;
        return $id > 0 ? $id : null;
    }

    private function liveCounts(int $companyGuestListsId): array
    {
        return (new EventGuestModel())->countsForCompany($companyGuestListsId);
    }

    /** Closed status when the event is closed or its Exhibitor Portal is off; null otherwise. */
    private function portalStatus(array $event): ?array
    {
        $em = new EventModel();
        $id = (int) ($event['EventID'] ?? 0);
        if ($em->exhibitorAccessible($id)) return null;
        return $em->exhibitorBlockReason($id) === 'event_closed'
            ? ['status' => 'closed', 'message' => 'Registration for this event is closed. Please contact Office@testconx.org for assistance.']
            : ['status' => 'closed', 'message' => 'Registration for this event is not open yet. Please contact Office@testconx.org for assistance.'];
    }

    /** Complimentary type for this link, or null for Exhibitor Hosted links. */
    private function compTypeFor(string $kind, array $event): ?string
    {
        if (!\App\Libraries\CompAllowance::isAttendeePaid($event)) return null;
        return \App\Libraries\CompAllowance::typeForKind($kind);
    }

    /**
     * Guest whose complimentary pass is already reserved on this list and not yet
     * completed. Only the HMAC service caller may name one: by the guest ID from a
     * verified personal invitation, or by the attendee email at submission (the
     * same rule registerFullComplimentary applies). Never trusts another list,
     * another pass type, a deleted guest or a completed registration.
     */
    private function reservedGuestId(array $company, string $type): ?int
    {
        if ((\App\Libraries\ApiAuthContext::get()['type'] ?? '') !== 'hmac') return null;
        $companyId = (int) $company['CompanyID'];
        $id    = (int) $this->request->getGet('reserved_guest_id');
        $email = EventGuestModel::normalizeEmail((string) ($this->request->getGet('reserved_email') ?? ''));
        $model = new EventGuestModel();
        $guest = null;
        if ($id > 0) $guest = $model->find($id);
        elseif ($email !== '') $guest = $model->liveByEmailInEvent((string) ($company['EventYear'] ?? $company['Year'] ?? ''), $email, null, $companyId);
        if (!$guest || (int) ($guest['InvitedByCompanyID'] ?? 0) !== $companyId || ($guest['CompType'] ?? '') !== $type
            || !empty($guest['DeletedAt']) || !empty($guest['RegistrationOrderID']) || !empty($guest['RegistrationOrderAttendeeID'])) return null;
        return (int) $guest['GuestID'];
    }

    private function compStatus(string $type, array $company, ?array $manager, ?int $reservedGuestId = null): array
    {
        $CA = \App\Libraries\CompAllowance::class;
        $limit = $CA::limits($company)[$type] ?? 0;
        // A reserved guest finishing their own pass is not competing for a free one.
        $used  = $CA::used((int) $company['CompanyID'], $reservedGuestId)[$type] ?? 0;
        if ($used >= (int) $limit) {
            $name = $manager ? trim(($manager['given_name'] ?? '') . ' ' . ($manager['family_name'] ?? '')) : '';
            $mgr = $name !== '' && !empty($manager['email']) ? $name . ' at ' . $manager['email'] : 'Office@testconx.org';
            return ['status' => 'exceeded', 'message' => 'Registration for ' . ($company['Company'] ?? $company['Name']) . ' has reached its complimentary ' . $CA::TYPES[$type]['label'] . ' allotment. Please contact ' . $mgr . ' for assistance.'];
        }
        return ['status' => 'open', 'message' => ''];
    }

    private function statusFor(string $kind, array $company, array $counts, ?array $manager = null): array
    {
        if ($kind === self::KIND_FULL_CONF) {
            $limit = $company['InviteCount'];
            if ($limit !== null && $limit !== '' && $counts['professional'] >= (int) ceil((int) $limit * 1.5)) {
                return ['status' => 'paused', 'message' => 'Registration for ' . ($company['Company'] ?? $company['Name']) . ' has been temporarily paused. Please contact Office@testconx.org for assistance.'];
            }
        } else {
            $limit = $company['EmployeeCount'];
            if ($limit !== null && $limit !== '' && $counts['exhibitor'] >= (int) $limit) {
                $name = $manager
                    ? trim(($manager['given_name'] ?? '') . ' ' . ($manager['family_name'] ?? ''))
                    : '';
                $mgr = $name !== '' && !empty($manager['email'])
                    ? $name . ' at ' . $manager['email']
                    : 'Office@testconx.org';
                return ['status' => 'exceeded', 'message' => 'Your company has exceeded their allotment of Exhibitor Staff badges. Please contact ' . $mgr . ' for assistance.'];
            }
        }
        return ['status' => 'open', 'message' => ''];
    }

    private function primaryManager(int $companyGuestListsId): ?array
    {
        $userIds = (new CompanyGuestListsManagerModel())->userIdsForCompany($companyGuestListsId);
        if (!$userIds) return null;
        $row = (new UserModel())->builder()
            ->select('UserID, UserName, GivenName, FamilyName, Email')
            ->whereIn('UserID', $userIds)
            ->limit(1)
            ->get()->getRowArray();
        return $row ? [
            'id'          => (int) $row['UserID'],
            'username'    => $row['UserName'],
            'given_name'  => $row['GivenName'],
            'family_name' => $row['FamilyName'],
            'email'       => $row['Email'] ?? null,
        ] : null;
    }

    /** Resolves logo URL from a selected logo, then falls back to the default logo. */
    private function resolveLogoUrl(?int $logoId): ?string
    {
        if ($logoId && $logoId > 0) {
            $logo = (new LogoModel())->find($logoId);
            if ($logo && !empty($logo['Url'])) {
                return $logo['Url'];
            }
        }
        $default = (new LogoModel())
            ->where('IsDefault', 1)
            ->where('IsActive', 1)
            ->first();
        return $default['Url'] ?? null;
    }

    /** Shapes event info for the public page. */
    private function shapeEvent(array $event): array
    {
        return [
            'id'               => (int) $event['EventID'],
            'short_name'       => $event['RegistrationShortName'] ?? '',
            'year'             => (int) ($event['Year'] ?? 0),
            'name'             => $event['Name'] ?? null,
            'full_name'        => $event['FullName'] ?? null,
            'start_date'       => $event['StartDate'] ?? null,
            'end_date'         => $event['EndDate'] ?? null,
            'city'             => $event['City'] ?? null,
            'facility'         => $event['Facility'] ?? null,
            'facility_address' => $event['FacilityAddress'] ?? null,
            'guest_form_chinese' => (int) ($event['GuestFormChinese'] ?? 0),
            'guest_form_korean'  => (int) ($event['GuestFormKorean'] ?? 0),
            'logo_url'         => $this->resolveLogoUrl(isset($event['LogoID']) ? (int) $event['LogoID'] : null),
        ];
    }


    /**
     * GET /api/v1/public/guest-reg/(:kind)/(:token)
     */
    public function getForm(string $kind, string $token)
    {
        if (!in_array($kind, self::KINDS, true)) {
            return $this->jsonError(404, 'not_found');
        }
        $company = $this->loadCompany($token, $kind);
        if (!$company) return $this->jsonError(404, 'not_found');

        $event = $this->loadEvent((int) ($company["Year"] ?? 0), $this->requestedEventId(), $company);
        if (!$event) return $this->jsonError(404, 'event_not_found');

        $compType = $this->compTypeFor($kind, $event);
        if ($compType === null && in_array($kind, self::COMP_KINDS, true)) return $this->jsonError(404, 'not_found');
        $manager = $this->primaryManager((int) $company['CompanyID']);
        $counts = $this->liveCounts((int) $company['CompanyID']);
        $status = $compType !== null
            ? $this->compStatus($compType, $company, $manager, $this->reservedGuestId($company, $compType))
            : $this->statusFor($kind, $company, $counts, $manager);
        $status = $this->portalStatus($event) ?? $status;

        return $this->response->setJSON([
            'status'       => $status['status'],
            'message'      => $status['message'],
            'company_name' => $company['Company'] ?? $company['Name'] ?? '',
            'company_id'   => (int) $company['CompanyID'],
            'registration_model' => \App\Libraries\CompAllowance::model($event),
            'event'        => $this->shapeEvent($event),
            'manager'      => $manager,
            'cc_primary'   => (int) ($company['CcPrimaryOnRegistration'] ?? 0),
            'comp_type'    => $compType,
            'comp_label'   => $compType !== null ? \App\Libraries\CompAllowance::TYPES[$compType]['label'] : null,
            'counts'       => [
                'professional' => $counts['professional'],
                'exhibitor'    => $counts['exhibitor'],
            ],
            'limits'       => [
                'invite_count'   => $company['InviteCount'] !== null && $company['InviteCount'] !== '' ? (int) $company['InviteCount'] : null,
                'employee_count' => $company['EmployeeCount'] !== null && $company['EmployeeCount'] !== '' ? (int) $company['EmployeeCount'] : null,
            ],
        ]);
    }

    /**
     * POST /api/v1/public/guest-reg/(:kind)/(:token)
     */
    public function register(string $kind, string $token)
    {
        if (!in_array($kind, self::KINDS, true)) {
            return $this->jsonError(404, 'not_found');
        }
        $company = $this->loadCompany($token, $kind);
        if (!$company) return $this->jsonError(404, 'not_found');
        $companyId = (int) $company['CompanyID'];

        $event = $this->loadEvent((int) ($company["Year"] ?? 0), $this->requestedEventId(), $company);
        if (!$event) return $this->jsonError(404, 'event_not_found');

        $compType = $this->compTypeFor($kind, $event);
        if ($compType === null && in_array($kind, self::COMP_KINDS, true)) return $this->jsonError(404, 'not_found');
        if ($compType !== null) return $this->registerFullComplimentary($company, $event, $compType);
        $manager = $this->primaryManager($companyId);
        $counts = $this->liveCounts($companyId);
        $status = $this->portalStatus($event) ?? ($compType !== null
            ? $this->compStatus($compType, $company, $manager)
            : $this->statusFor($kind, $company, $counts, $manager));
        if ($status['status'] !== 'open') {
            return $this->jsonError(423, 'registration_closed', ['message' => $status['message']]);
        }

        $payload = (array) $this->request->getJSON(true);
        $row = $this->apiToDb($payload);

        $row['InvitedByCompanyID'] = $companyId;
        $row['EventYear'] = (string) ($company['EventYear'] ?? $company['Year'] ?? '');
        $row['Type'] = $kind === self::KIND_EXHIBITOR
            ? EventGuestModel::TYPE_EXHIBITOR
            : EventGuestModel::TYPE_PROFESSIONAL;
        $row['SignupType'] = 'URL';
        $row['Related'] = $kind === self::KIND_EXHIBITOR ? 1 : 0;
        if ($compType !== null) $row = \App\Libraries\CompAllowance::applyToGuest($row, $compType);
        $row['BanquetCompanyID'] = null;
        // Golf invites are manager/admin-only; never set from the public form.
        $row['GolfCompanyID'] = null;
        $row['AddedBy'] = 0;
        $row['UpdatedBy'] = 0;
        $row['AddedIP'] = $this->clientIp();
        $row['UpdatedIP'] = $row['AddedIP'];
        $row['DeletedAt'] = null;

        $row['Email'] = EventGuestModel::normalizeEmail($row['Email'] ?? '');

        // Validation
        $errors = $this->validateRequired($row);
        if ($errors !== []) return $this->jsonError(422, 'validation_failed', $errors);

        $model     = new EventGuestModel();
        $eventYear = (string) $row['EventYear'];

        // One person (by email) per event, across every company list.
        if ($model->liveByEmailInEvent($eventYear, $row['Email'], null, $companyId)) {
            return $this->jsonError(409, 'already_attending', ['message' => 'You are already registered for this event.']);
        }

        // Contact match by email
        $contactId = $this->matchContactByEmail($row['Email'] ?? '');
        if ($contactId !== null) $row['ContactID'] = $contactId;

        if ($compType === null) return $this->saveGuest($model, $row, $eventYear, $companyId);

        // Strict complimentary limit under a row lock on the guest list.
        $db = db_connect('registration');
        $db->transBegin();
        $chk = \App\Libraries\CompAllowance::lockAndCheck($companyId, $compType);
        if (!$chk['ok']) {
            $db->transRollback();
            $st = $this->compStatus($compType, $company, $manager);
            return $this->jsonError(423, 'registration_closed', ['message' => $st['message'] ?: 'This complimentary allotment has been used.']);
        }
        $result = $this->saveGuest($model, $row, $eventYear, $companyId);
        if ($this->response->getStatusCode() >= 400) $db->transRollback(); else $db->transCommit();
        return $result;
    }

    /** HMAC service caller validates approved questions; CI4 owns the token, pass and strict allotment. */
    private function registerFullComplimentary(array $company, array $event, string $type)
    {
        if ((\App\Libraries\ApiAuthContext::get()['type'] ?? '') !== 'hmac') return $this->jsonError(401, 'hmac_required');
        $p = (array) $this->request->getJSON(true);
        if (($p['full_registration'] ?? false) !== true) return $this->jsonError(422, 'full_registration_required', ['message' => 'Please complete the full attendee registration form.']);
        foreach (['order_id', 'attendee_id'] as $key) {
            if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', (string) ($p[$key] ?? ''))) return $this->jsonError(422, 'invalid_registration_identity');
        }
        foreach (['terms', 'privacy', 'cancellation', 'recording'] as $key) if (($p[$key] ?? false) !== true) return $this->jsonError(422, 'consent_required');
        if (empty($p['registration_content_version'])) return $this->jsonError(422, 'approved_content_required');
        $row = $this->apiToDb($p);
        $row['Email'] = EventGuestModel::normalizeEmail($row['Email'] ?? '');
        $errors = $this->validateRequired($row);
        if ($errors) return $this->jsonError(422, 'validation_failed', $errors);
        $companyId = (int) $company['CompanyID'];
        $eventYear = (string) ($company['EventYear'] ?? $company['Year'] ?? '');
        $db = db_connect('registration');
        $lock = 'tcx-paid-reg:' . (int) $event['EventID'];
        if ((int) ($db->query('SELECT GET_LOCK(?,10) AS acquired', [$lock])->getRowArray()['acquired'] ?? 0) !== 1) return $this->jsonError(409, 'registration_busy');
        try {
            $db->transBegin();
            $model = new EventGuestModel();
            $old = $model->withDeleted()->where('RegistrationOrderAttendeeID', $p['attendee_id'])->first();
            if ($old) {
                if (($old['RegistrationOrderID'] ?? '') !== $p['order_id'] || (int) $old['InvitedByCompanyID'] !== $companyId || ($old['CompType'] ?? '') !== $type || !empty($old['DeletedAt'])) {
                    $db->transRollback(); return $this->jsonError(409, 'registration_identity_conflict');
                }
                // Retry only reads back: never replace corrected details or consume another pass.
                $db->transCommit(); return $this->response->setJSON(['data' => $this->guestDbToApi($old)]);
            }
            $quick = $model->liveByEmailInEvent($eventYear, $row['Email'], null, $companyId);
            if ($quick && (!empty($quick['RegistrationOrderID']) || !empty($quick['RegistrationOrderAttendeeID']) || ($quick['CompType'] ?? '') !== $type)) $quick = null;
            $check = $quick ? ['ok' => true] : \App\Libraries\CompAllowance::lockAndCheck($companyId, $type);
            $blocked = $this->portalStatus($event);
            if ($blocked || !$check['ok']) {
                $db->transRollback(); return $this->jsonError(423, 'registration_closed', ['message' => $blocked['message'] ?? 'This complimentary allotment has been used.']);
            }
            if (!$quick && $model->liveByEmailInEvent($eventYear, $row['Email'], null, $companyId)) {
                $db->transRollback(); return $this->jsonError(409, 'already_attending', ['message' => 'This email is already registered for this event.']);
            }
            $row = \App\Libraries\CompAllowance::applyToGuest($row, $type);
            $resultType = (string) ($p['attendee_type'] ?? '');
            $allowedTypes = $type === 'staff' ? ['Exhibitor', 'Professional'] : [$type === 'expo_only' ? 'EXPO' : 'Professional'];
            if (!in_array($resultType, $allowedTypes, true)) { $db->transRollback(); return $this->jsonError(422, 'invalid_attendee_type'); }
            $row['Type'] = $resultType;
            $row['Tutorial'] = !empty($p['tutorial']) ? 'Yes' : ($type === 'prof_tutorial' ? 'Yes' : 'No');
            $row = array_merge($row, ['InvitedByCompanyID' => $companyId, 'EventYear' => $eventYear,
                'RegistrationOrderID' => $p['order_id'], 'RegistrationOrderAttendeeID' => $p['attendee_id'],
                'Nickname' => trim((string) ($p['nickname'] ?? '')) ?: null,
                'NameOnBadge' => EventGuestModel::badgeName($p['nickname'] ?? null, $row['GivenName'] ?? null),
                'SignupType' => 'URL', 'Source' => 'exhibitor_allotment', 'ComplimentaryReason' => 'exhibitor_allotment',
                'ConfirmationStatus' => 'confirmed', 'ConfirmedAt' => date('Y-m-d H:i:s'), 'ConfirmationToken' => null,
                'PaidAmount' => '0', 'BanquetCompanyID' => null, 'GolfCompanyID' => null, 'AddedBy' => 0, 'UpdatedBy' => 0,
                'AddedIP' => $this->clientIp(), 'UpdatedIP' => $this->clientIp(), 'DeletedAt' => null]);
            foreach (['work_phone'=>'WorkPhone','address_line1'=>'WorkAddress1','address_line2'=>'WorkAddress2','city'=>'WorkCity','region'=>'WorkRegion','postal_code'=>'WorkPostalCode','country'=>'Country'] as $api=>$column) $row[$column]=trim((string)($p[$api]??'')) ?: null;
            if ((int)($event['GuestFormChinese']??0)!==1 && (int)($event['GuestFormKorean']??0)!==1) $row['NativeName']=null;
            $contactId = $this->matchContactByEmail($row['Email']);
            if ($contactId !== null) $row['ContactID'] = $contactId;
            if ($quick) {
                unset($row['AddedBy'], $row['AddedIP']);
                if (!$model->update((int) $quick['GuestID'], $row)) { $db->transRollback(); return $this->jsonError(422, 'complimentary_save_failed'); }
                $result = $this->response->setJSON(['data' => $this->guestDbToApi($model->find((int) $quick['GuestID']))]);
            } else $result = $this->saveGuest($model, $row, $eventYear, $companyId);
            if ($this->response->getStatusCode() >= 400 || $db->transStatus() === false) {
                $db->transRollback(); return $this->jsonError(422, 'complimentary_save_failed');
            }
            $db->transCommit(); return $result;
        } catch (\Throwable $e) {
            $db->transRollback(); log_message('error', '[complimentary-registration] ' . $e->getMessage());
            return $this->jsonError(409, 'complimentary_save_failed', ['message' => 'Registration could not finish. Please retry.']);
        } finally { $db->query('SELECT RELEASE_LOCK(?)', [$lock]); }
    }

    private function saveGuest(EventGuestModel $model, array $row, string $eventYear, int $companyId)
    {

        // A previously removed registration is restored rather than duplicated.
        $deleted = $model->deletedByEmailInEvent($eventYear, $row['Email'], $companyId);
        if ($deleted) {
            $guestId = (int) $deleted['GuestID'];
            $update  = $row;
            unset($update['AddedBy'], $update['AddedIP']);
            $update['InvitedByCompanyID'] = $companyId;
            $update['DeletedAt'] = null;
            $update['DeletedBy'] = null;
            $update['DeletedIP'] = null;
            $note = $this->restoreNote($deleted, $companyId);
            if ($note !== null) {
                $update['OfficeNotes'] = $this->appendNote($deleted['OfficeNotes'] ?? null, $note);
            }
            if (!$model->update($guestId, $update)) {
                return $this->jsonError(422, 'restore_failed', $model->errors());
            }
            return $this->response->setStatusCode(201)
                ->setJSON(['data' => $this->guestDbToApi($model->find($guestId))]);
        }

        try {
            $id = $model->insert($row, true);
        } catch (\Throwable $e) {
            log_message('error', 'public guest registration insert failed: ' . $e->getMessage());
            return $this->jsonError(422, 'db_insert_failed', ['message' => $e->getMessage()]);
        }
        if (!$id) return $this->jsonError(422, 'insert_failed', $model->errors());

        return $this->response->setStatusCode(201)
            ->setJSON(['data' => $this->guestDbToApi($model->find($id))]);

    }

    private function validateRequired(array $row): array
    {
        $errors = [];
        $val = fn(string $k) => trim((string) ($row[$k] ?? ''));

        if ($val('Email') === '') $errors['email'] = 'Email is required';
        elseif (!filter_var($row['Email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Invalid email address';
        if ($val('Title') === '') $errors['title'] = 'Job title is required';
        if ($val('Mobile') === '') $errors['mobile'] = 'Mobile phone is required';
        if ($val('Company') === '' && $val('CN_Company') === '') $errors['company'] = 'Company is required';
        if ($val('NativeName') === '' && ($val('GivenName') === '' || $val('FamilyName') === '')) {
            $errors['name'] = 'Name is required';
        }
        return $errors;
    }

    /** Audit line when a removed guest re-registers under a different company. */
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


    private function matchContactByEmail(string $email): ?int
    {
        $email = $this->normalizeGuestText($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
        $row = (new ContactModel())
            ->where('LOWER(TRIM(Email))', $email)
            ->where('Active', 1)
            ->limit(1)
            ->get()->getRowArray();
        return $row ? (int) $row['ContactID'] : null;
    }

    public function options()
    {
        return $this->response->setStatusCode(204)
            ->setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->setHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization');
    }
}
