<?php
namespace App\Controllers\Api\V1;

use App\Libraries\ApiAuthContext;
use App\Libraries\ModuleAccess;
use App\Models\UserModuleModel;
use App\Models\UserWikiPermissionModel;

/**
 * MeController — returns information about the currently signed-in user.
 *
 * Identity comes from the X-Acting-User header (verified by HmacAuthFilter).
 */
class MeController extends BaseApiController
{
    /** POST /api/v1/me/modules */
    public function modules()
    {
        $userId = ApiAuthContext::actingUserId();
        if (!$userId) return $this->jsonError(401, 'acting_user_required');

        $user = db_connect('control')->table('users')->where('UserID', $userId)->get()->getRowArray();
        if (!$user) return $this->jsonError(404, 'user_not_found');

        $ctrl = db_connect('control');

        // Admin role auto-grants visibility of ALL modules (the user still
        // has to do per-module work to actually use them, but they appear
        // in the switcher without an explicit user_modules row).
        $isAdmin = (new UserModuleModel())->userHasModule($userId, 'admin');

        if ($isAdmin) {
            $rows = $ctrl->table('modules')
                ->select('Code AS code, Name AS name, Description AS description, SortOrder AS sort_order')
                ->orderBy('SortOrder', 'ASC')
                ->get()->getResultArray();
        } else {
            // Single source of truth for explicit + implicit module grants
            // (guest-list managers, exhibitor coordinators, event managers /
            // general chairs, author-portal roles). Keeps the switcher in
            // agreement with BaseApiController::requireModule.
            $codes = ModuleAccess::codesForUser($userId);
            $rows  = $codes
                ? $ctrl->table('modules')
                    ->select('Code AS code, Name AS name, Description AS description, SortOrder AS sort_order')
                    ->whereIn('Code', $codes)
                    ->orderBy('SortOrder', 'ASC')
                    ->get()->getResultArray()
                : [];
        }

        if (!in_array('registrations', array_column($rows, 'code'), true)) {
            $rows[] = ['code'=>'registrations','name'=>'Registrations','description'=>'Your event registrations and orders','sort_order'=>45];
        }

        // contacts (default DB) is the source of truth for nicknames; users
        // (control DB) links to it via ContactID.
        $nickname = PresentationRecipientsController::nicknameForContact(
            isset($user['ContactID']) ? (int) $user['ContactID'] : null
        );

        return $this->respond([
            'user' => [
                'id'                    => (int) $user['UserID'],
                'username'              => $user['UserName'],
                'given_name'            => $user['GivenName'] ?? $user['UserName'],
                'family_name'           => $user['FamilyName'] ?? '',
                'nickname'              => $nickname,
                'email'                 => $user['Email'] ?? null,
                'auth_provider'         => $user['auth_provider'] ?? 'local',
                'must_change_password'  => (bool) ($user['MustChangePassword'] ?? false),
                'totp_enabled'          => (bool) ($user['TOTPEnabled'] ?? false),
            ],
            'modules' => $rows,
        ]);
    }

    /** Signed identity and event context; never accepts a browser-supplied email. */
    public function registrations()
    {
        $id = ApiAuthContext::actingUserId();
        if (!$id) return $this->jsonError(401, 'acting_user_required');
        $u = db_connect('control')->table('users')->where('UserID', $id)->get()->getRowArray();
        if (!$u) return $this->jsonError(401, 'user_not_found');
        $email = strtolower(trim((string)($u['Email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return $this->jsonError(403, 'account_email_required');
        $events = (new \App\Models\EventModel())->findAll();
        $model = new \App\Models\EventModel();
        $lists = db_connect('registration')->table('companyguestlists l')->select('l.CompanyID AS id,l.EventID AS event_id,l.Company AS company')
            ->join('companyguestlists_managers m','m.CompanyGuestListsID=l.CompanyID')->where('m.UserID',$id)->get()->getResultArray();
        $this->response->setHeader('Cache-Control','private, no-store');
        return $this->respond(['email'=>$email,'user_id'=>$id,'username'=>$u['UserName'],'lists'=>$lists,'events'=>array_map(fn($e)=>[
            'id'=>(int)$e['EventID'],'name'=>(string)($e['FullName'] ?: $e['Name']),'year'=>(int)$e['Year'],
            'start_date'=>$e['StartDate']??null,'open'=>(int)($e['RegistrationOpen']??0)===1 && !$model->isLocked((int)$e['EventID']),
        ],$events)]);
    }

    /** Attendee-owned profile fields only; package/payment fields never accepted. */
    public function registrationProfile()
    {
        $id=ApiAuthContext::actingUserId();
        if (!$id) return $this->jsonError(401,'acting_user_required');
        $u=db_connect('control')->table('users')->where('UserID',$id)->get()->getRowArray();
        $body=$this->request->getJSON(true)??[];
        $model=new \App\Models\EventGuestModel();
        $g=$model->where('RegistrationOrderID',$body['order_id']??'')->where('RegistrationOrderAttendeeID',$body['attendee_id']??'')->first();
        if (!$g || !$u || strtolower(trim((string)$g['Email']))!==strtolower(trim((string)($u['Email']??''))) || !empty($g['DeletedAt'])) return $this->jsonError(403,'attendee_access_denied');
        $list=(new \App\Models\CompanyGuestListsModel())->find((int)$g['InvitedByCompanyID']);
        $event=$list ? (new \App\Models\EventModel())->find((int)$list['EventID']) : null;
        if (!$event || (int)($event['RegistrationOpen']??0)!==1 || (new \App\Models\EventModel())->isLocked((int)$event['EventID'])) return $this->jsonError(423,'event_closed');
        $a=$body['attendee']??[];
        $email=strtolower(trim((string)($a['email']??'')));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return $this->jsonError(422,'invalid_email');
        $other=db_connect('registration')->table('guests g')->select('g.GuestID')->join('companyguestlists l','l.CompanyID=g.InvitedByCompanyID')->where('l.EventID',(int)$event['EventID'])->where('LOWER(TRIM(g.Email))',$email)->where('g.GuestID !=',(int)$g['GuestID'])->where('g.DeletedAt',null)->get()->getRowArray();
        if ($other) return $this->jsonError(409,'already_registered');
        $map=['first_name'=>'GivenName','last_name'=>'FamilyName','nickname'=>'Nickname','native_name'=>'NativeName','company'=>'Company','title'=>'Title','mobile'=>'Mobile','work_phone'=>'WorkPhone','address_line1'=>'WorkAddress1','address_line2'=>'WorkAddress2','city'=>'WorkCity','region'=>'WorkRegion','postal_code'=>'WorkPostalCode','country'=>'Country'];
        $row=['Email'=>$email,'UpdatedBy'=>$id];
        foreach ($map as $api=>$column) $row[$column]=trim((string)($a[$api]??'')) ?: null;
        if ($g['Type']==='Companion') $row['Company']=null;
        $row['NameOnBadge']=\App\Models\EventGuestModel::badgeName($a['nickname']??null,$a['first_name']??null);
        if (!$model->update((int)$g['GuestID'],$row)) return $this->jsonError(422,'profile_save_failed');
        $this->response->setHeader('Cache-Control','private, no-store');
        return $this->respond(['data'=>['badge_print_count'=>(int)($g['BadgePrintCount']??0),'profile'=>$a]]);
    }

    /** Signed manager scope check before a complimentary swap/cancellation. */
    public function managedRegistration()
    {
        if ((ApiAuthContext::get()['type']??'')!=='hmac') return $this->jsonError(401,'hmac_required');
        $actor=ApiAuthContext::actingUserId();
        if (!$actor) return $this->jsonError(401,'acting_user_required');
        $b=$this->request->getJSON(true)??[];
        $g=(new \App\Models\EventGuestModel())->find((int)($b['guest_id']??0));
        $l=$g ? (new \App\Models\CompanyGuestListsModel())->find((int)$g['InvitedByCompanyID']) : null;
        if (!$g || !$l || (int)$l['EventID']!==(int)($b['event_id']??0) || !empty($g['DeletedAt']) || empty($g['CompType']) || !(new \App\Models\CompanyGuestListsManagerModel())->userManages($actor,(int)$l['CompanyID'])) return $this->jsonError(403,'manager_comp_scope_required');
        $event=(new \App\Models\EventModel())->find((int)$l['EventID']);
        $deadline=strtotime((string)($b['deadline']??''));
        if (!$deadline || time()>=$deadline || !$event || (int)($event['RegistrationOpen']??0)!==1 || (new \App\Models\EventModel())->isLocked((int)$l['EventID'])) return $this->jsonError(423,'contact_office');
        if (empty($g['RegistrationOrderID']) || empty($g['RegistrationOrderAttendeeID'])) return $this->jsonError(409,'complete_registration_first');
        $u=db_connect('control')->table('users')->where('UserID',$actor)->get()->getRowArray();
        return $this->respond(['data'=>['order_id'=>$g['RegistrationOrderID'],'attendee_id'=>$g['RegistrationOrderAttendeeID'],'actor_id'=>$actor,'username'=>$u['UserName']??'manager']]);
    }

    /** POST /api/v1/me/wikis */
    public function wikis()
    {
        $userId = ApiAuthContext::actingUserId();
        if (!$userId) return $this->jsonError(401, 'acting_user_required');

        $isAdmin = (new UserModuleModel())->userHasModule($userId, 'admin');
        $rows = (new UserWikiPermissionModel())->wikisForUser($userId, $isAdmin);

        return $this->respond([
            'wikis' => array_map(fn($r) => [
                'id'          => (int) $r['WikiID'],
                'slug'        => $r['Slug'],
                'name'        => $r['Name'],
                'description' => $r['Description'] ?? null,
                'permission'  => $r['Permission'],
                'closed'      => !empty($r['ClosedAt']),
            ], $rows),
        ]);
    }
}
