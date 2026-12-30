<?php
namespace App\Controllers\Api\V1;

use App\Libraries\ContactMergeLinks;
use App\Libraries\WpLookupClient;
use App\Models\ContactModel;

class ContactsController extends BaseApiController
{
    /**
     * Maps API snake_case <-> DB PascalCase. Excludes d2000..d2009 entirely.
     */
    private const FIELD_MAP = [
        'id'                  => 'ContactID',
        'stamp'               => 'Stamp',
        'db_user'             => 'DBuser',
        'email'               => 'Email',
        'given_name'          => 'GivenName',
        'family_name'         => 'FamilyName',
        'nickname'            => 'Nickname',
        'address_as'          => 'AddressAs',
        'active'              => 'Active',
        'native_language'     => 'NativeLanguage',
        'native_name'         => 'NativeName',
        'expo_mailing'        => 'Expo_mailing',
        'tech_mailing'        => 'Tech_mailing',
        'china_mailing'       => 'China_mailing',
        'correspondence_type' => 'CorrespondenceType',
        'email_only'          => 'Email_only',
        'record_type'         => 'Record_type',
        'abbr'                => 'Abbr',
        'title'               => 'Title',
        'company_id'          => 'CompanyID',
        // 'parent_company_id' removed — column no longer exists in contacts table.
        'company'             => 'Company',
        'cn_company'          => 'CN_Company',
        'address1'            => 'Address1',
        'address2'            => 'Address2',
        'city'                => 'City',
        'state'               => 'State',
        'country'             => 'Country',
        'p_code'              => 'PCode',
        'cn_address'          => 'CN_Address',
        'website'             => 'Website',
        'phone'               => 'Phone',
        'fax'                 => 'Fax',
        'mobile'              => 'Mobile',
        'source'              => 'Source',
        'origin'              => 'Origin',
        'solicitation'        => 'Solicitation',
        'linkedin_email'      => 'LinkedInEmail',
        'linkedin_url'        => 'LinkedInURL',
        'linkedin_group'      => 'LinkedInGroup',
        'wordpress_id'        => 'WordPressID',
        'notes'               => 'Notes',
        'added'               => 'Added',
        'eu_country'          => 'EUCountry',
        'tech_info'           => 'TechInfo',
        'exhibit_info'        => 'ExhibitInfo',
        'language'            => 'Language',
        'email_permission'    => 'EmailPermission',
        'postal_permission'   => 'PostalPermission',
        'app_permission'      => 'AppPermission',
        'email_bounce'        => 'EmailBounce',
        'wechat_id'           => 'WeChatID',
    ];

    private const READONLY_API_FIELDS = ['id','stamp','added'];

    /** Whitelisted filter columns (API names) */
    private const FILTERABLE = [
        'active','country','state','city','record_type','language',
        'tech_info','exhibit_info','company_id','email_permission',
        'postal_permission','email_bounce','eu_country',
    ];

    /** Whitelisted sort columns (API names) */
    private const SORTABLE = [
        'id','family_name','given_name','company','country','city',
        'added','stamp','email',
    ];

    private function dbToApi(array $row): array
    {
        $out = [];
        foreach (self::FIELD_MAP as $api => $db) {
            if (array_key_exists($db, $row)) $out[$api] = $row[$db];
        }
        return $out;
    }

    private function apiToDb(array $payload, bool $isUpdate = false): array
    {
        $out = [];
        foreach ($payload as $k => $v) {
            if (in_array($k, self::READONLY_API_FIELDS, true)) continue;
            if (!isset(self::FIELD_MAP[$k])) continue;
            $out[self::FIELD_MAP[$k]] = $v;
        }
        // Email is optional in the CRM: blank is stored as NULL (never '' — that would
        // collide with the unique check) and a contact without email cannot be mailed.
        if (array_key_exists('Email', $out)) {
            $e = trim((string) ($out['Email'] ?? ''));
            $out['Email'] = $e === '' ? null : $e;
            if ($out['Email'] === null) $out['EmailPermission'] = 0;
        }
        return $out;
    }

	/**
	 * Copy the current contact row into contacts_archive.
	 * Returns null on success, or an error detail array on failure — never a Response,
	 * so callers can decide what to do (archiving must not silently abort a delete).
	 */
	private function write_archive ($id = null, $delete = FALSE) {
		$db = \Config\Database::connect();

		// Grab the existing record
		$old_row = (new ContactModel())->find((int) $id);
		if (!$old_row) return ['error' => 'old_row_not_found', 'id' => (int) $id];

		$archive_row = $old_row;

		//Save the ContactID since the ForeignKey relationship will set the ContactID to NULL when the
		//record is deleted from Contacts
		$archive_row['OriginalContactID'] = $old_row['ContactID'];

		// Only keep columns that actually exist in contacts_archive
		try {
			$archiveCols = $db->getFieldNames('contacts_archive');
			if (!empty($archiveCols)) {
				$archive_row = array_intersect_key($archive_row, array_flip($archiveCols));
			}
		} catch (\Throwable $e) {
			return ['error' => 'archive_table_unavailable', 'message' => $e->getMessage()];
		}

		// Modify the notes field to indicate who deleted this record
		if ( $delete && array_key_exists('Notes', $archive_row) ) {
			$archive_row['Notes'] = "DELETED " . date("Y-m-d h:i:sa") . " by API " . (string) $archive_row['Notes'];
		}

		try {
			$ok = $db->table('contacts_archive')->insert($archive_row);
		} catch (\Throwable $e) {
			return ['error' => 'write_archive_failed', 'message' => $e->getMessage()];
		}
		if (!$ok) return ['error' => 'write_archive_failed', 'message' => $db->error()['message'] ?? ''];
		return null;
	}

	/**
	 * Rows in other tables that point at a contact, cleared before a hard delete so
	 * FK constraints cannot turn the delete into an opaque 500.
	 */
	private function releaseContactReferences(int $id): void
	{
		$db = \Config\Database::connect();
		$nullable = [
			['table' => 'contacts_archive',   'column' => 'ContactID'],
			['table' => 'presentation_authors','column' => 'ContactID'],
			['table' => 'authors',            'column' => 'ContactID'],
			['table' => 'attendance',         'column' => 'ContactID'],
			['table' => 'eventguests',        'column' => 'ContactID'],
			['table' => 'users',              'column' => 'ContactID'],
		];
		foreach ($nullable as $ref) {
			try {
				if (!$db->tableExists($ref['table'])) continue;
				if (!in_array($ref['column'], $db->getFieldNames($ref['table']), true)) continue;
				$db->table($ref['table'])->where($ref['column'], $id)->update([$ref['column'] => null]);
			} catch (\Throwable $e) {
				// Non-fatal: NOT NULL columns stay as-is and surface in the delete error below.
			}
		}
	}
	
	/**
	 * Tables that hold a contact's attendance / author history.
	 */
	private const RELATION_TABLES = [
		'attendance'            => ['table' => 'attendance',            'column' => 'ContactID'],
		'authors'               => ['table' => 'authors',               'column' => 'ContactID'],
		'presentation_authors'  => ['table' => 'presentation_authors',  'column' => 'ContactID'],
	];

	private function countRelation(string $table, string $column, int $id): int
	{
		$db = \Config\Database::connect();
		try {
			if (!$db->tableExists($table)) return 0;
			if (!in_array($column, $db->getFieldNames($table), true)) return 0;
			return (int) $db->table($table)->where($column, $id)->countAllResults();
		} catch (\Throwable $e) {
			return 0;
		}
	}

	/** GET /api/v1/contacts/{id}/relations — attendance / author record counts */
	public function relations($id = null)
	{
	    if ($deny = $this->requireModule(['crm', 'guests', 'author-portal'])) return $deny;
		$id = (int) $id;
		if ($id <= 0) return $this->jsonError(422, 'invalid_contact_id');

		$attendance = $this->countRelation('attendance', 'ContactID', $id);
		$authors    = $this->countRelation('authors', 'ContactID', $id)
			+ $this->countRelation('presentation_authors', 'ContactID', $id);

		// Badges, portal accounts and exhibitor links that a merge carries over.
		try { $links = ContactMergeLinks::counts($id); } catch (\Throwable $e) { $links = null; }

		return $this->response->setJSON(['data' => [
			'attendance' => $attendance,
			'authors'    => $authors,
			'total'      => $attendance + $authors,
			'links'      => $links,
		]]);
	}

	/**
	 * Re-point attendance / author rows from the loser contact to the winner.
	 * Returns an error detail array on failure, null on success.
	 */
	private function reassignContactReferences(int $fromId, int $toId): ?array
	{
		$db = \Config\Database::connect();
		foreach (self::RELATION_TABLES as $ref) {
			try {
				if (!$db->tableExists($ref['table'])) continue;
				if (!in_array($ref['column'], $db->getFieldNames($ref['table']), true)) continue;
				$db->table($ref['table'])->where($ref['column'], $fromId)->update([$ref['column'] => $toId]);
			} catch (\Throwable $e) {
				return ['error' => 'reassign_failed', 'table' => $ref['table'], 'message' => $e->getMessage()];
			}
		}
		return null;
	}

	/** GET /api/v1/contacts */
    public function index()
    {
        if ($deny = $this->requireModule(['crm', 'guests', 'author-portal'])) return $deny;
        $req = $this->request;
        $page    = max(1, (int) $req->getGet('page') ?: 1);
        $perPage = (int) ($req->getGet('per_page') ?: 25);
        $perPage = max(1, min(100, $perPage));
        $q       = trim((string) $req->getGet('q'));
        $sort    = (string) ($req->getGet('sort') ?: '-added');

        $builder = (new ContactModel())->builder();

        // Filters (whitelisted)
        foreach (self::FILTERABLE as $apiCol) {
            $val = $req->getGet($apiCol);
            if ($val === null || $val === '') continue;
            $builder->where(self::FIELD_MAP[$apiCol], $val);
        }

        // Free-text search. For multi-word queries like "Victor Hue", require
        // every token to match at least one searchable column while also
        // matching the full combined name. Build the SQL manually here because
        // CI4's nested like/group builder was not reliably matching token pairs.
        if ($q !== '') {
            $db = \Config\Database::connect();
            $tokens = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
            $searchable = [
                'GivenName',
                'FamilyName',
                'Nickname',
                'Company',
                'Email',
                "TRIM(CONCAT_WS(' ', GivenName, FamilyName))",
            ];

            $buildClause = static function (array $fields, string $term) use ($db): string {
                $pattern = $db->escape('%' . $db->escapeLikeString($term) . '%');
                $parts = array_map(
                    static fn (string $field): string => $field . ' LIKE ' . $pattern . " ESCAPE '!'",
                    $fields,
                );
                return '(' . implode(' OR ', $parts) . ')';
            };

            $clauses = [$buildClause($searchable, $q)];
            if (count($tokens) > 1) {
                foreach ($tokens as $tok) {
                    $clauses[] = $buildClause($searchable, $tok);
                }
            }

            $builder->where(implode(' AND ', $clauses), null, false);
        }

        // Sort: comma-separated, prefix - for desc
        foreach (explode(',', $sort) as $s) {
            $s = trim($s);
            if ($s === '') continue;
            $dir = 'ASC';
            if (str_starts_with($s, '-')) { $dir = 'DESC'; $s = substr($s, 1); }
            if (in_array($s, self::SORTABLE, true)) {
                $builder->orderBy(self::FIELD_MAP[$s], $dir);
            }
        }

        $total = (clone $builder)->countAllResults(false);
        $rows  = $builder->limit($perPage, ($page - 1) * $perPage)->get()->getResultArray();

        return $this->response->setJSON([
            'data' => array_map(fn($r) => $this->dbToApi($r), $rows),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ]);
    }

    /** GET /api/v1/contacts/{id} */
    public function show($id = null)
    {
        if ($deny = $this->requireModule(['crm', 'guests', 'author-portal'])) return $deny;
        $row = (new ContactModel())->find((int) $id);
        if (!$row) return $this->jsonError(404, 'not_found');
        return $this->response->setJSON(['data' => $this->dbToApi($row)]);
    }

    /** POST /api/v1/contacts */
    public function create()
    {
        if ($deny = $this->requireModule(['crm'])) return $deny;
        $payload = $this->request->getJSON(true) ?? [];
        $rules = $this->validationRules(false);
        if (!$this->validateData($payload, $rules)) {
            return $this->jsonError(422, 'validation_failed', $this->validator->getErrors());
        }
        $dbRow = $this->apiToDb($payload);
        if (!array_key_exists('Active', $dbRow)) $dbRow['Active'] = 1;
        $model = new ContactModel();
        $id = $model->insert($dbRow, true);
        if (!$id) return $this->jsonError(500, 'insert_failed', $model->errors());
        $created = $model->find((int) $id);
        return $this->response->setStatusCode(201)->setJSON(['data' => $this->dbToApi($created)]);
    }

    /** PUT /api/v1/contacts/{id} */
    public function update($id = null)
    {
        if ($deny = $this->requireModule(['crm'])) return $deny;
        $model = new ContactModel();
        $existing = $model->find((int) $id);
        if (!$existing) return $this->jsonError(404, 'not_found');

        $payload = $this->request->getJSON(true) ?? [];
        $rules = $this->validationRules(true, (int) $id);
        if (!$this->validateData($payload, $rules)) {
            return $this->jsonError(422, 'validation_failed', $this->validator->getErrors());
        }
        $dbRow = $this->apiToDb($payload, true);
        if (empty($dbRow)) return $this->jsonError(400, 'no_updatable_fields');

		// Archive old copy
		$ok = $this->write_archive ($id);
			
		$ok = $model->update((int) $id, $dbRow);
        if (!$ok) return $this->jsonError(500, 'update_failed', $model->errors());
        return $this->response->setJSON(['data' => $this->dbToApi($model->find((int) $id))]);
    }

    /** POST /api/v1/contacts/merge — atomically update winner and delete loser. */
    public function merge()
    {
        if ($deny = $this->requireModule(['crm'])) return $deny;
        $payload  = $this->request->getJSON(true) ?? [];
        $winnerId = (int) ($payload['winner_id'] ?? 0);
        $loserId  = (int) ($payload['loser_id'] ?? 0);
        $patch    = is_array($payload['patch'] ?? null) ? $payload['patch'] : [];
        $reassign = !empty($payload['reassign_related']);

        if ($winnerId <= 0 || $loserId <= 0 || $winnerId === $loserId) {
            return $this->jsonError(422, 'invalid_merge_contacts');
        }

        $model  = new ContactModel();
        $winner = $model->find($winnerId);
        $loser  = $model->find($loserId);
        if (!$winner || !$loser) return $this->jsonError(404, 'not_found');

        // Only one portal account can stay linked to the kept contact. Refuse
        // before changing anything unless the admin agreed to unlink the other.
        $unlinkAccount = !empty($payload['unlink_conflicting_account']);
        try { $conflict = ContactMergeLinks::accountConflict($loserId, $winnerId); }
        catch (\Throwable $e) { return $this->jsonError(500, 'link_check_failed', ['message' => $e->getMessage()]); }
        if ($conflict && !$unlinkAccount) return $this->jsonError(409, 'portal_account_conflict', $conflict);

        $db = db_connect();
        $db->transBegin();

        $mergedEmail = strtolower(trim((string) ($patch['email'] ?? '')));
        $loserEmail  = strtolower(trim((string) ($loser['Email'] ?? '')));
        if ($mergedEmail !== '' && $mergedEmail === $loserEmail) {
            $placeholder = sprintf('merged-%d-%s@testconx.org', $loserId, bin2hex(random_bytes(6)));
            if (!$db->table('contacts')->where('ContactID', $loserId)->update(['Email' => $placeholder])) {
                $db->transRollback();
                return $this->jsonError(500, 'email_release_failed');
            }
        }

        $rules = $this->validationRules(true, $winnerId);
        if (!$this->validateData($patch, $rules)) {
            $errors = $this->validator->getErrors();
            $db->transRollback();
            return $this->jsonError(422, 'validation_failed', $errors);
        }

        $dbRow = $this->apiToDb($patch, true);
        if (empty($dbRow)) {
            $db->transRollback();
            return $this->jsonError(400, 'no_updatable_fields');
        }

        $archiveErr = $this->write_archive($winnerId);
        if ($archiveErr) { $db->transRollback(); return $this->jsonError(500, 'archive_failed', $archiveErr); }
        $archiveErr = $this->write_archive($loserId, true);
        if ($archiveErr) { $db->transRollback(); return $this->jsonError(500, 'archive_failed', $archiveErr); }

        try {
            if (!$model->update($winnerId, $dbRow)) {
                $errors = $model->errors();
                $db->transRollback();
                return $this->jsonError(500, 'merge_failed', $errors);
            }
            if ($reassign) {
                $reassignErr = $this->reassignContactReferences($loserId, $winnerId);
                if ($reassignErr) {
                    $db->transRollback();
                    return $this->jsonError(500, 'reassign_failed', $reassignErr);
                }
            }
            // Badges, portal accounts and exhibitor links always follow the kept
            // contact: a link to a deleted contact is never wanted.
            ContactMergeLinks::begin();
            $links = ContactMergeLinks::reassign($loserId, $winnerId, $unlinkAccount);
            $this->releaseContactReferences($loserId);
            if (!$model->delete($loserId)) {
                $errors = $model->errors();
                $db->transRollback();
                ContactMergeLinks::finish(false);
                return $this->jsonError(500, 'merge_failed', $errors);
            }
        } catch (\Throwable $e) {
            $db->transRollback();
            ContactMergeLinks::finish(false);
            return $this->jsonError(500, 'merge_failed', ['message' => $e->getMessage()]);
        }

        $db->transCommit();
        ContactMergeLinks::finish(true);
        log_message('info', sprintf('[contacts] merged #%d into #%d; links moved: %s; accounts unlinked: %s',
            $loserId, $winnerId, json_encode($links['moved']), json_encode($links['unlinked_accounts'])));
        return $this->response->setJSON([
            'data' => $this->dbToApi($model->find($winnerId)),
            'deleted_id' => $loserId,
            'links' => $links,
        ]);
    }

    /** DELETE /api/v1/contacts/{id} — hard delete */
    public function delete($id = null)
    {
        if ($deny = $this->requireModule(['crm'])) return $deny;
        $model = new ContactModel();
        $row = $model->find((int) $id);
        if (!$row) return $this->jsonError(404, 'not_found');

        // Archive old copy — failure here must be reported, not swallowed.
        $archiveErr = $this->write_archive($id, TRUE);
        if ($archiveErr) return $this->jsonError(500, 'archive_failed', $archiveErr);

        // Clear FK references so the hard delete cannot fail with an opaque constraint error.
        $this->releaseContactReferences((int) $id);

        try {
            $ok = $model->delete((int) $id);
        } catch (\Throwable $e) {
            return $this->jsonError(500, 'delete_failed', ['message' => $e->getMessage()]);
        }
        if (!$ok) {
            $db = \Config\Database::connect();
            return $this->jsonError(500, 'delete_failed', [
                'model'    => $model->errors(),
                'database' => $db->error(),
            ]);
        }

        return $this->response->setStatusCode(200)->setJSON(['data' => ['id' => (int) $id, 'active' => 0, 'soft_deleted' => true]]);
    }

    /**
     * Validation rules. Email is optional (blank => NULL); UPDATE only validates submitted fields.
     */
    private function validationRules(bool $isUpdate, ?int $idForUnique = null): array
    {
        $emailUnique = 'is_unique[contacts.Email,ContactID,' . ($idForUnique ?? '{id}') . ']';
        $base = [
            'email'             => 'permit_empty|valid_email|max_length[100]|' . $emailUnique,
            'given_name'        => 'permit_empty|string|max_length[50]',
            'family_name'       => 'permit_empty|string|max_length[50]',
            'nickname'          => 'permit_empty|string|max_length[50]',
            'address_as'        => 'permit_empty|string|max_length[50]',
            'active'            => 'permit_empty|in_list[0,1]',
            'native_language'   => 'permit_empty|in_list[Chinese,Japanese,Korean,Other]',
            'native_name'       => 'permit_empty|string|max_length[8]',
            'correspondence_type' => 'permit_empty|in_list[Both,Postal,Email]',
            'email_only'        => 'permit_empty|in_list[0,1]',
            'record_type'       => 'permit_empty|string|max_length[50]',
            'abbr'              => 'permit_empty|string|max_length[50]',
            'title'             => 'permit_empty|string|max_length[50]',
            'company_id'        => 'permit_empty|is_natural',
            // parent_company_id removed — no longer in DB.
            'company'           => 'permit_empty|string|max_length[100]',
            'cn_company'        => 'permit_empty|string|max_length[50]',
            'address1'          => 'permit_empty|string|max_length[255]',
            'address2'          => 'permit_empty|string|max_length[50]',
            'city'              => 'permit_empty|string|max_length[50]',
            'state'             => 'permit_empty|string|max_length[20]',
            'country'           => 'permit_empty|string|max_length[50]',
            'p_code'            => 'permit_empty|string|max_length[20]',
            'cn_address'        => 'permit_empty|string|max_length[255]',
            'website'           => 'permit_empty|valid_url_strict|max_length[200]',
            'phone'             => 'permit_empty|string|max_length[30]',
            'fax'               => 'permit_empty|string|max_length[30]',
            'mobile'            => 'permit_empty|string|max_length[30]',
            'source'            => 'permit_empty|string|max_length[50]',
            'origin'            => 'permit_empty|string|max_length[100]',
            'solicitation'      => 'permit_empty|in_list[0,1]',
            'linkedin_email'    => 'permit_empty|valid_email|max_length[50]',
            'linkedin_url'      => 'permit_empty|valid_url_strict|max_length[200]',
            'linkedin_group'    => 'permit_empty|in_list[0,1]',
            'wordpress_id'      => 'permit_empty|is_natural',
            'notes'             => 'permit_empty|string',
            'eu_country'        => 'permit_empty|in_list[0,1]',
            'tech_info'         => 'permit_empty|in_list[worldwide,North America,China,Asia,Europe,none]',
            'exhibit_info'      => 'permit_empty|in_list[worldwide,North America,China,Asia,Europe,none]',
            'language'          => 'permit_empty|in_list[English,Chinese,Korean]',
            'email_permission'  => 'permit_empty|in_list[0,1]',
            'postal_permission' => 'permit_empty|in_list[0,1]',
            'app_permission'    => 'permit_empty|in_list[0,1]',
            'email_bounce'      => 'permit_empty|in_list[0,1]',
            'wechat_id'         => 'permit_empty|string|max_length[20]',
        ];
        return $base;
    }

    /**
     * GET /api/v1/contacts/wp-lookup?email=...&username=...&wp_user_id=...&q=...&limit=...
     * Open to any authenticated CRM user (the contacts group already requires apiAuth).
     * Always returns 200 with whatever was found — never leaks WP errors.
     */
    public function wpLookup()
    {
        if ($deny = $this->requireModule(['crm', 'guests', 'author-portal'])) return $deny;
        $email    = trim((string) $this->request->getGet('email'));
        $username = trim((string) $this->request->getGet('username'));
        $q        = trim((string) $this->request->getGet('q'));
        $wpUserId = (int) $this->request->getGet('wp_user_id');
        $limit    = max(1, min(25, (int) ($this->request->getGet('limit') ?: 10)));

        $client = new WpLookupClient();
        if (!$client->isConfigured()) {
            return $this->response->setJSON([
                'wp_user'    => null,
                'candidates' => [],
                'status'     => 'unconfigured',
            ]);
        }

        $wpUser = null;
        $status = 'not_found';
        if ($wpUserId > 0) {
            $u = $client->lookupById($wpUserId);
            if ($u) { $wpUser = $this->shapeWpUser($u); $status = 'found'; }
        } elseif ($email !== '') {
            if (method_exists($client, 'lookupByEmailWithStatus')) {
                $r = $client->lookupByEmailWithStatus($email);
                $status = $r['status'];
                if ($r['user']) $wpUser = $this->shapeWpUser($r['user']);
            } else {
                $u = $client->lookupByEmail($email);
                if ($u) { $wpUser = $this->shapeWpUser($u); $status = 'found'; }
            }
        } elseif ($username !== '') {
            $u = $client->lookupByUsername($username);
            if ($u) { $wpUser = $this->shapeWpUser($u); $status = 'found'; }
        }

        $candidates = [];
        if ($q !== '') {
            foreach ($client->search($q, $limit) as $u) {
                $candidates[] = $this->shapeWpUser($u);
            }
        }

        return $this->response->setJSON([
            'wp_user'    => $wpUser,
            'candidates' => $candidates,
            'status'     => $status,
        ]);
    }

    /**
     * GET /api/v1/contacts/wp-duplicates?wp_user_id=N&exclude_id=M
     * Returns other contacts pointing at the same WordPressID, so the UI can
     * surface a soft warning when a WP account is already linked elsewhere.
     */
    public function wpDuplicates()
    {
        if ($deny = $this->requireModule(['crm', 'guests', 'author-portal'])) return $deny;
        $wpUserId  = (int) $this->request->getGet('wp_user_id');
        $excludeId = (int) $this->request->getGet('exclude_id');
        if ($wpUserId <= 0) {
            return $this->response->setJSON(['duplicates' => []]);
        }
        $model = new ContactModel();
        $q = $model->select('ContactID, GivenName, FamilyName, Email, Company')
            ->where('WordPressID', $wpUserId);
        if ($excludeId > 0) $q = $q->where('ContactID !=', $excludeId);
        $rows = $q->orderBy('ContactID', 'DESC')->limit(10)->find();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'          => (int) $r['ContactID'],
                'given_name'  => (string) ($r['GivenName'] ?? ''),
                'family_name' => (string) ($r['FamilyName'] ?? ''),
                'email'       => (string) ($r['Email'] ?? ''),
                'company'     => (string) ($r['Company'] ?? ''),
            ];
        }
        return $this->response->setJSON(['duplicates' => $out]);
    }

    private function shapeWpUser(array $u): array
    {
        return [
            'wp_user_id'   => (int) ($u['wp_user_id'] ?? 0),
            'user_login'   => (string) ($u['user_login'] ?? $u['username'] ?? ''),
            'user_email'   => (string) ($u['user_email'] ?? $u['email'] ?? ''),
            'display_name' => (string) ($u['display_name'] ?? ''),
            'first_name'   => (string) ($u['first_name'] ?? ''),
            'last_name'    => (string) ($u['last_name'] ?? ''),
            'roles'        => array_values((array) ($u['roles'] ?? [])),
        ];
    }
}
