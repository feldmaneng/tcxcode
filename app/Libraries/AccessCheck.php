<?php
namespace App\Libraries;

use Config\Database;

/**
 * Read-only facts for the admin Access Check: every TestConX.org (WordPress)
 * account, portal account and CRM contact reachable from one email or
 * WordPress ID, with the access each record carries.
 *
 * Diagnosis rules live in Office (src/lib/access-check.ts); this class only
 * reports what is stored. `users` is in the control DB, contacts/events/
 * sessions/presentations in the default DB and guest lists/exhibitors in the
 * registration DB, so records are joined in PHP, never across databases.
 */
final class AccessCheck
{
    private const CAP = 25;
    private const CONTACT_FIELDS = 'ContactID, GivenName, FamilyName, Email, Company, WordPressID';

    /** @var mixed WpLookupClient (or a test double with the same lookups) */
    private $wpClient;
    private array $users = [];
    private array $contacts = [];
    private array $wp = [];
    private array $wpMissing = [];
    private string $wpStatus = 'not_found';

    public function __construct($wpClient)
    {
        $this->wpClient = $wpClient;
    }

    public function run(string $raw): array
    {
        $raw = trim($raw);
        $email = EmailNormalizer::normalize($raw);
        $wpId = ($email === null && ctype_digit($raw)) ? (int) $raw : 0;
        $mode = $email !== null ? 'email' : ($wpId > 0 ? 'wordpress_id' : 'name');
        $control = Database::connect('control');
        $app = Database::connect();

        if ($mode === 'email') {
            $r = $this->wpClient->lookupByEmailWithStatus($email);
            $this->wpStatus = $r['status'];
            if ($r['user']) $this->addWp($r['user'], 'email');
            $this->addUsers($control->table('users')->where('LOWER(Email)', $email)
                ->limit(self::CAP)->get()->getResultArray(), 'email');
            $this->addContacts($app->table('contacts')->select(self::CONTACT_FIELDS)
                ->where('LOWER(TRIM(Email))', $email)->limit(self::CAP)->get()->getResultArray(), 'email');
            $this->expand([]);
            $this->addNameMatches();
        } elseif ($mode === 'wordpress_id') {
            $r = $this->wpClient->lookupByIdWithStatus($wpId);
            $this->wpStatus = $r['status'];
            if ($r['user']) $this->addWp($r['user'], 'wordpress_id');
            elseif ($r['status'] === 'not_found') $this->wpMissing[$wpId] = true;
            $this->expand([$wpId]);
            $this->addNameMatches();
        } else {
            $this->searchByName($raw);
        }

        $detailed = $mode !== 'name';
        $emails = [];
        if ($detailed) {
            if ($email !== null) $emails[$email] = true;
            foreach ($this->wp as $w) $this->collectEmail($emails, $w['user_email']);
            foreach ($this->users as $u) $this->collectEmail($emails, $u['Email'] ?? null);
            foreach ($this->contacts as $c) {
                if (!in_array('name', $c['_matched'], true) || count($c['_matched']) > 1) {
                    $this->collectEmail($emails, $c['Email'] ?? null);
                }
            }
        }
        $events = $detailed ? $this->eventLabels() : ['labels' => [], 'rows' => []];

        return [
            'query' => ['raw' => $raw, 'mode' => $mode, 'email' => $email, 'wp_user_id' => $wpId > 0 ? $wpId : null],
            'wp' => [
                'status' => $this->wpStatus,
                'users' => array_values($this->wp),
                'missing_ids' => array_map('intval', array_keys($this->wpMissing)),
            ],
            'users' => $this->shapeUsers($detailed, $events),
            'contacts' => $this->shapeContacts($detailed, $events['labels']),
            'email_records' => $detailed
                ? $this->emailRecords(array_slice(array_keys($emails), 0, 6), $events['labels'])
                : ['guests' => [], 'exhibitor_contacts' => [], 'pending_assistants' => []],
        ];
    }

    // ---------------------------------------------------------------- matching

    private function collectEmail(array &$emails, $value): void
    {
        $e = EmailNormalizer::normalize(is_string($value) ? $value : null);
        if ($e !== null) $emails[$e] = true;
    }

    private function addWp(array $u, string $reason): void
    {
        $id = (int) ($u['wp_user_id'] ?? 0);
        if ($id <= 0) return;
        if (!isset($this->wp[$id])) {
            if (count($this->wp) >= self::CAP) return;
            $this->wp[$id] = [
                'wp_user_id'   => $id,
                'user_login'   => (string) ($u['user_login'] ?? $u['username'] ?? ''),
                'user_email'   => (string) ($u['user_email'] ?? $u['email'] ?? ''),
                'display_name' => (string) ($u['display_name'] ?? ''),
                'first_name'   => (string) ($u['first_name'] ?? ''),
                'last_name'    => (string) ($u['last_name'] ?? ''),
                'roles'        => array_values((array) ($u['roles'] ?? [])),
                'matched_by'   => [],
            ];
        }
        if (!in_array($reason, $this->wp[$id]['matched_by'], true)) $this->wp[$id]['matched_by'][] = $reason;
    }

    /** @return bool true when a new row was added */
    private function addUsers(array $rows, string $reason): bool
    {
        $added = false;
        foreach ($rows as $r) {
            $id = (int) ($r['UserID'] ?? 0);
            if ($id <= 0) continue;
            if (!isset($this->users[$id])) {
                if (count($this->users) >= self::CAP) continue;
                $this->users[$id] = $r + ['_matched' => []];
                $added = true;
            }
            if (!in_array($reason, $this->users[$id]['_matched'], true)) $this->users[$id]['_matched'][] = $reason;
        }
        return $added;
    }

    private function addContacts(array $rows, string $reason): bool
    {
        $added = false;
        foreach ($rows as $r) {
            $id = (int) ($r['ContactID'] ?? 0);
            if ($id <= 0) continue;
            if (!isset($this->contacts[$id])) {
                if (count($this->contacts) >= self::CAP) continue;
                $this->contacts[$id] = $r + ['_matched' => []];
                $added = true;
            } elseif ($reason === 'name') {
                continue; // already matched on something stronger than a name
            }
            if (!in_array($reason, $this->contacts[$id]['_matched'], true)) $this->contacts[$id]['_matched'][] = $reason;
        }
        return $added;
    }

    /** Follow WordPress IDs and portal ↔ CRM links until nothing new turns up. */
    private function expand(array $seedWpIds): void
    {
        $control = Database::connect('control');
        $app = Database::connect();
        $looked = [];
        for ($pass = 0; $pass < 4; $pass++) {
            $changed = false;

            $wpIds = array_fill_keys(array_map('intval', $seedWpIds), true);
            foreach ($this->wp as $id => $_) $wpIds[(int) $id] = true;
            foreach ($this->users as $u) if ((int) ($u['wp_user_id'] ?? 0) > 0) $wpIds[(int) $u['wp_user_id']] = true;
            foreach ($this->contacts as $c) if ((int) ($c['WordPressID'] ?? 0) > 0) $wpIds[(int) $c['WordPressID']] = true;
            $wpIds = array_keys($wpIds);

            if ($wpIds) {
                $changed = $this->addUsers($control->table('users')->whereIn('wp_user_id', $wpIds)
                    ->limit(self::CAP)->get()->getResultArray(), 'wordpress_id') || $changed;
                $changed = $this->addContacts($app->table('contacts')->select(self::CONTACT_FIELDS)
                    ->whereIn('WordPressID', $wpIds)->limit(self::CAP)->get()->getResultArray(), 'wordpress_id') || $changed;
            }

            $contactIds = [];
            foreach ($this->users as $u) if ((int) ($u['ContactID'] ?? 0) > 0) $contactIds[(int) $u['ContactID']] = true;
            $missing = array_values(array_diff(array_keys($contactIds), array_keys($this->contacts)));
            if ($missing) {
                $changed = $this->addContacts($app->table('contacts')->select(self::CONTACT_FIELDS)
                    ->whereIn('ContactID', $missing)->get()->getResultArray(), 'portal_link') || $changed;
            }
            if ($this->contacts) {
                $changed = $this->addUsers($control->table('users')->whereIn('ContactID', array_keys($this->contacts))
                    ->limit(self::CAP)->get()->getResultArray(), 'crm_link') || $changed;
            }

            // WordPress accounts referenced by a record but not fetched yet.
            foreach ($wpIds as $id) {
                if (isset($this->wp[$id]) || isset($looked[$id]) || count($looked) >= 8) continue;
                $looked[$id] = true;
                $r = $this->wpClient->lookupByIdWithStatus((int) $id);
                if ($r['user']) { $this->addWp($r['user'], 'wordpress_id'); $changed = true; }
                elseif ($r['status'] === 'not_found') $this->wpMissing[$id] = true;
                elseif ($this->wpStatus === 'found' || $this->wpStatus === 'not_found') $this->wpStatus = $r['status'];
            }

            if (!$changed) break;
        }
    }

    /**
     * CRM contacts with exactly the same name as a matched account. They are
     * candidates only (reason "name"): a person filed under a generic or old
     * email is otherwise invisible to an email search.
     */
    private function addNameMatches(): void
    {
        $names = [];
        foreach ($this->wp as $w) $names[] = [$w['first_name'], $w['last_name']];
        foreach ($this->users as $u) $names[] = [(string) ($u['GivenName'] ?? ''), (string) ($u['FamilyName'] ?? '')];
        foreach ($this->contacts as $c) $names[] = [(string) ($c['GivenName'] ?? ''), (string) ($c['FamilyName'] ?? '')];
        $seen = [];
        $app = Database::connect();
        foreach ($names as [$given, $family]) {
            $given = trim($given); $family = trim($family);
            $key = strtolower($given . '|' . $family);
            if ($given === '' || $family === '' || isset($seen[$key]) || count($seen) >= 4) continue;
            $seen[$key] = true;
            $this->addContacts($app->table('contacts')->select(self::CONTACT_FIELDS)
                ->where('GivenName', $given)->where('FamilyName', $family)
                ->limit(10)->get()->getResultArray(), 'name');
        }
    }

    private function searchByName(string $q): void
    {
        $control = Database::connect('control');
        $app = Database::connect();
        $tokens = preg_split('/\s+/', $q) ?: [$q];
        $first = (string) $tokens[0];
        $last = (string) $tokens[count($tokens) - 1];

        foreach (['UserName', 'GivenName', 'FamilyName'] as $col) {
            $this->addUsers($control->table('users')->like($col, $q)->limit(self::CAP)->get()->getResultArray(), 'name');
        }
        if (count($tokens) > 1) {
            $this->addUsers($control->table('users')->like('GivenName', $first)->like('FamilyName', $last)
                ->limit(self::CAP)->get()->getResultArray(), 'name');
            $this->addContacts($app->table('contacts')->select(self::CONTACT_FIELDS)
                ->like('GivenName', $first)->like('FamilyName', $last)
                ->limit(self::CAP)->get()->getResultArray(), 'name');
        } else {
            foreach (['GivenName', 'FamilyName'] as $col) {
                $this->addContacts($app->table('contacts')->select(self::CONTACT_FIELDS)
                    ->like($col, $q)->limit(self::CAP)->get()->getResultArray(), 'name');
            }
        }

        if (!$this->wpClient->isConfigured()) { $this->wpStatus = 'unconfigured'; return; }
        try {
            foreach ($this->wpClient->search($q, 10) as $u) $this->addWp($u, 'name');
        } catch (\Throwable $e) {
            $this->wpStatus = 'unavailable';
            return;
        }
        $this->wpStatus = $this->wp ? 'found' : 'not_found';
    }

    // ----------------------------------------------------------------- shaping

    /** @return array{labels: array<int,string>, rows: array<int,array>} */
    private function eventLabels(): array
    {
        try {
            $rows = Database::connect()->table('events')->get()->getResultArray();
        } catch (\Throwable $e) {
            log_message('error', '[AccessCheck] events lookup failed: ' . $e->getMessage());
            $rows = [];
        }
        $labels = [];
        foreach ($rows as $e) {
            $labels[(int) $e['EventID']] = trim((string) (($e['FullName'] ?? '') ?: ($e['Name'] ?? '')) . ' ' . (string) ($e['Year'] ?? ''));
        }
        return ['labels' => $labels, 'rows' => $rows];
    }

    private function shapeUsers(bool $detailed, array $events): array
    {
        if (!$this->users) return [];
        $ids = array_keys($this->users);
        $modules = [];
        try {
            $rows = Database::connect('control')->table('user_modules um')->select('um.UserID, m.Code')
                ->join('modules m', 'm.ModuleID = um.ModuleID')->whereIn('um.UserID', $ids)->get()->getResultArray();
            foreach ($rows as $r) $modules[(int) $r['UserID']][] = (string) $r['Code'];
        } catch (\Throwable $e) {
            log_message('error', '[AccessCheck] module lookup failed: ' . $e->getMessage());
        }

        $eventRoles = []; $sessions = []; $lists = [];
        if ($detailed) {
            $roleColumns = [
                'EventManagerID' => 'Event manager', 'GeneralChairID' => 'General chair',
                'EventChair1ID' => 'Event chair', 'EventChair2ID' => 'Event chair',
                'GraphicDesignerID' => 'Graphic designer',
            ];
            foreach ($events['rows'] as $e) {
                foreach ($roleColumns as $col => $label) {
                    $uid = (int) ($e[$col] ?? 0);
                    if ($uid <= 0 || !isset($this->users[$uid])) continue;
                    $eid = (int) $e['EventID'];
                    $eventRoles[$uid][$eid]['id'] = $eid;
                    $eventRoles[$uid][$eid]['name'] = $events['labels'][$eid] ?? ('Event ' . $eid);
                    $eventRoles[$uid][$eid]['roles'][$label] = $label;
                }
            }
            try {
                $seen = [];
                foreach (['Coordinator1ID', 'Coordinator2ID'] as $col) {
                    $rows = Database::connect()->table('sessions')
                        ->select('SessionID, EventID, SessionNumber, SessionName, Coordinator1ID, Coordinator2ID')
                        ->whereIn($col, $ids)->get()->getResultArray();
                    foreach ($rows as $s) {
                        $uid = (int) $s[$col]; $sid = (int) $s['SessionID'];
                        if (isset($seen[$uid][$sid])) continue;
                        $seen[$uid][$sid] = true;
                        $sessions[$uid][] = [
                            'id' => $sid, 'event_id' => (int) $s['EventID'],
                            'event' => $events['labels'][(int) $s['EventID']] ?? '',
                            'label' => trim((string) ($s['SessionNumber'] ?? '') . ' ' . (string) ($s['SessionName'] ?? '')),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                log_message('error', '[AccessCheck] session lookup failed: ' . $e->getMessage());
            }
            try {
                $rows = Database::connect('registration')->table('companyguestlists_managers m')
                    ->select('m.UserID, l.CompanyID, l.EventID, l.Company')
                    ->join('companyguestlists l', 'l.CompanyID = m.CompanyGuestListsID')
                    ->whereIn('m.UserID', $ids)->get()->getResultArray();
                foreach ($rows as $l) {
                    $lists[(int) $l['UserID']][] = [
                        'id' => (int) $l['CompanyID'], 'event_id' => (int) $l['EventID'],
                        'event' => $events['labels'][(int) $l['EventID']] ?? '',
                        'company' => (string) ($l['Company'] ?? ''),
                    ];
                }
            } catch (\Throwable $e) {
                log_message('error', '[AccessCheck] guest-list lookup failed: ' . $e->getMessage());
            }
        }

        $out = [];
        foreach ($this->users as $id => $u) {
            $codes = $modules[$id] ?? [];
            $roles = [];
            foreach ($eventRoles[$id] ?? [] as $r) {
                $roles[] = ['id' => $r['id'], 'name' => $r['name'], 'roles' => array_values($r['roles'])];
            }
            $out[] = [
                'id'            => (int) $id,
                'username'      => (string) ($u['UserName'] ?? ''),
                'given_name'    => (string) ($u['GivenName'] ?? ''),
                'family_name'   => (string) ($u['FamilyName'] ?? ''),
                'email'         => ($u['Email'] ?? '') !== '' ? (string) $u['Email'] : null,
                'active'        => (int) ($u['Active'] ?? 0) === 1,
                'auth_provider' => (string) (($u['auth_provider'] ?? '') ?: 'local'),
                'wp_user_id'    => (int) ($u['wp_user_id'] ?? 0) > 0 ? (int) $u['wp_user_id'] : null,
                'contact_id'    => (int) ($u['ContactID'] ?? 0) > 0 ? (int) $u['ContactID'] : null,
                'last_login_at' => !empty($u['LastLoginAt']) ? (string) $u['LastLoginAt'] : null,
                'is_admin'      => in_array('admin', $codes, true),
                'modules'       => $codes,
                'matched_by'    => $u['_matched'],
                'events'        => $roles,
                'sessions'      => $sessions[$id] ?? [],
                'guest_lists'   => $lists[$id] ?? [],
            ];
        }
        return $out;
    }

    private function shapeContacts(bool $detailed, array $eventLabels): array
    {
        if (!$this->contacts) return [];
        $ids = array_keys($this->contacts);

        $linked = [];
        foreach (Database::connect('control')->table('users')->select('UserID, UserName, ContactID')
            ->whereIn('ContactID', $ids)->get()->getResultArray() as $u) {
            $linked[(int) $u['ContactID']] = ['id' => (int) $u['UserID'], 'username' => (string) $u['UserName']];
        }

        $presentations = []; $entries = [];
        if ($detailed) {
            $app = Database::connect();
            $visible = fn($status) => $status === null || $status === '' || $status === 'active';
            try {
                $rows = $app->table('authors a')
                    ->select('a.ContactID, a.Presenter, p.PresentationID, p.Title, p.Event, p.Year, p.Status')
                    ->join('presentations p', 'p.PresentationID = a.PresentationID')
                    ->whereIn('a.ContactID', $ids)->orderBy('p.PresentationID', 'DESC')->limit(200)
                    ->get()->getResultArray();
                foreach ($rows as $r) {
                    $presentations[(int) $r['ContactID']][] = [
                        'id' => (int) $r['PresentationID'], 'title' => (string) ($r['Title'] ?? ''),
                        'event' => trim((string) ($r['Event'] ?? '') . ' ' . (string) ($r['Year'] ?? '')),
                        'role' => !empty($r['Presenter']) ? 'presenter' : 'author',
                        'visible' => $visible($r['Status'] ?? null),
                    ];
                }
                if (PresentationAssistants::available()) {
                    $rows = $app->table('presentation_assistants a')
                        ->select('a.ContactID, p.PresentationID, p.Title, p.Event, p.Year, p.Status')
                        ->join('presentations p', 'p.PresentationID = a.PresentationID')
                        ->whereIn('a.ContactID', $ids)->where('a.Status', 'approved')
                        ->orderBy('p.PresentationID', 'DESC')->limit(200)->get()->getResultArray();
                    foreach ($rows as $r) {
                        $presentations[(int) $r['ContactID']][] = [
                            'id' => (int) $r['PresentationID'], 'title' => (string) ($r['Title'] ?? ''),
                            'event' => trim((string) ($r['Event'] ?? '') . ' ' . (string) ($r['Year'] ?? '')),
                            'role' => 'assistant', 'visible' => $visible($r['Status'] ?? null),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                log_message('error', '[AccessCheck] presentation lookup failed: ' . $e->getMessage());
            }
            try {
                $rows = Database::connect('registration')->table('expodirectory_coordinators c')
                    ->select('c.ContactID, c.IsPrimary, e.EntryID, e.EventID, e.CompanyName')
                    ->join('expodirectory e', 'e.EntryID = c.EntryID')
                    ->whereIn('c.ContactID', $ids)->where('e.DeletedAt', null)
                    ->orderBy('e.EntryID', 'DESC')->limit(200)->get()->getResultArray();
                foreach ($rows as $r) {
                    $entries[(int) $r['ContactID']][] = [
                        'id' => (int) $r['EntryID'], 'event_id' => (int) ($r['EventID'] ?? 0),
                        'event' => $eventLabels[(int) ($r['EventID'] ?? 0)] ?? '',
                        'company' => (string) ($r['CompanyName'] ?? ''), 'primary' => !empty($r['IsPrimary']),
                    ];
                }
            } catch (\Throwable $e) {
                log_message('error', '[AccessCheck] exhibitor lookup failed: ' . $e->getMessage());
            }
        }

        $out = [];
        foreach ($this->contacts as $id => $c) {
            $out[] = [
                'id'                => (int) $id,
                'given_name'        => (string) ($c['GivenName'] ?? ''),
                'family_name'       => (string) ($c['FamilyName'] ?? ''),
                'email'             => trim((string) ($c['Email'] ?? '')) !== '' ? trim((string) $c['Email']) : null,
                'company'           => ($c['Company'] ?? '') !== '' ? (string) $c['Company'] : null,
                'wordpress_id'      => (int) ($c['WordPressID'] ?? 0) > 0 ? (int) $c['WordPressID'] : null,
                'matched_by'        => $c['_matched'],
                'linked_user'       => $linked[$id] ?? null,
                'presentations'     => $presentations[$id] ?? [],
                'exhibitor_entries' => $entries[$id] ?? [],
            ];
        }
        return $out;
    }

    /** Records that carry one of the emails without being tied to an account. */
    private function emailRecords(array $emails, array $eventLabels): array
    {
        $guests = []; $exhibitors = []; $assistants = [];
        $reg = Database::connect('registration');
        $app = Database::connect();
        foreach ($emails as $email) {
            try {
                $rows = $reg->table('guests g')
                    ->select('g.GuestID, g.GivenName, g.FamilyName, g.Email, g.Type, g.DeletedAt, l.CompanyID, l.EventID, l.Company')
                    ->join('companyguestlists l', 'l.CompanyID = g.InvitedByCompanyID')
                    ->where('LOWER(TRIM(g.Email))', $email)->orderBy('g.GuestID', 'DESC')->limit(30)
                    ->get()->getResultArray();
                foreach ($rows as $g) {
                    $guests[(int) $g['GuestID']] = [
                        'id' => (int) $g['GuestID'],
                        'name' => trim((string) ($g['GivenName'] ?? '') . ' ' . (string) ($g['FamilyName'] ?? '')),
                        'email' => $email, 'type' => (string) ($g['Type'] ?? ''),
                        'removed' => !empty($g['DeletedAt']),
                        'event_id' => (int) $g['EventID'], 'event' => $eventLabels[(int) $g['EventID']] ?? '',
                        'list_id' => (int) $g['CompanyID'], 'list' => (string) ($g['Company'] ?? ''),
                    ];
                }
                foreach (['ContactEmail' => 'Contact email', 'CCEmail' => 'Cc email'] as $col => $label) {
                    $q = $reg->table('expodirectory')->select('EntryID, EventID, CompanyName')->where('DeletedAt', null);
                    $rows = ($col === 'CCEmail' ? $q->like($col, $email) : $q->where($col, $email))
                        ->orderBy('EntryID', 'DESC')->limit(30)->get()->getResultArray();
                    foreach ($rows as $e) {
                        $exhibitors[$e['EntryID'] . $col] = [
                            'id' => (int) $e['EntryID'], 'event_id' => (int) ($e['EventID'] ?? 0),
                            'event' => $eventLabels[(int) ($e['EventID'] ?? 0)] ?? '',
                            'company' => (string) ($e['CompanyName'] ?? ''), 'field' => $label, 'email' => $email,
                        ];
                    }
                }
                if (PresentationAssistants::available()) {
                    $rows = $app->table('presentation_assistants')->select('PresentationID, Email, Status')
                        ->where('Email', $email)->where('Status !=', 'approved')->limit(30)->get()->getResultArray();
                    foreach ($rows as $a) {
                        $assistants[] = ['presentation_id' => (int) $a['PresentationID'], 'email' => $email, 'status' => (string) $a['Status']];
                    }
                }
            } catch (\Throwable $e) {
                log_message('error', '[AccessCheck] email record lookup failed: ' . $e->getMessage());
            }
        }
        return [
            'guests' => array_values($guests),
            'exhibitor_contacts' => array_values($exhibitors),
            'pending_assistants' => $assistants,
        ];
    }
}
