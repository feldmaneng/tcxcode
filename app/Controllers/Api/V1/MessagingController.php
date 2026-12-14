<?php
namespace App\Controllers\Api\V1;

use App\Libraries\ApiAuthContext;
use App\Libraries\ModuleAccess;
use App\Models\EventModel;
use App\Models\ExpoDirectoryCoordinatorModel;
use App\Models\ExpoDirectoryModel;
use App\Models\ExpoDirectoryTagModel;
use App\Models\ExpoTagModel;
use App\Models\UserModuleModel;
use Config\Database;

/**
 * Recipient resolution for the portal messaging module.
 *
 *   GET /api/v1/messaging/recipients/exhibitors?event_id=
 *   GET /api/v1/messaging/recipients/authors?event_id=
 *
 * Restricted to admins, expo-module event planners, and the chairs/managers
 * of the event (same rule as the exhibiting-history report). Exhibitor
 * coordinators and session coordinators never see recipient lists.
 */
class MessagingController extends BaseApiController
{
    private function canMessage(?int $userId, int $eventId): bool
    {
        if ($userId === null) return true; // trusted service-to-service call
        if (in_array('admin', ModuleAccess::codesForUser($userId), true)) return true;
        if ((new UserModuleModel())->userHasModule($userId, 'expo')) return true;
        $row = (new EventModel())
            ->select('EventChair1ID, EventChair2ID, EventManagerID, GeneralChairID')
            ->find($eventId);
        if (!$row) return false;
        foreach ($row as $val) {
            if ((int) $val === $userId) return true;
        }
        return false;
    }

    /** @return \CodeIgniter\HTTP\ResponseInterface|null */
    private function guard(int $eventId)
    {
        if ($eventId <= 0) return $this->jsonError(400, 'invalid_event_id');
        if (!$this->canMessage(ApiAuthContext::actingUserId(), $eventId)) {
            return $this->jsonError(403, 'forbidden');
        }
        return null;
    }

    /**
     * GET /api/v1/messaging/access?event_id= — permission probe; also returns
     * the event manager (events.EventManagerID) for the "Cc event manager" option.
     */
    public function access()
    {
        $eventId = (int) ($this->request->getGet('event_id') ?? 0);
        if ($deny = $this->guard($eventId)) return $deny;
        $manager = null;
        try {
            $row = (new EventModel())->select('EventManagerID')->find($eventId);
            $mid = (int) ($row['EventManagerID'] ?? 0);
            if ($mid > 0) {
                $u = $this->usersById([$mid])[$mid] ?? null;
                if ($u) {
                    $email = trim((string) ($u['Email'] ?? ''));
                    $manager = [
                        'user_id' => $mid,
                        'name'    => self::displayName($u['GivenName'] ?? null, $u['FamilyName'] ?? null, $u['UserName'] ?? null),
                        'email'   => $email !== '' ? $email : null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            log_message('error', '[messaging] event manager lookup failed: ' . $e->getMessage());
        }
        return $this->response->setJSON(['allowed' => true, 'event_manager' => $manager]);
    }

    /** @param int[] $ids @return array<int,array> keyed by ContactID */
    private function contactsById(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        try {
            $rows = db_connect()->table('contacts')
                ->select('ContactID, GivenName, FamilyName, Nickname, Email, Company, Phone')
                ->whereIn('ContactID', $ids)->get()->getResultArray();
        } catch (\Throwable $e) {
            try {
                $rows = db_connect()->table('contacts')
                    ->select('ContactID, GivenName, FamilyName, Email')
                    ->whereIn('ContactID', $ids)->get()->getResultArray();
            } catch (\Throwable $e2) {
                log_message('error', '[messaging] contact lookup failed: ' . $e2->getMessage());
                return [];
            }
        }
        $out = [];
        foreach ($rows as $r) $out[(int) $r['ContactID']] = $r;
        return $out;
    }

    /** Control-DB users keyed by UserID (name + email for coordinator cc). */
    private function usersById(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return [];
        try {
            $rows = db_connect('control')->table('users')
                ->select('UserID, ContactID, GivenName, FamilyName, UserName, Email')
                ->whereIn('UserID', $ids)->get()->getResultArray();
            $rows = \App\Libraries\CrmEmail::apply($rows);
        } catch (\Throwable $e) {
            log_message('error', '[messaging] user lookup failed: ' . $e->getMessage());
            return [];
        }
        $out = [];
        foreach ($rows as $u) $out[(int) $u['UserID']] = $u;
        return $out;
    }

    private static function displayName(?string $given, ?string $family, ?string $fallback): ?string
    {
        $name = trim(((string) $given) . ' ' . ((string) $family));
        if ($name !== '') return $name;
        $fb = trim((string) $fallback);
        return $fb !== '' ? $fb : null;
    }

    /** GET /api/v1/messaging/recipients/exhibitors?event_id= */
    public function exhibitorRecipients()
    {
        $eventId = (int) ($this->request->getGet('event_id') ?? 0);
        if ($deny = $this->guard($eventId)) return $deny;

        $rows = (new ExpoDirectoryModel())->builder()
            ->select('EntryID, CompanyID, CompanyName, DirectoryName, BoothNumber, BoothType, Status, CompanyGuestListsID')
            ->where('EventID', $eventId)
            ->where('DeletedAt', null)
            ->orderBy('CompanyName', 'ASC')
            ->get()->getResultArray();

        $entryIds = array_map(fn($r) => (int) $r['EntryID'], $rows);
        $coordsByEntry = $entryIds ? (new ExpoDirectoryCoordinatorModel())->forEntries($entryIds) : [];

        $contactIds = [];
        foreach ($coordsByEntry as $list) {
            foreach ($list as $c) $contactIds[(int) $c['ContactID']] = true;
        }
        $contacts = $this->contactsById(array_keys($contactIds));
        $guestListIds = array_values(array_filter(array_map(fn($r) => (int) ($r['CompanyGuestListsID'] ?? 0), $rows)));
        $portalAccess = \App\Libraries\PortalAccess::forContacts(\App\Libraries\PortalAccess::EXHIBITOR_ENTRY, array_keys($contactIds), $entryIds);
        $guestAccess = $guestListIds
            ? \App\Libraries\PortalAccess::forContacts(\App\Libraries\PortalAccess::GUEST_LIST, array_keys($contactIds), $guestListIds)
            : [];

        $tagIdsByEntry = $entryIds ? (new ExpoDirectoryTagModel())->tagIdsForEntries($entryIds) : [];
        $tagsById = [];
        foreach ((new ExpoTagModel())->allSorted(false) as $t) {
            $tagsById[(int) $t['TagID']] = [
                'id'       => (int) $t['TagID'],
                'name'     => (string) $t['Name'],
                'category' => (string) ($t['Category'] ?? 'sponsorship'),
            ];
        }

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['EntryID'];
            $guestListId = (int) ($r['CompanyGuestListsID'] ?? 0);
            $coords = array_values(array_map(function (array $c) use ($contacts, $portalAccess, $guestAccess, $id, $guestListId) {
                $cid = (int) $c['ContactID'];
                $ct  = $contacts[$cid] ?? null;
                return [
                    'contact_id'  => $cid,
                    'given_name'  => $ct['GivenName'] ?? null,
                    'family_name' => $ct['FamilyName'] ?? null,
                    'name'        => self::displayName($ct['GivenName'] ?? null, $ct['FamilyName'] ?? null, $ct['Nickname'] ?? null),
                    'email'       => $ct['Email'] ?? null,
                    'phone'       => $ct['Phone'] ?? null,
                    'is_primary'  => (int) ($c['IsPrimary'] ?? 0),
                    'portal_access' => $portalAccess[$cid][$id] ?? null,
                    'guest_list_access' => $guestListId > 0 ? ($guestAccess[$cid][$guestListId] ?? null) : null,
                ];
            }, $coordsByEntry[$id] ?? []));

            $tags = array_values(array_filter(array_map(
                fn($tid) => $tagsById[(int) $tid] ?? null,
                $tagIdsByEntry[$id] ?? []
            )));

            $out[] = [
                'entry_id'       => $id,
                'company_id'     => !empty($r['CompanyID']) ? (int) $r['CompanyID'] : null,
                'company_name'   => $r['CompanyName'],
                'directory_name' => $r['DirectoryName'] ?? null,
                'booth_number'   => $r['BoothNumber'] ?? null,
                'booth_type'     => $r['BoothType'] ?? null,
                'status'         => $r['Status'],
                'guest_list_id'  => $guestListId > 0 ? $guestListId : null,
                'tags'           => $tags,
                'coordinators'   => $coords,
            ];
        }

        return $this->response->setJSON(['data' => $out]);
    }

    /** Guest-list manager sign-in and page-opening states for staff reminders. */
    public function guestListAccess()
    {
        $eventId = (int) ($this->request->getGet('event_id') ?? 0);
        if ($deny = $this->guard($eventId)) return $deny;

        $registration = Database::connect('registration');
        $event = (new EventModel())->select('Year')->find($eventId);
        $eventYear = (int) ($event['Year'] ?? 0);
        $listsBuilder = $registration->table('companyguestlists')->select('CompanyID')->where('DeletedAt', null);
        $listsBuilder->groupStart()->where('EventID', $eventId);
        if ($eventYear > 0) {
            $listsBuilder->orGroupStart()
                ->groupStart()->where('EventID IS NULL', null, false)->orWhere('EventID', 0)->groupEnd()
                ->where('Year', $eventYear)->groupEnd();
        }
        $lists = $listsBuilder->groupEnd()->get()->getResultArray();
        $listIds = array_map(fn($row) => (int) $row['CompanyID'], $lists);
        if (!$listIds) return $this->response->setJSON(['data' => []]);

        $managerRows = $registration->table('companyguestlists_managers')
            ->select('CompanyGuestListsID, UserID')->whereIn('CompanyGuestListsID', $listIds)
            ->orderBy('id', 'ASC')->get()->getResultArray();
        $userIds = array_map(fn($row) => (int) $row['UserID'], $managerRows);
        $access = \App\Libraries\PortalAccess::forUsers(\App\Libraries\PortalAccess::GUEST_LIST, $userIds, $listIds);

        $managersByList = [];
        foreach ($managerRows as $row) {
            $listId = (int) $row['CompanyGuestListsID'];
            $userId = (int) $row['UserID'];
            $managersByList[$listId][] = [
                'user_id' => $userId,
                'access' => $access[$userId][$listId] ?? null,
            ];
        }
        $out = array_map(fn($listId) => [
            'list_id' => $listId,
            'managers' => $managersByList[$listId] ?? [],
        ], $listIds);
        return $this->response->setJSON(['data' => $out]);
    }

    /** GET /api/v1/messaging/recipients/authors?event_id= */
    public function authorRecipients()
    {
        $eventId = (int) ($this->request->getGet('event_id') ?? 0);
        if ($deny = $this->guard($eventId)) return $deny;

        $db = Database::connect();

        $sessions = $db->table('sessions')
            ->select('SessionID, SessionNumber, SessionName, Coordinator1ID, Coordinator2ID')
            ->where('EventID', $eventId)
            ->orderBy('SessionNumber', 'ASC')
            ->get()->getResultArray();
        if (!$sessions) return $this->response->setJSON(['data' => []]);

        $sessionsById = [];
        foreach ($sessions as $s) $sessionsById[(int) $s['SessionID']] = $s;

        // Withdrawn / not-selected presentations never appear as recipients.
        $presentations = $db->table('presentations')
            ->select('PresentationID, SessionID, PresentationNumber, Title, Status, Coordinator1ID, Coordinator2ID, CoordinatorsPinned, CompRegistrationsAllowed, CompRegistrationsOverride')
            ->whereIn('SessionID', array_keys($sessionsById))
            ->groupStart()->where('Status', null)->orWhereNotIn('Status', ['withdrawn', 'not_selected'])->groupEnd()
            ->orderBy('PresentationNumber', 'ASC')
            ->get()->getResultArray();

        $pids = array_map(fn($p) => (int) $p['PresentationID'], $presentations);

        $authorsByPres = [];
        if ($pids) {
            $rows = $db->table('authors')
                ->select('authors.AuthorID, authors.PresentationID, authors.AuthorNumber, authors.Presenter, authors.ContactID, authors.GivenName, authors.FamilyName, authors.Company, contacts.Email AS ContactEmail, contacts.GivenName AS ContactGiven, contacts.FamilyName AS ContactFamily, contacts.Nickname AS ContactNick')
                ->join('contacts', 'contacts.ContactID = authors.ContactID', 'left')
                ->whereIn('authors.PresentationID', $pids)
                ->orderBy('authors.AuthorNumber', 'ASC')
                ->orderBy('authors.AuthorID', 'ASC')
                ->get()->getResultArray();
            foreach ($rows as $a) {
                $authorsByPres[(int) $a['PresentationID']][] = [
                    'author_id'     => (int) $a['AuthorID'],
                    'author_number' => $a['AuthorNumber'] === null ? null : (int) $a['AuthorNumber'],
                    'presenter'     => (int) ($a['Presenter'] ?? 0),
                    'contact_id'    => $a['ContactID'] === null ? null : (int) $a['ContactID'],
                    'given_name'    => ($a['GivenName'] ?? '') !== '' ? $a['GivenName'] : ($a['ContactGiven'] ?? null),
                    'family_name'   => ($a['FamilyName'] ?? '') !== '' ? $a['FamilyName'] : ($a['ContactFamily'] ?? null),
                    'company'       => $a['Company'] ?? null,
                    'email'         => $a['ContactEmail'] ?? null,
                ];
            }
        }

        // Coordinator identity: per-presentation override wins when pinned,
        // otherwise the session coordinators apply.
        $userIds = [];
        foreach ($presentations as $p) {
            $s = $sessionsById[(int) ($p['SessionID'] ?? 0)] ?? null;
            $pinned = (int) ($p['CoordinatorsPinned'] ?? 0) === 1;
            $c1 = $pinned ? ($p['Coordinator1ID'] ?? null) : ($s['Coordinator1ID'] ?? $p['Coordinator1ID'] ?? null);
            $c2 = $pinned ? ($p['Coordinator2ID'] ?? null) : ($s['Coordinator2ID'] ?? $p['Coordinator2ID'] ?? null);
            foreach ([$c1, $c2] as $cid) { if ($cid) $userIds[(int) $cid] = true; }
        }
        $users = $this->usersById(array_keys($userIds));
        $authorContactIds = [];
        foreach ($authorsByPres as $authors) {
            foreach ($authors as $author) {
                if (!empty($author['contact_id'])) $authorContactIds[(int) $author['contact_id']] = true;
            }
        }
        $authorAccess = \App\Libraries\PortalAccess::forContacts(\App\Libraries\PortalAccess::PRESENTATION, array_keys($authorContactIds), $pids);
        foreach ($authorsByPres as $pid => &$authors) {
            foreach ($authors as &$author) {
                $cid = (int) ($author['contact_id'] ?? 0);
                $author['portal_access'] = $cid > 0 ? ($authorAccess[$cid][$pid] ?? null) : null;
            }
            unset($author);
        }
        unset($authors);
        $coordinatorPresentationAccess = \App\Libraries\PortalAccess::forUsers(\App\Libraries\PortalAccess::PRESENTATION, array_keys($userIds), $pids);
        $coordinatorSessionAccess = \App\Libraries\PortalAccess::forUsers(\App\Libraries\PortalAccess::SESSION, array_keys($userIds), array_keys($sessionsById));
        $userShape = function ($id, int $pid, ?int $sid) use ($users, $coordinatorPresentationAccess, $coordinatorSessionAccess) {
            $u = $id ? ($users[(int) $id] ?? null) : null;
            if (!$u) return null;
            $uid = (int) $u['UserID'];
            return [
                'user_id' => $uid,
                'name'    => self::displayName($u['GivenName'] ?? null, $u['FamilyName'] ?? null, $u['UserName'] ?? null),
                'email'   => $u['Email'] ?? null,
                'presentation_access' => $coordinatorPresentationAccess[$uid][$pid] ?? null,
                'session_access' => $sid ? ($coordinatorSessionAccess[$uid][$sid] ?? null) : null,
            ];
        };

        $out = [];
        foreach ($presentations as $p) {
            $pid = (int) $p['PresentationID'];
            $s = $sessionsById[(int) ($p['SessionID'] ?? 0)] ?? [];
            $pinned = (int) ($p['CoordinatorsPinned'] ?? 0) === 1;
            $c1 = $pinned ? ($p['Coordinator1ID'] ?? null) : ($s['Coordinator1ID'] ?? $p['Coordinator1ID'] ?? null);
            $c2 = $pinned ? ($p['Coordinator2ID'] ?? null) : ($s['Coordinator2ID'] ?? $p['Coordinator2ID'] ?? null);
            $out[] = [
                'presentation_id'     => $pid,
                'presentation_number' => $p['PresentationNumber'] === null ? null : (int) $p['PresentationNumber'],
                'title'               => $p['Title'] ?? null,
                'status'              => $p['Status'] ?? null,
                'session_id'          => isset($p['SessionID']) ? (int) $p['SessionID'] : null,
                'session_number'      => $s['SessionNumber'] ?? null,
                'session_name'        => $s['SessionName'] ?? null,
                'coordinator1'        => $userShape($c1, $pid, isset($p['SessionID']) ? (int) $p['SessionID'] : null),
                'coordinator2'        => $userShape($c2, $pid, isset($p['SessionID']) ? (int) $p['SessionID'] : null),
                'authors'             => $authorsByPres[$pid] ?? [],
                'assistant_emails'    => \App\Libraries\PresentationAssistants::emails($pid),
                'author_discount_limit' => max(0, (int) ($p['CompRegistrationsOverride'] ?? $p['CompRegistrationsAllowed'] ?? 1)),
            ];
        }

        return $this->response->setJSON(['data' => $out]);
    }
}
