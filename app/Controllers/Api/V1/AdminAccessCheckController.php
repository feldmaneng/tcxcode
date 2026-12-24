<?php
namespace App\Controllers\Api\V1;

use App\Libraries\AccessCheck;
use App\Libraries\ApiAuthContext;
use App\Libraries\WpLookupClient;
use App\Models\AdminAuditLogModel;
use App\Models\UserModuleModel;

/**
 * Admin Access Check — diagnoses whether one person can sign in with
 * TestConX.org and reach their portal items, and applies the fixes an admin
 * confirms. Reading is never a side effect: only fix() writes, and every
 * write is recorded in the admin audit log with the previous value.
 */
class AdminAccessCheckController extends BaseApiController
{
    /** @var mixed|null test seam; production uses a fresh WpLookupClient */
    public $wpClient = null;

    private function wp()
    {
        return $this->wpClient ?? new WpLookupClient();
    }

    private function requireAdminActor(): ?int
    {
        $actorId = ApiAuthContext::actingUserId();
        if (!$actorId) {
            $this->response->setStatusCode(401)->setJSON(['error' => 'acting_user_required']);
            return null;
        }
        if (!(new UserModuleModel())->userHasModule($actorId, 'admin')) {
            $this->response->setStatusCode(403)->setJSON(['error' => 'admin_required']);
            return null;
        }
        return $actorId;
    }

    private function audit(int $actorId, string $action, string $type, string $id, array $details): void
    {
        (new AdminAuditLogModel())->log($actorId, $action, $type, $id, $details, $this->request->getIPAddress());
    }

    /** POST /api/v1/admin/access-check  Body: { q } — email, WordPress ID or name. */
    public function check()
    {
        if (!$this->requireAdminActor()) return $this->response;
        $body = $this->request->getJSON(true) ?? [];
        $q = trim((string) ($body['q'] ?? ''));
        if (strlen($q) < 2 || strlen($q) > 200) return $this->jsonError(422, 'query_required');
        return $this->respond(['data' => (new AccessCheck($this->wp()))->run($q)]);
    }

    /**
     * POST /api/v1/admin/access-check/fix
     * Body: { action: 'set_contact_wp_id', contact_id, wp_user_id }
     *     | { action: 'set_user_wp_id', user_id, wp_user_id }
     *     | { action: 'clear_user_wp_id', user_id, wp_user_id }   (unlink)
     *     | { action: 'move_user_wp_id', from_user_id, user_id, wp_user_id }
     *     | { action: 'reset_link', wp_user_id }
     * Linking a portal account to a CRM contact uses admin/users/set-contact.
     */
    public function fix()
    {
        if (!($actorId = $this->requireAdminActor())) return $this->response;
        $body = $this->request->getJSON(true) ?? [];
        $action = (string) ($body['action'] ?? '');
        $wpId = (int) ($body['wp_user_id'] ?? 0);
        if (!in_array($action, ['set_contact_wp_id', 'set_user_wp_id', 'clear_user_wp_id', 'move_user_wp_id', 'reset_link'], true)) {
            return $this->jsonError(422, 'unknown_action');
        }
        if ($wpId <= 0) return $this->jsonError(422, 'wp_user_id_required');

        // Unlinking must work when the WordPress account is deleted or the site
        // is unreachable, so it is handled before the WordPress lookup. The
        // caller names the ID it saw; a record that changed since is refused.
        if ($action === 'clear_user_wp_id') {
            $userId = (int) ($body['user_id'] ?? 0);
            $control = db_connect('control');
            $user = $userId > 0
                ? $control->table('users')->select('UserID, wp_user_id')->where('UserID', $userId)->get()->getRowArray()
                : null;
            if (!$user) return $this->jsonError(404, 'user_not_found');
            if ((int) ($user['wp_user_id'] ?? 0) !== $wpId) return $this->jsonError(409, 'wp_id_changed');
            $control->table('users')->where('UserID', $userId)->where('wp_user_id', $wpId)->update(['wp_user_id' => null]);
            $this->audit($actorId, 'user.clear_wp_user_id', 'user', (string) $userId, [
                'wp_user_id' => null,
                'previous'   => $wpId,
            ]);
            return $this->respond(['ok' => true]);
        }

        // Never point a record at a WordPress account we could not confirm.
        $found = $this->wp()->lookupByIdWithStatus($wpId);
        if ($found['status'] === 'not_found') return $this->jsonError(409, 'wp_user_not_found');
        if ($found['status'] !== 'found') return $this->jsonError(502, 'wp_unavailable');

        if ($action === 'set_contact_wp_id') {
            $contactId = (int) ($body['contact_id'] ?? 0);
            $app = db_connect();
            $contact = $contactId > 0
                ? $app->table('contacts')->select('ContactID, WordPressID')->where('ContactID', $contactId)->get()->getRowArray()
                : null;
            if (!$contact) return $this->jsonError(404, 'contact_not_found');
            $other = $app->table('contacts')->select('ContactID')->where('WordPressID', $wpId)
                ->where('ContactID !=', $contactId)->limit(1)->get()->getRowArray();
            if ($other) return $this->jsonError(409, 'wp_id_in_use', ['contact_id' => (int) $other['ContactID']]);
            $app->table('contacts')->where('ContactID', $contactId)->update(['WordPressID' => $wpId]);
            $this->audit($actorId, 'contact.set_wordpress_id', 'contact', (string) $contactId, [
                'wp_user_id' => $wpId,
                'previous'   => (int) ($contact['WordPressID'] ?? 0) > 0 ? (int) $contact['WordPressID'] : null,
            ]);
            return $this->respond(['ok' => true]);
        }

        if ($action === 'set_user_wp_id') {
            $userId = (int) ($body['user_id'] ?? 0);
            $control = db_connect('control');
            $user = $userId > 0
                ? $control->table('users')->select('UserID, wp_user_id')->where('UserID', $userId)->get()->getRowArray()
                : null;
            if (!$user) return $this->jsonError(404, 'user_not_found');
            // Admins sign in locally (password + 2FA); never give one a WordPress sign-in.
            if ((new UserModuleModel())->userHasModule($userId, 'admin')) {
                return $this->jsonError(409, 'admin_must_use_local_auth');
            }
            $other = $control->table('users')->select('UserID, UserName')->where('wp_user_id', $wpId)
                ->where('UserID !=', $userId)->limit(1)->get()->getRowArray();
            if ($other) {
                return $this->jsonError(409, 'wp_id_in_use', [
                    'user_id' => (int) $other['UserID'], 'username' => (string) $other['UserName'],
                ]);
            }
            $control->table('users')->where('UserID', $userId)->update(['wp_user_id' => $wpId]);
            $this->audit($actorId, 'user.set_wp_user_id', 'user', (string) $userId, [
                'wp_user_id' => $wpId,
                'previous'   => (int) ($user['wp_user_id'] ?? 0) > 0 ? (int) $user['wp_user_id'] : null,
            ]);
            return $this->respond(['ok' => true]);
        }

        if ($action === 'move_user_wp_id') {
            $fromId = (int) ($body['from_user_id'] ?? 0);
            $userId = (int) ($body['user_id'] ?? 0);
            if ($fromId <= 0 || $userId <= 0 || $fromId === $userId) return $this->jsonError(422, 'invalid_move');
            $control = db_connect('control');
            $from = $control->table('users')->select('UserID, wp_user_id')->where('UserID', $fromId)->get()->getRowArray();
            $target = $control->table('users')->select('UserID, wp_user_id')->where('UserID', $userId)->get()->getRowArray();
            if (!$from || !$target) return $this->jsonError(404, 'user_not_found');
            if ((int) ($from['wp_user_id'] ?? 0) !== $wpId) return $this->jsonError(409, 'wp_id_changed');
            if ((int) ($target['wp_user_id'] ?? 0) > 0) return $this->jsonError(409, 'target_already_connected');
            if ((new UserModuleModel())->userHasModule($userId, 'admin')) {
                return $this->jsonError(409, 'admin_must_use_local_auth');
            }
            // Clear first: the ID must never sit on two portal accounts at once.
            $control->transStart();
            $control->table('users')->where('UserID', $fromId)->where('wp_user_id', $wpId)->update(['wp_user_id' => null]);
            $control->table('users')->where('UserID', $userId)->update(['wp_user_id' => $wpId]);
            $control->transComplete();
            if ($control->transStatus() === false) return $this->jsonError(500, 'save_failed');
            $this->audit($actorId, 'user.clear_wp_user_id', 'user', (string) $fromId, [
                'wp_user_id' => null, 'previous' => $wpId, 'moved_to_user_id' => $userId,
            ]);
            $this->audit($actorId, 'user.set_wp_user_id', 'user', (string) $userId, [
                'wp_user_id' => $wpId, 'previous' => null, 'moved_from_user_id' => $fromId,
            ]);
            return $this->respond(['ok' => true]);
        }

        // reset_link: the admin passes the link on; it is never stored or logged.
        // WordPress site administrators are refused: an Office admin must not be
        // able to take over the WordPress site. Editors and below are allowed.
        $roles = array_map('strtolower', array_map('strval', (array) ($found['user']['roles'] ?? [])));
        if (in_array('administrator', $roles, true)) return $this->jsonError(409, 'wp_admin_reset_refused');
        $res = $this->wp()->resetLink($wpId);
        $url = $res['body']['reset_url'] ?? null;
        if (!$url) return $this->jsonError(502, 'reset_link_failed');
        $this->audit($actorId, 'wp.reset_link', 'wp_user', (string) $wpId, []);
        return $this->respond(['ok' => true, 'reset_url' => (string) $url]);
    }
}
