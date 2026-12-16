<?php
namespace App\Controllers\Api\V1;
use App\Libraries\ApiAuthContext;
use App\Models\EventModel;
use App\Models\UserModel;
use App\Models\ContactModel;
use App\Models\CompanyGuestListsModel;
use App\Models\EventGuestModel;
use App\Libraries\CompAllowance;
use Config\Database;

/** HMAC-only bridge. Prices/paid states are supplied ONLY by the trusted Office
 * server after atomic Postgres reservation or signed Stripe reconciliation.
 * Do not expose these endpoints directly to the browser. */
class PublicPaidRegistrationController extends BaseApiController
{
    private function hmacOnly()
    {
        return (ApiAuthContext::get()['type']??'')==='hmac' ? null : $this->jsonError(401,'hmac_required');
    }
    private function publicationStaff(int $id): bool
    {
        $actor=ApiAuthContext::actingUserId();
        if (!$actor) return false;
        $e=(new EventModel())->find($id);
        return $e && ((new \App\Models\UserModuleModel())->userHasModule($actor,'admin') || (int)($e['EventManagerID']??0)===$actor);
    }
    public function publication(int $id)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        if (!$this->publicationStaff($id)) return $this->jsonError(403,'pricing_staff_required');
        $e=(new EventModel())->find($id);
        return $this->response->setJSON(['data'=>['open'=>(int)($e['RegistrationOpen']??0)===1,'short_name'=>(string)($e['RegistrationShortName']??'')]]);
    }
    public function savePublication(int $id)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        if (!$this->publicationStaff($id)) return $this->jsonError(403,'pricing_staff_required');
        $body=$this->request->getJSON(true)??[]; $slug=trim((string)($body['short_name']??''));
        if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/',$slug) || in_array(strtolower($slug),['resume','confirm','full-conference','exhibitor-staff'],true) || !is_bool($body['open']??null)) return $this->jsonError(422,'invalid_registration_settings');
        if (($body['open']??false) && (new EventModel())->isLocked($id)) return $this->jsonError(403,'event_closed');
        try {
            if (!(new EventModel())->update($id,['RegistrationOpen'=>$body['open']?1:0,'RegistrationShortName'=>$slug])) return $this->jsonError(422,'registration_settings_failed');
            return $this->publication($id);
        } catch (\Throwable $x) { return $this->jsonError(409,'registration_short_name_in_use'); }
    }
    private function event(int $id, bool $mustBeOpen = true): array
    {
        $e = (new EventModel())->find($id);
        if (!$e || ($mustBeOpen && ((int)($e['RegistrationOpen'] ?? 0)!==1 || (new EventModel())->isLocked($id)))) throw new \RuntimeException('registration_closed');
        return $e;
    }
    private function dto(array $e): array
    {
        return ['id'=>(int)$e['EventID'],'short_name'=>(string)$e['RegistrationShortName'],
          'name'=>(string)($e['FullName'] ?: $e['Name']),'year'=>(int)$e['Year'],
          'city'=>$e['City']??null,'facility'=>$e['Facility']??null,'facility_address'=>$e['FacilityAddress']??null,'start_date'=>$e['StartDate']??null,'end_date'=>$e['EndDate']??null,
          'logo_url'=>null,'chinese'=>(int)($e['GuestFormChinese']??0)===1,'korean'=>(int)($e['GuestFormKorean']??0)===1];
    }
    public function events()
    {
        if ($deny=$this->hmacOnly()) return $deny;
        $rows=(new EventModel())->where('RegistrationOpen',1)->where('RegistrationShortName IS NOT NULL',null,false)->orderBy('StartDate','ASC')->findAll();
        return $this->response->setJSON(['data'=>array_values(array_map(fn($e)=>$this->dto($e),array_filter($rows,fn($e)=>!(new EventModel())->isLocked((int)$e['EventID']))))]);
    }
    public function bySlug(string $slug)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        $e=(new EventModel())->where('RegistrationShortName',$slug)->first();
        if (!$e) return $this->jsonError(404,'registration_not_found');
        try { $this->event((int)$e['EventID']); } catch (\Throwable $x) { return $this->jsonError(403,'registration_closed'); }
        return $this->response->setJSON(['data'=>$this->dto($e)]);
    }
    private function contacts(string $email): array
    {
        return (new ContactModel())->where('LOWER(TRIM(Email))',$email)->where('Active',1)->limit(2)->findAll();
    }
    private function liveGuest(int $eventId,string $email): ?array
    {
        // EventID, never just Year: two conferences can share a year.
        return Database::connect('registration')->table('guests g')->select('g.*')
          ->join('companyguestlists l','l.CompanyID=g.InvitedByCompanyID')
          ->where('l.EventID',$eventId)->where('g.DeletedAt',null)
          ->where('LOWER(TRIM(g.Email))',$email)->get()->getRowArray() ?: null;
    }
    private function coordinator(int $eventId,string $email,?array $contact): bool
    {
        $db=Database::connect('registration');
        $cid=(int)($contact['ContactID']??0);
        $expo=$db->table('expodirectory e')->join('expodirectory_coordinators c','c.EntryID=e.EntryID','left')
          ->where('e.EventID',$eventId)->where('e.DeletedAt',null)->groupStart()
          ->where('LOWER(TRIM(e.ContactEmail))',$email);
        if ($cid>0) $expo->orWhere('e.ContactID',$cid)->orWhere('c.ContactID',$cid);
        if ($expo->groupEnd()->countAllResults()>0) return true;
        $users=(new UserModel())->groupStart()->where('LOWER(TRIM(Email))',$email);
        if ($cid>0) $users->orWhere('ContactID',$cid);
        $ids=array_map(fn($u)=>(int)$u['UserID'],$users->groupEnd()->findAll());
        if (!$ids) return false;
        return $db->table('companyguestlists_managers m')->join('companyguestlists l','l.CompanyID=m.CompanyGuestListsID')
          ->where('l.EventID',$eventId)->where('l.DeletedAt',null)->whereIn('m.UserID',$ids)->countAllResults()>0;
    }
    private function actorOwns(string $email,?array $contact): bool
    {
        $id=ApiAuthContext::actingUserId(); if (!$id) return false;
        $u=(new UserModel())->find($id); if (!$u) return false;
        return strtolower(trim((string)($u['Email']??'')))===$email || ((int)($contact['ContactID']??0)>0 && (int)($u['ContactID']??0)===(int)$contact['ContactID']);
    }
    private function authorOffers(array $e,?array $contact): array
    {
        if (!$contact) return [];
        $rows=Database::connect()->table('authors a')->select('p.PresentationID,p.Title,p.CompRegistrationsAllowed,p.CompRegistrationsOverride,(SELECT COUNT(*) FROM authors all_authors WHERE all_authors.PresentationID=p.PresentationID) AS AuthorCount',false)
          ->join('presentations p','p.PresentationID=a.PresentationID')->join('sessions s','s.SessionID=p.SessionID','left')
          ->where('a.ContactID',(int)$contact['ContactID'])->groupStart()->where('p.Status','active')->orWhere('p.Status',null)->groupEnd()
          ->groupStart()->where('s.EventID',(int)$e['EventID'])->orGroupStart()->where('p.SessionID',null)->where('p.Event',$e['Name'])->where('p.Year',$e['Year'])->groupEnd()->groupEnd()->distinct()->get()->getResultArray();
        return array_values(array_map(fn($p)=>['id'=>(int)$p['PresentationID'],'title'=>(string)$p['Title'],'author_count'=>(int)$p['AuthorCount'],
          'limit'=>max(0,(int)($p['CompRegistrationsOverride']??$p['CompRegistrationsAllowed']??1)),
          'complimentary'=>$p['CompRegistrationsOverride']!==null && (int)$p['CompRegistrationsOverride']>0],$rows));
    }
    private function pendingInvitation(?array $guest): bool
    {
        // Quick Assign reserves a complimentary pass but has no order/attendee
        // identity until the invitee completes the full registration form.
        return $guest !== null
          && empty($guest['RegistrationOrderID'])
          && empty($guest['RegistrationOrderAttendeeID'])
          && in_array((string)($guest['CompType']??''),['prof_tutorial','prof_no_tutorial','expo_only','staff'],true);
    }
    private function verifiedInvitation(?array $guest,array $body): bool
    {
        // The Office server verifies the expiring recipient-specific HMAC. CI4
        // additionally binds its trusted authorization to this pending row/type.
        return $this->pendingInvitation($guest)
          && ($body['invitation_verified']??false)===true
          && (int)($body['invitation_guest_id']??0)===(int)($guest['GuestID']??0)
          && (string)($body['invitation_comp_type']??'')===(string)($guest['CompType']??'');
    }
    /** Service-only author projection for registration/deliverable synchronization. */
    public function presenters(int $eventId)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        try {
            $e=$this->event($eventId, false);
            $body=$this->request->getJSON(true)??[];
            $pid=isset($body['presentation_id'])?(int)$body['presentation_id']:null;
            if ($pid!==null && $pid<=0) return $this->jsonError(422,'invalid_presentation');
            $order=isset($body['order_id'])?(string)$body['order_id']:null;
            if ($order!==null && !preg_match('/^[a-f0-9-]{36}$/i',$order)) return $this->jsonError(422,'invalid_order');
            return $this->response->setJSON(['data'=>\App\Libraries\PresenterRegistration::forEvent($e,$pid,$order)]);
        } catch (\Throwable $x) { return $this->jsonError(409,'presenter_status_unavailable'); }
    }
    public function lookup(int $eventId)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        $body=$this->request->getJSON(true)??[]; $email=EventGuestModel::normalizeEmail($body['email']??'');
        // Office staff adjusting an existing registration may still read author
        // eligibility after public registration closes; everyone else may not.
        $staffAdjustment=!empty($body['staff_adjustment']) && $this->publicationStaff($eventId);
        try { $e=$this->event($eventId,!$staffAdjustment); } catch (\Throwable $x) { return $this->jsonError(403,'registration_closed'); }
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return $this->jsonError(422,'invalid_email');
        $contacts=$this->contacts($email); $c=count($contacts)===1?$contacts[0]:null;
        $coord=$this->coordinator($eventId,$email,$c);
        $guest=$this->liveGuest($eventId,$email);
        $pending=$this->pendingInvitation($guest);
        $owns=$this->actorOwns($email,$c)||$this->verifiedInvitation($guest,$body);
        // An email address or the shared company link is not proof of identity.
        // Only a signed-in contact or the Office-verified signed invitation may
        // receive CRM details. Pending invitations are not completed registrations.
        $profile=$c && $owns ? ['first_name'=>$c['GivenName']??'','last_name'=>$c['FamilyName']??'','nickname'=>$c['Nickname']??'',
          'native_name'=>$c['NativeName']??'','company'=>$c['Company']??'','title'=>$c['Title']??'',
          'mobile'=>$c['Mobile']??'','work_phone'=>$c['Phone']??'',
          'address_line1'=>$c['Address1']??'','address_line2'=>$c['Address2']??'','city'=>$c['City']??'',
          'region'=>$c['State']??'','postal_code'=>$c['PCode']??'','country'=>$c['Country']??''] : null;
        return $this->response->setJSON(['data'=>['coordinator'=>$coord,'sign_in_required'=>$coord&&!$owns,'has_wordpress'=>!empty($c['WordPressID']),
          'already_registered'=>(bool)$guest&&!$pending,'pending_invitation'=>$pending,'existing_order_id'=>$owns && preg_match('/^[a-f0-9-]{36}$/i',(string)($guest['RegistrationOrderID']??''))?$guest['RegistrationOrderID']:null,'profile'=>$profile,'is_author'=>!empty($this->authorOffers($e,$c)),'authors'=>$coord&&!$owns?[]:$this->authorOffers($e,$c)]]);
    }
    public function validateOrder(int $eventId)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        try {
            $e=$this->event($eventId); $body=$this->request->getJSON(true)??[];
            $email=EventGuestModel::normalizeEmail($body['purchaser_email']??'');
            $contacts=$this->contacts($email); $c=count($contacts)===1?$contacts[0]:null;
            if ($this->coordinator($eventId,$email,$c) && !$this->actorOwns($email,$c)) return $this->jsonError(403,'coordinator_sign_in_required');
            $offers=[];
            foreach (($body['attendees']??[]) as $a) {
                $ae=EventGuestModel::normalizeEmail($a['email']??'');
                $g=$this->liveGuest($eventId,$ae);
                if ($g && ($g['RegistrationOrderID']??'')!==($body['order_id']??'')) return $this->jsonError(409,'already_registered');
                $matches=$this->contacts($ae); if (count($matches)>1) return $this->jsonError(409,'ambiguous_crm_email');
                $offers[$ae]=$this->authorOffers($e,$matches[0]??null);
            }
            return $this->response->setJSON(['data'=>['authors'=>$offers,'purchaser_contact_id'=>$c?(int)$c['ContactID']:null,'created_by_type'=>$this->coordinator($eventId,$email,$c)?'exhibitor_coordinator':'self']]);
        } catch (\Throwable $x) { log_message('error','[paid-registration] validation failed: '.$x->getMessage()); return $this->jsonError(422,'registration_validation_failed'); }
    }
    public function upsert(int $eventId)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        $db=Database::connect('registration'); $lock='tcx-paid-reg:'.$eventId;
        if ((int)($db->query('SELECT GET_LOCK(?,10) AS acquired',[$lock])->getRowArray()['acquired']??0)!==1) return $this->jsonError(409,'registration_busy');
        try {
            $e=$this->event($eventId,false); $body=$this->request->getJSON(true)??[];
            $order=(string)($body['order_id']??''); $attendees=$body['attendees']??[];
            if (!preg_match('/^[a-f0-9-]{36}$/i',$order) || count($attendees)<1 || count($attendees)>50) return $this->jsonError(422,'invalid_order');
            $db->transBegin();
            $lists=new CompanyGuestListsModel();
            $requestedList=(int)($body['company_guest_lists_id']??0);
            $list=$requestedList>0?$lists->where('CompanyID',$requestedList)->first():$lists->where('EventID',$eventId)->where('Name','Online Registration')->first();
            $listMatches=$list && ((int)($list['EventID']??0)===$eventId || ((int)($list['EventID']??0)===0 && (int)($list['Year']??0)===(int)($e['Year']??0)));
            if ($requestedList>0 && !$listMatches) throw new \RuntimeException('guest_list_scope_mismatch');
            if (!$list && $requestedList===0) {
                $listId=$lists->insert(['EventID'=>$eventId,'EventYear'=>$e['Name'].$e['Year'],'Year'=>$e['Year'],'Name'=>'Online Registration','Company'=>'Online Registration',
                  'SecretKey'=>CompanyGuestListsModel::newToken(),'InviteCount'=>null,'EmployeeCount'=>null,'BanquetCount'=>null,'GolfCount'=>null]);
                if (!$listId) throw new \RuntimeException('guest_list_failed');
                $list=$lists->find($listId);
            }
            $out=[];
            foreach ($attendees as $a) {
                $aid=(string)($a['id']??''); $email=EventGuestModel::normalizeEmail($a['email']??'');
                if (!preg_match('/^[a-f0-9-]{36}$/i',$aid) || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new \RuntimeException('invalid_attendee');
                $type=(string)($a['attendee_type']??'');
                if (!in_array($type,['Professional','Exhibitor','EXPO','Student','Companion'],true)) throw new \RuntimeException('invalid_attendee_type');
                $model=new EventGuestModel(); $old=$model->where('RegistrationOrderAttendeeID',$aid)->first();
                if ($old && (($old['RegistrationOrderID']??'')!==$order || (int)$old['InvitedByCompanyID']!==(int)$list['CompanyID'])) throw new \RuntimeException('attendee_identity_conflict');
                $existing=$this->liveGuest($eventId,$email);
                if ($existing && (!$old || (int)$existing['GuestID']!==(int)$old['GuestID'])) throw new \RuntimeException('already_registered');
                if ($old && !empty($old['DeletedAt'])) throw new \RuntimeException('registration_removed');
                $matches=$this->contacts($email); if (count($matches)>1) throw new \RuntimeException('ambiguous_crm_email');
                $contact=$matches[0]??null;
                // Never overwrite existing CRM fields from an anonymous form.
                // New companions are safe to create with marketing disabled.
                if (!$contact) {
                    $cm=new ContactModel();
                    $cid=$cm->insert(['Email'=>$email,'GivenName'=>$a['first_name']??'','FamilyName'=>$a['last_name']??'','Nickname'=>$a['nickname']?:null,
                      'NativeName'=>$a['native_name']?:null,'Company'=>$type==='Companion'?null:($a['company']?:null),'Title'=>$a['title']?:null,'Mobile'=>$a['mobile']?:null,
                      'Active'=>1,'EmailPermission'=>0,'Source'=>'Online Registration','DBuser'=>'registration']);
                    if (!$cid) throw new \RuntimeException('crm_create_failed');
                    $contact=$cm->find($cid);
                }
                $pending=($a['confirmation_required']??false)===true;
                $row=['RegistrationOrderID'=>$order,'RegistrationOrderAttendeeID'=>$aid,'InvitedByCompanyID'=>(int)$list['CompanyID'],'EventYear'=>$e['Name'].$e['Year'],
                  'Email'=>$email,'GivenName'=>$a['first_name']??'','FamilyName'=>$a['last_name']??'','Nickname'=>$a['nickname']?:null,'NativeName'=>$a['native_name']?:null,
                  'NameOnBadge'=>EventGuestModel::badgeName($a['nickname']??null,$a['first_name']??null),'Company'=>$type==='Companion'?null:($a['company']?:null),
                  'Title'=>$a['title']?:null,'Mobile'=>$a['mobile']?:null,'Type'=>$type,'Tutorial'=>($a['tutorial']??false)?1:0,
                  'ContactID'=>(int)$contact['ContactID'],'SignupType'=>'URL','Source'=>$body['source']??null,'RegisteredByType'=>$body['created_by_type']??'self',
                  'RegisteredByContactID'=>$body['purchaser_contact_id']??null,'ComplimentaryReason'=>$a['comp_reason']??null,'ClaimedPresentationID'=>$a['presentation_id']??null,
                  'UpdatedBy'=>0];
                foreach (['work_phone'=>'WorkPhone','address_line1'=>'WorkAddress1','address_line2'=>'WorkAddress2','city'=>'WorkCity','region'=>'WorkRegion','postal_code'=>'WorkPostalCode','country'=>'Country'] as $api=>$column) $row[$column]=trim((string)($a[$api]??'')) ?: null;
                if ((int)($e['GuestFormChinese']??0)!==1 && (int)($e['GuestFormKorean']??0)!==1) $row['NativeName']=null;
                // Reconciliation can retry after a guest has already confirmed.
                if (!$old || ($old['ConfirmationStatus']??'')!=='confirmed') {
                    $row['ConfirmationStatus']=$pending?'pending':'confirmed'; $row['ConfirmationToken']=$pending?($a['confirmation_hash']??null):null;
                    $row['ConfirmedAt']=$pending?null:date('Y-m-d H:i:s');
                }
                if (($body['paid']??false)===true) { $row['PaidAmount']=(string)($a['paid_amount']??'0'); $row['PaidCurrency']=strtoupper((string)($body['currency']??'USD')); }
                if ($old) {
                    // Existing guests may already have corrected their details.
                    // Saga/payment retries only refresh derived payment totals.
                    $update = ['UpdatedBy'=>0];
                    if (($body['paid']??false)===true) { $update['PaidAmount']=$row['PaidAmount']; $update['PaidCurrency']=$row['PaidCurrency']; }
                    if (!$model->update((int)$old['GuestID'],$update)) throw new \RuntimeException('guest_update_failed'); $gid=(int)$old['GuestID'];
                }
                else { $row['AddedBy']=0; $gid=(int)$model->insert($row); if (!$gid) throw new \RuntimeException('guest_insert_failed'); }
                // Apply the saved proposal only at initial guest creation. Retries must not undo a later portal revocation.
                if (!$old && ($a['designate_presenter']??false)===true && !empty($a['presentation_id']) && $type==='Professional') {
                    \App\Libraries\PresenterRegistration::designateClaim($e,(int)$a['presentation_id'],(int)$contact['ContactID']);
                }
                $out[]=['attendee_id'=>$aid,'guest_id'=>$gid];
            }
            if ($db->transStatus()===false) throw new \RuntimeException('guest_transaction_failed');
            $db->transCommit(); return $this->response->setJSON(['data'=>$out]);
        } catch (\Throwable $x) {
            $db->transRollback(); log_message('error','[paid-registration] write failed: '.$x->getMessage());
            return $this->jsonError(409,'registration_guest_write_failed');
        } finally { $db->query('SELECT RELEASE_LOCK(?)',[$lock]); }
    }
    public function confirm(int $eventId)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        $body=$this->request->getJSON(true)??[];
        $model=new EventGuestModel(); $g=$model->where('RegistrationOrderAttendeeID',$body['attendee_id']??'')->first();
        if (!$g || $g['RegistrationOrderID']!==($body['order_id']??'') || !empty($g['DeletedAt'])) return $this->jsonError(404,'registration_not_found');
        $list=(new CompanyGuestListsModel())->find((int)$g['InvitedByCompanyID']);
        if (!$list || (int)$list['EventID']!==$eventId) return $this->jsonError(403,'registration_scope_mismatch');
        if (!hash_equals((string)$g['ConfirmationToken'],(string)($body['confirmation_hash']??''))) return $this->jsonError(403,'confirmation_access_denied');
        if ((new EventModel())->isLocked($eventId)) return $this->jsonError(423,'event_closed');
        $a=$body['attendee']??[];
        $row=['GivenName'=>$a['first_name']??$g['GivenName'],'FamilyName'=>$a['last_name']??$g['FamilyName'],'Nickname'=>$a['nickname']?:null,
          'NativeName'=>$a['native_name']?:null,'NameOnBadge'=>EventGuestModel::badgeName($a['nickname']??null,$a['first_name']??null),
          'Company'=>$g['Type']==='Companion'?null:($a['company']??$g['Company']),'Title'=>$a['title']??$g['Title'],'Mobile'=>$a['mobile']??$g['Mobile'],
          'ConfirmationStatus'=>'confirmed','ConfirmedAt'=>date('Y-m-d H:i:s'),'UpdatedBy'=>0];
        foreach (['work_phone'=>'WorkPhone','address_line1'=>'WorkAddress1','address_line2'=>'WorkAddress2','city'=>'WorkCity','region'=>'WorkRegion','postal_code'=>'WorkPostalCode','country'=>'Country'] as $api=>$column) $row[$column]=trim((string)($a[$api]??'')) ?: null;
        $event=(new EventModel())->find($eventId); if ((int)($event['GuestFormChinese']??0)!==1 && (int)($event['GuestFormKorean']??0)!==1) $row['NativeName']=null;
        if (!$model->update((int)$g['GuestID'],$row)) return $this->jsonError(500,'confirmation_save_failed');
        if ($g['Type']==='Companion' && !empty($g['ContactID'])) (new ContactModel())->update((int)$g['ContactID'],['EmailPermission'=>0]);
        return $this->response->setJSON(['confirmed'=>true,'attendee'=>$this->confirmedProfile(array_merge($g,$row))]);
    }
    /** Trusted staff callback after the Author Portal adjustment commits. */
    public function adjustment(int $eventId)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        $selfService=!empty(($this->request->getJSON(true)??[])['self_service']);
        $managerDeadline=($this->request->getJSON(true)??[])['manager_deadline']??null;
        if (!$selfService && !$managerDeadline && !$this->publicationStaff($eventId)) return $this->jsonError(403,'pricing_staff_required');
        $body=$this->request->getJSON(true)??[];
        $model=new EventGuestModel();
        $g=$model->withDeleted()->where('RegistrationOrderAttendeeID',(string)($body['attendee_id']??''))->where('RegistrationOrderID',(string)($body['order_id']??''))->first();
        if (!$g && !empty($body['after']['swap'])) $g=$model->withDeleted()->where('RegistrationOrderAttendeeID',(string)($body['after']['new_attendee']['id']??''))->where('RegistrationOrderID',(string)($body['order_id']??''))->first();
        if (!$g) return $this->jsonError(404,'registration_not_found');
        $list=(new CompanyGuestListsModel())->find((int)$g['InvitedByCompanyID']);
        if (!$list || (int)$list['EventID']!==$eventId) return $this->jsonError(403,'registration_scope_mismatch');
        $after=$body['after']??[];
        $actor=ApiAuthContext::actingUserId();
        if ($managerDeadline) {
            $deadline=strtotime((string)$managerDeadline);
            $event=(new EventModel())->find($eventId);
            if (!$actor || !$deadline || time()>=$deadline || empty($g['CompType']) || (int)$g['GuestID']!==(int)($body['manager_guest_id']??0) || !(new \App\Models\CompanyGuestListsManagerModel())->userManages($actor,(int)$list['CompanyID']) || !$event || (int)($event['RegistrationOpen']??0)!==1 || (new EventModel())->isLocked($eventId) || (empty($after['cancelled']) && empty($after['swap']))) return $this->jsonError(403,'manager_comp_scope_required');
        }
        if ($selfService && !empty($after['cancelled'])) return $this->jsonError(403,'self_service_cancel_forbidden');
        if (!empty($after['swap'])) {
            $new=$after['new_attendee']??[]; $newId=(string)($new['id']??''); $email=EventGuestModel::normalizeEmail($new['email']??'');
            if (!preg_match('/^[a-f0-9-]{36}$/i',$newId) || !filter_var($email,FILTER_VALIDATE_EMAIL) || trim((string)($new['first_name']??''))==='' || trim((string)($new['last_name']??''))==='') return $this->jsonError(422,'invalid_replacement_attendee');
            $existing=$this->liveGuest($eventId,$email);
            if ($existing && (int)$existing['GuestID']!==(int)$g['GuestID']) return $this->jsonError(409,'already_registered');
            $matches=$this->contacts($email); if (count($matches)>1) return $this->jsonError(409,'ambiguous_crm_email');
            $contact=$matches[0]??null;
            if (!$contact) {
                $cm=new ContactModel(); $cid=$cm->insert(['Email'=>$email,'GivenName'=>$new['first_name'],'FamilyName'=>$new['last_name'],'Nickname'=>$new['nickname']?:null,'NativeName'=>$new['native_name']?:null,'Company'=>$g['Company'],'Active'=>1,'EmailPermission'=>0,'Source'=>'Registration Swap','DBuser'=>'registration']);
                if (!$cid) return $this->jsonError(422,'crm_create_failed'); $contact=$cm->find($cid);
            }
            $row=['RegistrationOrderAttendeeID'=>$newId,'ContactID'=>(int)$contact['ContactID'],'Email'=>$email,'GivenName'=>$new['first_name'],'FamilyName'=>$new['last_name'],'Nickname'=>$new['nickname']?:null,'NativeName'=>$new['native_name']?:null,
              'NameOnBadge'=>EventGuestModel::badgeName($new['nickname']??null,$new['first_name']??null),'ConfirmationStatus'=>'pending','ConfirmationToken'=>$new['confirmation_hash']??null,'ConfirmedAt'=>null,'EmergencyContactName'=>null,'EmergencyContactPhone'=>null,'UpdatedBy'=>$actor,'DeletedAt'=>null,'DeletedBy'=>null,'DeletedIP'=>null];
        } elseif (!empty($after['cancelled'])) {
            $row=['DeletedAt'=>date('Y-m-d H:i:s'),'DeletedBy'=>$actor,'DeletedIP'=>$this->clientIp(),'UpdatedBy'=>$actor];
        } else {
            $type=(string)($after['attendee_type']??'');
            $assignment=$after['guest_list']??null;
            if (is_array($assignment)) {
                $toId=(int)($assignment['list_id']??0);
                $rawComp=$assignment['comp_type']??null;
                $compType=($rawComp===null||$rawComp==='')?null:(string)$rawComp;
                $event=(new EventModel())->find($eventId);
                $to=(new CompanyGuestListsModel())->find($toId);
                $sameEvent=$to && ((int)($to['EventID']??0)===$eventId || ((int)($to['EventID']??0)===0 && $event && (int)($to['Year']??0)===(int)($event['Year']??0)));
                if ($toId<=0 || !$to || !empty($to['DeletedAt']) || !$sameEvent) return $this->jsonError(422,'different_event');
                if ($compType!==null && (!CompAllowance::isType($compType) || !CompAllowance::isAttendeePaid($event))) return $this->jsonError(422,'invalid_comp_type');
                if (!in_array($type,['Professional','Exhibitor','EXPO','Student'],true)) return $this->jsonError(422,'invalid_attendee_type');
                $db=Database::connect('registration');
                // The destination row lock serializes comp claims; READ COMMITTED
                // ensures usage reads see a competing claim that committed while waiting.
                $db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $db->transBegin();
                try {
                    // Serialize the badge change with the destination allotment lock.
                    // A retry excludes this guest from its current slot and is idempotent.
                    $locked=$db->query('SELECT * FROM guests WHERE GuestID = ? FOR UPDATE',[(int)$g['GuestID']])->getRowArray();
                    if (!$locked || (string)$locked['RegistrationOrderID']!==(string)$body['order_id'] || (string)$locked['RegistrationOrderAttendeeID']!==(string)$body['attendee_id']) throw new \RuntimeException('registration_changed');
                    $email=EventGuestModel::normalizeEmail($locked['Email']??'');
                    if ($email!=='') {
                        $duplicate=$db->table('guests')->where('InvitedByCompanyID',$toId)->where('DeletedAt',null)->where('LOWER(TRIM(Email))',$email)->where('GuestID !=',(int)$g['GuestID'])->countAllResults();
                        if ($duplicate>0) throw new \RuntimeException('already_attending');
                    }
                    if ($compType!==null) {
                        $chk=CompAllowance::lockAndCheck($toId,$compType,(int)$g['GuestID']);
                        if (!$chk['ok']) throw new \RuntimeException('comp_limit_reached');
                    }
                    $row=['InvitedByCompanyID'=>$toId,'BanquetCompanyID'=>!empty($locked['BanquetCompanyID'])?$toId:null,'GolfCompanyID'=>!empty($locked['GolfCompanyID'])?$toId:null,
                      'UpdatedBy'=>$actor,'UpdatedIP'=>$this->clientIp(),'Type'=>$type,'Tutorial'=>!empty($after['tutorial'])?'Yes':'No','DeletedAt'=>null,'DeletedBy'=>null,'DeletedIP'=>null];
                    $row=$compType!==null?CompAllowance::applyToGuest($row,$compType):array_merge($row,['CompType'=>null,'Related'=>0]);
                    // A paid Tutorial or a Staff-to-Professional upgrade may change the
                    // visible pass while the original complimentary slot remains consumed.
                    $row['Type']=$type; $row['Tutorial']=!empty($after['tutorial'])?'Yes':'No';
                    if ((int)$locked['InvitedByCompanyID']!==$toId || (string)($locked['CompType']??'')!==(string)($compType??'')) {
                        $fromName=(string)($list['Company']?:$list['Name']); $toName=(string)($to['Company']?:$to['Name']);
                        $note=sprintf('Registration adjustment moved badge #%d from "%s" (#%d) to "%s" (#%d), comp %s, by user %d on %s',
                          (int)$g['GuestID'],$fromName,(int)$list['CompanyID'],$toName,$toId,$compType??'none',$actor,date('Y-m-d H:i'));
                        $row['OfficeNotes']=trim((string)($locked['OfficeNotes']??'')."\n".$note);
                    }
                    if (!$model->update((int)$g['GuestID'],$row)) throw new \RuntimeException('adjustment_guest_update_failed');
                    $companionIds=array_values(array_unique(array_filter(array_map('intval',(array)($assignment['companion_guest_ids']??[])),fn($id)=>$id>0)));
                    if (count($companionIds)>4) throw new \RuntimeException('invalid_companions');
                    foreach ($companionIds as $companionId) {
                        $companion=$db->query('SELECT * FROM guests WHERE GuestID = ? FOR UPDATE',[$companionId])->getRowArray();
                        if (!$companion || !empty($companion['DeletedAt']) || (string)$companion['RegistrationOrderID']!==(string)$body['order_id'] || (string)$companion['Type']!=='Companion') throw new \RuntimeException('invalid_companions');
                        $companionEmail=EventGuestModel::normalizeEmail($companion['Email']??'');
                        if ($companionEmail!=='' && $db->table('guests')->where('InvitedByCompanyID',$toId)->where('DeletedAt',null)->where('LOWER(TRIM(Email))',$companionEmail)->where('GuestID !=',$companionId)->countAllResults()>0) throw new \RuntimeException('already_attending');
                        if (!$model->update($companionId,['InvitedByCompanyID'=>$toId,'BanquetCompanyID'=>!empty($companion['BanquetCompanyID'])?$toId:null,'GolfCompanyID'=>!empty($companion['GolfCompanyID'])?$toId:null,'UpdatedBy'=>$actor,'UpdatedIP'=>$this->clientIp()])) throw new \RuntimeException('companion_move_failed');
                    }
                    if ($db->transStatus()===false) throw new \RuntimeException('adjustment_guest_list_failed');
                    $db->transCommit();
                    $row=[];
                } catch (\Throwable $e) {
                    $db->transRollback();
                    $code=$e->getMessage();
                    if (in_array($code,['comp_limit_reached','already_attending','different_event','invalid_companions'],true)) return $this->jsonError(422,$code);
                    return $this->jsonError(422,'adjustment_guest_list_failed');
                }
            } elseif ($type==='') {
                // Financial-only custom charges/credits need no CI4 badge update.
                $row=[];
            } else {
                if (!in_array($type,['Professional','Exhibitor','EXPO','Student'],true)) return $this->jsonError(422,'invalid_attendee_type');
                $row=['Type'=>$type,'Tutorial'=>!empty($after['tutorial'])?'Yes':'No','UpdatedBy'=>$actor,'DeletedAt'=>null,'DeletedBy'=>null,'DeletedIP'=>null];
            }
        }
        // A late author discount records the claimed presentation on the badge,
        // exactly as checkout does, without touching type, list or allotment.
        if (!$selfService && !$managerDeadline && empty($after['swap']) && empty($after['cancelled']) && ($after['comp_reason']??null)==='author' && (int)($after['presentation_id']??0)>0) {
            $claim=['ClaimedPresentationID'=>(int)$after['presentation_id'],'ComplimentaryReason'=>'author','UpdatedBy'=>$actor];
            if (!$model->update((int)$g['GuestID'],$claim)) return $this->jsonError(422,'adjustment_guest_update_failed');
        }
        if ($row && !$model->update((int)$g['GuestID'],$row)) return $this->jsonError(422,'adjustment_guest_update_failed');
        return $this->response->setJSON(['data'=>['id'=>(int)$g['GuestID'],'guest_type'=>$after['attendee_type']??$g['Type'],'tutorial'=>!empty($after['tutorial']),'deleted'=>!empty($after['cancelled'])]]);
    }
    public function emergency(int $eventId)
    {
        if ($deny=$this->hmacOnly()) return $deny;
        $body=$this->request->getJSON(true)??[];
        $model=new EventGuestModel(); $g=$model->where('RegistrationOrderAttendeeID',(string)($body['attendee_id']??''))->where('RegistrationOrderID',(string)($body['order_id']??''))->first();
        if (!$g || !empty($g['DeletedAt'])) return $this->jsonError(404,'registration_not_found');
        $list=(new CompanyGuestListsModel())->find((int)$g['InvitedByCompanyID']);
        if (!$list || (int)$list['EventID']!==$eventId) return $this->jsonError(403,'registration_scope_mismatch');
        $details=\App\Libraries\RegistrationEmergency::read($g,$eventId);
        if (($body['operation']??'read')==='save') {
            if ($details['closed']) return $this->jsonError(423,'event_closed');
            $name=trim((string)($body['name']??'')); $phone=trim((string)($body['phone']??''));
            if (mb_strlen($name)>100 || mb_strlen($phone)>50 || (($name==='')!==($phone==='')) || ($phone!=='' && !preg_match('/^\+[1-9][0-9 () .-]{5,49}$/',$phone))) return $this->jsonError(422,'invalid_emergency_contact');
            if (!\Config\Database::connect('registration')->table('guests')->where('GuestID',(int)$g['GuestID'])->update(['EmergencyContactName'=>$name!==''?$name:null,'EmergencyContactPhone'=>$phone!==''?$phone:null])) return $this->jsonError(500,'emergency_save_failed');
            $details=\App\Libraries\RegistrationEmergency::read(array_merge($g,['EmergencyContactName'=>$name,'EmergencyContactPhone'=>$phone]),$eventId);
        }
        $this->response->setHeader('Cache-Control','private, no-store');
        return $this->response->setJSON(['data'=>$details]);
    }
    private function confirmedProfile(array $g): array
    {
        return ['first_name'=>(string)($g['GivenName']??''),'last_name'=>(string)($g['FamilyName']??''),'nickname'=>(string)($g['Nickname']??''),
          'native_name'=>(string)($g['NativeName']??''),'company'=>(string)($g['Company']??''),'title'=>(string)($g['Title']??''),'mobile'=>(string)($g['Mobile']??'')];
    }

    private function clientIp(): string
    {
        $ip = $this->request->getIPAddress();
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
    }
}
