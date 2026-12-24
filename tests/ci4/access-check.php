<?php
/** Standalone Access Check regression checks; no live database or WordPress site is touched. */
namespace Config { class Database { public static function connect($group = null) { return new \AcDb($group ?: 'default'); } } }
namespace App\Controllers\Api\V1 {
    class BaseApiController {
        public $request; public $response;
        protected function jsonError($status, $code, $details = null) { return ['status' => $status, 'error' => $code, 'details' => $details]; }
        protected function respond($body) { return $body; }
    }
}
namespace App\Models {
    class UserModuleModel { public function userHasModule($id, $code) { return in_array($id, \AcFix::$admins, true); } }
    class AdminAuditLogModel { public function log(...$a) { \AcFix::$audit[] = $a; } }
}
namespace {
    class AcFix { public static $tables = []; public static $updates = []; public static $audit = []; public static $admins = [1]; }
    class AcDb {
        private $group;
        public function __construct($group) { $this->group = $group; }
        public function tableExists($t) { return isset(AcFix::$tables[$t]); }
        public function table($name) { return new AcQuery($this->group, explode(' ', $name)[0]); }
    }
    class AcQuery {
        private $group; private $table; private $filters = []; private $limit = 1000;
        public function __construct($group, $table) { $this->group = $group; $this->table = $table; }
        private static function col($key) { return preg_replace('/^.*\./', '', trim(preg_replace('/LOWER|TRIM|[()]| !=/', '', $key))); }
        private static function norm($v) { return $v === null ? null : strtolower(trim((string) $v)); }
        public function select($f) { return $this; }
        public function join(...$a) { return $this; }
        public function orderBy(...$a) { return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        public function where($key, $value = null) { $this->filters[] = [self::col($key), str_contains($key, '!=') ? 'ne' : 'eq', $value]; return $this; }
        public function whereIn($key, $values) { $this->filters[] = [self::col($key), 'in', $values]; return $this; }
        public function like($key, $value) { $this->filters[] = [self::col($key), 'like', $value]; return $this; }
        public function get() { return $this; }
        private function rows() {
            return array_slice(array_values(array_filter(AcFix::$tables[$this->table] ?? [], function ($row) {
                foreach ($this->filters as [$col, $op, $value]) {
                    $actual = self::norm($row[$col] ?? null);
                    if ($op === 'in') { if (!in_array($actual, array_map([self::class, 'norm'], $value), true)) return false; }
                    elseif ($op === 'like') { if ($actual === null || !str_contains($actual, self::norm($value))) return false; }
                    elseif (($actual === self::norm($value)) !== ($op === 'eq')) return false;
                }
                return true;
            })), 0, $this->limit);
        }
        public function getResultArray() { return $this->rows(); }
        public function getRowArray() { return $this->rows()[0] ?? null; }
        public function update($data) { AcFix::$updates[] = [$this->group, $this->table, $this->filters, $data]; return true; }
    }
    class AcWp {
        public $users = []; public $reachable = true;
        public function isConfigured() { return true; }
        public function lookupByEmailWithStatus($email) {
            foreach ($this->users as $u) if (strtolower($u['user_email']) === strtolower($email)) return ['status' => 'found', 'user' => $u];
            return ['status' => 'not_found', 'user' => null];
        }
        public function lookupByIdWithStatus($id) {
            if (!$this->reachable) return ['status' => 'unavailable', 'user' => null];
            foreach ($this->users as $u) if ($u['wp_user_id'] === $id) return ['status' => 'found', 'user' => $u];
            return ['status' => 'not_found', 'user' => null];
        }
        public function search($q, $limit) { return []; }
        public function resetLink($id) { return ['status' => 200, 'body' => ['reset_url' => 'https://www.testconx.org/reset?key=secret']]; }
    }
    function db_connect($group = null) { return new AcDb($group ?: 'default'); }
    function log_message($level, $message) {}
    $app = is_dir(__DIR__ . '/../../ci4-bundle/app') ? __DIR__ . '/../../ci4-bundle/app' : __DIR__ . '/../../app';
    require $app . '/Libraries/ApiAuthContext.php';
    require $app . '/Libraries/EmailNormalizer.php';
    require $app . '/Libraries/PresentationAssistants.php';
    require $app . '/Libraries/AccessCheck.php';
    require $app . '/Controllers/Api/V1/AdminAccessCheckController.php';
    $checks = 0;
    function check($ok, $message) { global $checks; if (!$ok) throw new RuntimeException('FAIL: ' . $message); $checks++; }

    AcFix::$tables = [
        'users' => [
            ['UserID' => 40, 'UserName' => 'psitzman', 'GivenName' => 'Pam', 'FamilyName' => 'Sitzman', 'Email' => 'psitzman@curbellplastics.com',
             'Active' => 1, 'auth_provider' => 'wordpress', 'wp_user_id' => 500, 'ContactID' => null, 'PasswordHash' => 'never-returned', 'TOTPSecret' => 'never-returned'],
            ['UserID' => 41, 'UserName' => 'old', 'GivenName' => 'Old', 'FamilyName' => 'Login', 'Email' => 'old@example.com',
             'Active' => 1, 'auth_provider' => 'wordpress', 'wp_user_id' => 321, 'ContactID' => 12],
            ['UserID' => 1, 'UserName' => 'Ira', 'GivenName' => 'Ira', 'FamilyName' => 'Feldman', 'Email' => 'ira@example.com', 'Active' => 1, 'wp_user_id' => null, 'ContactID' => null],
        ],
        'contacts' => [
            ['ContactID' => 9, 'GivenName' => 'Pam', 'FamilyName' => 'Sitzman', 'Email' => ' Marketing@CurbellPlastics.com', 'Company' => 'Curbell Plastics', 'WordPressID' => null],
            ['ContactID' => 12, 'GivenName' => 'Old', 'FamilyName' => 'Login', 'Email' => 'old@example.com', 'Company' => null, 'WordPressID' => 321],
            ['ContactID' => 13, 'GivenName' => 'Someone', 'FamilyName' => 'Else', 'Email' => 'else@example.com', 'Company' => null, 'WordPressID' => 777],
        ],
        'events' => [['EventID' => 47, 'Name' => 'Mesa', 'FullName' => 'TestConX Mesa', 'Year' => 2027, 'EventManagerID' => 1]],
        'user_modules' => [['UserID' => 1, 'Code' => 'admin']],
        'sessions' => [['SessionID' => 20, 'EventID' => 47, 'SessionNumber' => '3', 'SessionName' => 'Sockets', 'Coordinator1ID' => 40, 'Coordinator2ID' => 0]],
        'companyguestlists_managers' => [['UserID' => 40, 'CompanyID' => 286, 'EventID' => 47, 'Company' => 'Curbell Plastics']],
        'authors' => [],
        'expodirectory_coordinators' => [['ContactID' => 9, 'IsPrimary' => 1, 'EntryID' => 918, 'EventID' => 47, 'CompanyName' => 'Curbell Plastics', 'DeletedAt' => null]],
        'guests' => [
            ['GuestID' => 8400, 'GivenName' => 'Pam', 'FamilyName' => 'Sitzman', 'Email' => 'psitzman@curbellplastics.com', 'Type' => 'Exhibitor', 'DeletedAt' => null, 'CompanyID' => 286, 'EventID' => 47, 'Company' => 'Curbell Plastics'],
            ['GuestID' => 8401, 'GivenName' => 'Team', 'FamilyName' => 'Inbox', 'Email' => 'marketing@curbellplastics.com', 'Type' => 'EXPO', 'DeletedAt' => null, 'CompanyID' => 286, 'EventID' => 47, 'Company' => 'Curbell Plastics'],
        ],
        'expodirectory' => [['EntryID' => 918, 'EventID' => 47, 'CompanyName' => 'Curbell Plastics', 'ContactEmail' => 'marketing@curbellplastics.com', 'CCEmail' => '', 'DeletedAt' => null]],
    ];
    $wp = new AcWp();
    $wp->users = [['wp_user_id' => 500, 'user_login' => 'psitzman', 'user_email' => 'psitzman@curbellplastics.com', 'display_name' => 'Pam Sitzman', 'first_name' => 'Pam', 'last_name' => 'Sitzman', 'roles' => ['subscriber']]];

    // --- the sign-in email finds the account chain and the same-named contact filed under a generic email
    $r = (new \App\Libraries\AccessCheck($wp))->run('  PSitzman@CurbellPlastics.com ');
    check($r['query']['mode'] === 'email' && $r['wp']['status'] === 'found', 'An email runs an email check against TestConX.org');
    check(count($r['users']) === 1 && $r['users'][0]['id'] === 40 && in_array('wordpress_id', $r['users'][0]['matched_by'], true), 'The portal account is found through its WordPress ID');
    check(!array_key_exists('PasswordHash', $r['users'][0]) && !str_contains(json_encode($r), 'never-returned'), 'Password and two-step secrets are never returned');
    check(count($r['contacts']) === 1 && $r['contacts'][0]['id'] === 9 && $r['contacts'][0]['matched_by'] === ['name'], 'A same-named contact under another email is offered as a name-only candidate');
    check($r['contacts'][0]['linked_user'] === null && $r['contacts'][0]['exhibitor_entries'][0]['id'] === 918, 'The candidate shows the exhibitor entry nobody can reach');
    check($r['users'][0]['sessions'][0]['id'] === 20 && $r['users'][0]['guest_lists'][0]['id'] === 286, 'Coordinator and guest-list roles follow the portal account');
    check(array_column($r['email_records']['guests'], 'id') === [8400], 'A name-only candidate does not pull in records for its email');

    // --- the generic CRM email finds every record carrying it
    $r = (new \App\Libraries\AccessCheck($wp))->run('marketing@curbellplastics.com');
    check($r['wp']['status'] === 'not_found' && $r['users'] === [] && $r['contacts'][0]['matched_by'] === ['email'], 'A generic CRM email reports no TestConX.org or portal account');
    check(array_column($r['email_records']['guests'], 'id') === [8401] && $r['email_records']['exhibitor_contacts'][0]['id'] === 918, 'All guest and exhibitor records using the email are listed');

    // --- deleted WordPress accounts are reported, not silently dropped
    $r = (new \App\Libraries\AccessCheck($wp))->run('old@example.com');
    check($r['wp']['missing_ids'] === [321] && $r['users'][0]['contact_id'] === 12 && $r['contacts'][0]['linked_user']['id'] === 41, 'A portal account tied to a deleted WordPress account is flagged');
    $wp->reachable = false;
    $r = (new \App\Libraries\AccessCheck($wp))->run('old@example.com');
    check($r['wp']['missing_ids'] === [] && $r['wp']['status'] === 'unavailable', 'An unreachable WordPress site is never reported as a deleted account');
    $wp->reachable = true;

    // --- fixes: admin only, verified, audited
    $c = new \App\Controllers\Api\V1\AdminAccessCheckController();
    $c->wpClient = $wp;
    $c->response = new class { public $status; public function setStatusCode($s) { $this->status = $s; return $this; } public function setJSON($b) { return $this; } };
    $call = function (array $body) use ($c) {
        $c->request = new class($body) { private $b; public function __construct($b) { $this->b = $b; } public function getJSON($assoc) { return $this->b; } public function getIPAddress() { return '127.0.0.1'; } };
        return $c->fix();
    };
    \App\Libraries\ApiAuthContext::set(['type' => 'hmac', 'acting_user_id' => 40]);
    $call(['action' => 'set_contact_wp_id', 'contact_id' => 9, 'wp_user_id' => 500]);
    check($c->response->status === 403 && AcFix::$updates === [] && AcFix::$audit === [], 'A non-admin cannot apply a fix');
    $c->request = new class { public function getJSON($assoc) { return ['q' => 'psitzman@curbellplastics.com']; } };
    $c->check();
    check($c->response->status === 403, 'A non-admin cannot run the check');

    \App\Libraries\ApiAuthContext::set(['type' => 'hmac', 'acting_user_id' => 1]);
    check($call(['action' => 'set_contact_wp_id', 'contact_id' => 9, 'wp_user_id' => 999])['error'] === 'wp_user_not_found', 'A WordPress ID that does not exist is refused');
    $wp->users[] = ['wp_user_id' => 777, 'user_login' => 'else', 'user_email' => 'else@example.com'];
    $res = $call(['action' => 'set_contact_wp_id', 'contact_id' => 9, 'wp_user_id' => 777]);
    check($res['error'] === 'wp_id_in_use' && $res['details']['contact_id'] === 13 && AcFix::$updates === [], 'A WordPress ID already on another contact is refused');
    $wp->reachable = false;
    check($call(['action' => 'set_contact_wp_id', 'contact_id' => 9, 'wp_user_id' => 500])['status'] === 502 && AcFix::$updates === [], 'Nothing changes while TestConX.org is unreachable');
    $wp->reachable = true;
    check($call(['action' => 'set_contact_wp_id', 'contact_id' => 9, 'wp_user_id' => 500]) === ['ok' => true], 'A confirmed contact fix succeeds');
    check(AcFix::$updates[0][1] === 'contacts' && AcFix::$updates[0][3] === ['WordPressID' => 500] && AcFix::$updates[0][2] === [['ContactID', 'eq', 9]], 'Only the chosen contact WordPress ID is written');
    check(AcFix::$audit[0][1] === 'contact.set_wordpress_id' && AcFix::$audit[0][4] === ['wp_user_id' => 500, 'previous' => null] && AcFix::$audit[0][0] === 1, 'The fix is audited with the admin and previous value');

    check($call(['action' => 'set_user_wp_id', 'user_id' => 1, 'wp_user_id' => 777])['error'] === 'admin_must_use_local_auth', 'An administrator account is never given TestConX.org sign-in');
    $res = $call(['action' => 'set_user_wp_id', 'user_id' => 41, 'wp_user_id' => 500]);
    check($res['error'] === 'wp_id_in_use' && $res['details']['user_id'] === 40, 'A WordPress account already tied to another portal account is refused');
    check($call(['action' => 'set_user_wp_id', 'user_id' => 41, 'wp_user_id' => 777]) === ['ok' => true] && AcFix::$updates[1][0] === 'control' && AcFix::$updates[1][3] === ['wp_user_id' => 777], 'A portal account can be reconnected to a free WordPress account');
    check(AcFix::$audit[1][4] === ['wp_user_id' => 777, 'previous' => 321], 'The reconnection audit keeps the old WordPress ID');

    $res = $call(['action' => 'reset_link', 'wp_user_id' => 500]);
    check($res['reset_url'] === 'https://www.testconx.org/reset?key=secret' && !str_contains(json_encode(AcFix::$audit), 'secret') && count(AcFix::$updates) === 2, 'A reset link is returned once, never logged, and changes no record');
    $wp->users[] = ['wp_user_id' => 2, 'user_login' => 'siteadmin', 'user_email' => 'admin@testconx.org', 'roles' => ['Administrator']];
    $wp->users[] = ['wp_user_id' => 3, 'user_login' => 'editor', 'user_email' => 'editor@testconx.org', 'roles' => ['editor']];
    $before = count(AcFix::$audit);
    check($call(['action' => 'reset_link', 'wp_user_id' => 2])['error'] === 'wp_admin_reset_refused' && count(AcFix::$audit) === $before, 'A WordPress administrator never gets a reset link');
    check(!empty($call(['action' => 'reset_link', 'wp_user_id' => 3])['reset_url']), 'A WordPress editor can get a reset link');
    check($call(['action' => 'delete_everything', 'wp_user_id' => 500])['error'] === 'unknown_action', 'Unknown actions are refused');
    $c->request = new class { public function getJSON($assoc) { return ['q' => 'a']; } };
    check($c->check()['error'] === 'query_required', 'A one-letter search is refused');
    echo "Passed {$checks} access check checks\n";
}
