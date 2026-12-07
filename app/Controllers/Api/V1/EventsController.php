<?php
namespace App\Controllers\Api\V1;

use App\Libraries\ApiAuthContext;
use App\Models\EventModel;
use App\Models\UserModuleModel;

/**
 * Events CRUD — used by the Admin module and (read-only) by the Author Portal.
 * All writes require the `admin` module on the acting user.
 */
class EventsController extends BaseApiController
{
    private const FIELD_MAP = [
        'id'                    => 'EventID',
        'year'                  => 'Year',
        'name'                  => 'Name',
        'full_name'             => 'FullName',
        'start_date'            => 'StartDate',
        'end_date'              => 'EndDate',
        'city'                  => 'City',
        'facility'              => 'Facility',
        'facility_address'      => 'FacilityAddress',
        'event_chair1_id'       => 'EventChair1ID',
        'event_chair2_id'       => 'EventChair2ID',
        'event_manager_id'      => 'EventManagerID',
        'general_chair_user_id' => 'GeneralChairID',
        'graphic_designer_id'   => 'GraphicDesignerID',
        'is_closed'             => 'IsClosed',
        'closed_at'             => 'ClosedAt',
        'guest_list_enabled'    => 'GuestListEnabled',
        'golf_enabled'          => 'GolfEnabled',
        'exhibitor_portal_open' => 'ExhibitorPortalOpen',
        'guest_form_chinese'    => 'GuestFormChinese',
        'guest_form_korean'     => 'GuestFormKorean',
        'logo_id'               => 'LogoID',
        'registration_model'    => 'RegistrationModel',
        'comp_full_expo_default'      => 'CompFullExpoDefault',
        'comp_prof_tutorial_default'  => 'CompProfTutorialDefault',
        'comp_prof_no_tutorial_default' => 'CompProfNoTutorialDefault',
        'comp_expo_only_default'      => 'CompExpoOnlyDefault',
        'comp_staff_default'          => 'CompStaffDefault',
    ];

    private const COMP_DEFAULT_FIELDS = ['comp_full_expo_default', 'comp_prof_tutorial_default', 'comp_prof_no_tutorial_default', 'comp_expo_only_default', 'comp_staff_default'];

    private const READONLY_API_FIELDS = ['id'];
    private const FILTERABLE = ['year', 'event_manager_id', 'event_chair1_id', 'event_chair2_id', 'general_chair_user_id', 'graphic_designer_id', 'logo_id'];
    private const SORTABLE   = ['id', 'year', 'name', 'start_date'];

    private function dbToApi(array $row): array
    {
        $out = [];
        foreach (self::FIELD_MAP as $api => $db) {
            if (array_key_exists($db, $row)) {
                $out[$api] = $row[$db];
            }
        }
        // Normalize IsClosed (TINYINT comes back as string from MySQL) to int|null
        if (array_key_exists('is_closed', $out)) {
            $v = $out['is_closed'];
            $out['is_closed'] = ($v === null || $v === '') ? null : (int) $v;
        }
        foreach (['guest_list_enabled', 'golf_enabled', 'exhibitor_portal_open'] as $k) {
            if (array_key_exists($k, $out)) {
                $v = $out[$k];
                $out[$k] = ($v === null || $v === '') ? 0 : (int) $v;
            }
        }
        // Golf only exists while the guest list is enabled.
        if (($out['guest_list_enabled'] ?? 0) !== 1) {
            if (array_key_exists('golf_enabled', $out)) $out['golf_enabled'] = 0;
        }
        foreach (['guest_form_chinese', 'guest_form_korean'] as $k) {
            if (array_key_exists($k, $out)) {
                $v = $out[$k];
                $out[$k] = ($v === null || $v === '') ? 0 : (int) $v;
            }
        }
        if (array_key_exists('logo_id', $out)) {
            $out['logo_id'] = ($out['logo_id'] === null || $out['logo_id'] === '') ? null : (int) $out['logo_id'];
        }
        $out['registration_model'] = \App\Libraries\CompAllowance::model($row);
        foreach (self::COMP_DEFAULT_FIELDS as $k) {
            if (array_key_exists($k, $out)) $out[$k] = ($out[$k] === null || $out[$k] === '') ? null : (int) $out[$k];
        }
        // Resolve logo URL for the selected or default logo.
        $out['logo_url'] = $this->resolveLogoUrl($out['logo_id'] ?? null);
        // Coerce numeric id fields to int for strict-equality checks on the client
        foreach (['id', 'year', 'event_chair1_id', 'event_chair2_id', 'event_manager_id', 'general_chair_user_id', 'logo_id'] as $k) {
            if (array_key_exists($k, $out) && $out[$k] !== null) {
                $out[$k] = (int) $out[$k];
            }
        }
        return $out;
    }

    private function resolveLogoUrl(?int $logoId): ?string
    {
        if ($logoId && $logoId > 0) {
            $logo = (new \App\Models\LogoModel())->find($logoId);
            if ($logo && !empty($logo['Url'])) {
                return $logo['Url'];
            }
        }
        $default = (new \App\Models\LogoModel())
            ->where('IsDefault', 1)
            ->where('IsActive', 1)
            ->first();
        return $default['Url'] ?? null;
    }


    private function apiToDb(array $payload): array
    {
        $out = [];
        foreach ($payload as $k => $v) {
            if (in_array($k, self::READONLY_API_FIELDS, true)) continue;
            if (!isset(self::FIELD_MAP[$k])) continue;
            if ($k === 'registration_model') {
                if (!in_array($v, \App\Libraries\CompAllowance::MODELS, true)) continue;
            } elseif (in_array($k, self::COMP_DEFAULT_FIELDS, true)) {
                $v = ($v === null || $v === '') ? null : max(0, min(1000, (int) $v));
            }
            $out[self::FIELD_MAP[$k]] = $v;
        }
        return $this->filterEventColumns($out);
    }

    /** Drops new columns until the migration has run, so saves keep working. */
    private function filterEventColumns(array $row): array
    {
        try {
            $cols = db_connect()->getFieldNames('events');
        } catch (\Throwable $e) {
            return $row;
        }
        return array_intersect_key($row, array_flip($cols));
    }

    /**
     * GolfEnabled may only be 1 while GuestListEnabled is 1. Turning the guest
     * list off in the same request (or having it off already) clears golf.
     */
    private function enforceGolfDependency(array $row, array $existing): array
    {
        $guestList = array_key_exists('GuestListEnabled', $row)
            ? (int) $row['GuestListEnabled']
            : (int) ($existing['GuestListEnabled'] ?? 0);
        if ($guestList !== 1) {
            $row['GolfEnabled'] = 0;
        } elseif (array_key_exists('GolfEnabled', $row)) {
            $row['GolfEnabled'] = ((int) $row['GolfEnabled']) === 1 ? 1 : 0;
        }
        return $row;
    }

    private function requireAdmin(): bool
    {
        $actorId = ApiAuthContext::actingUserId();
        if (!$actorId) {
            $this->response->setStatusCode(401)->setJSON(['error' => 'acting_user_required']);
            return false;
        }
        if (!(new UserModuleModel())->userHasModule($actorId, 'admin')) {
            $this->response->setStatusCode(403)->setJSON(['error' => 'admin_required']);
            return false;
        }
        return true;
    }

    public function index()
    {
        $req     = $this->request;
        $page    = max(1, (int) $req->getGet('page') ?: 1);
        $perPage = max(1, min(100, (int) ($req->getGet('per_page') ?: 50)));
        $q       = trim((string) $req->getGet('q'));
        $sort    = (string) ($req->getGet('sort') ?: '-year');

        $builder = (new EventModel())->builder();

        foreach (self::FILTERABLE as $apiCol) {
            $val = $req->getGet($apiCol);
            if ($val === null || $val === '') continue;
            $builder->where(self::FIELD_MAP[$apiCol], $val);
        }
        if ($q !== '') {
            $builder->groupStart()
                ->like('Name', $q)
                ->orLike('FullName', $q)
                ->orLike('City', $q)
                ->groupEnd();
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
            'data'  => array_map(fn($r) => $this->dbToApi($r), $rows),
            'page'  => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function show(int $id)
    {
        $row = (new EventModel())->find($id);
        if (!$row) return $this->jsonError(404, 'not_found');
        return $this->response->setJSON(['data' => $this->dbToApi($row)]);
    }

    public function create()
    {
        if (!$this->requireAdmin()) return $this->response;
        $payload = (array) $this->request->getJSON(true);
        $row     = $this->apiToDb($payload);
        if (empty($row['Year']) || empty($row['Name'])) {
            return $this->jsonError(422, 'validation_failed', ['required' => ['year', 'name']]);
        }
        $row = $this->enforceGolfDependency($row, []);
        $model = new EventModel();
        $id    = $model->insert($row, true);
        if (!$id) return $this->jsonError(422, 'insert_failed', $model->errors());
        return $this->response->setStatusCode(201)->setJSON(['data' => $this->dbToApi($model->find($id))]);
    }

    public function update(int $id)
    {
        if (!$this->requireAdmin()) return $this->response;
        $model    = new EventModel();
        $existing = $model->find($id);
        if (!$existing) return $this->jsonError(404, 'not_found');
        $payload = (array) $this->request->getJSON(true);
        $row     = $this->apiToDb($payload);

        // Stamp ClosedAt when transitioning into the closed state.
        if (array_key_exists('IsClosed', $row)) {
            $newClosed = $row['IsClosed'];
            $wasClosed = (int) ($existing['IsClosed'] ?? 0) === 1;
            $nowClosed = (int) $newClosed === 1;
            if ($nowClosed && !$wasClosed && !array_key_exists('ClosedAt', $row)) {
                $row['ClosedAt'] = date('Y-m-d H:i:s');
            }
            if (!$nowClosed && $wasClosed) {
                $row['ClosedAt'] = null;
            }
            // Normalize NULL (auto), 0 (forced open), 1 (forced closed).
            if ($newClosed === '' || $newClosed === 'auto') $row['IsClosed'] = null;
        }

        $row = $this->enforceGolfDependency($row, $existing);
        if (!$model->update($id, $row)) return $this->jsonError(422, 'update_failed', $model->errors());
        return $this->response->setJSON(['data' => $this->dbToApi($model->find($id))]);
    }

    public function delete(int $id)
    {
        if (!$this->requireAdmin()) return $this->response;
        $model = new EventModel();
        if (!$model->find($id)) return $this->jsonError(404, 'not_found');
        $model->delete($id);
        return $this->response->setStatusCode(204);
    }
}
