<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\Database;

/**
 * Account sign-in stamps and participant page access. This deliberately lives
 * in the control DB beside users; entity IDs refer to rows in other DB groups,
 * so they have no cross-database foreign keys.
 */
class CreatePortalAccessTracking extends Migration
{
    protected $DBGroup = 'control';

    public function __construct()
    {
        parent::__construct();
        $this->db    = Database::connect($this->DBGroup);
        $this->forge = Database::forge($this->DBGroup);
    }

    public function up()
    {
        if (!$this->db->fieldExists('LastLoginAt', 'users')) {
            $this->forge->addColumn('users', [
                'LastLoginAt' => ['type' => 'DATETIME', 'null' => true, 'default' => null],
            ]);
        }

        $this->forge->addField([
            'id'               => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'          => ['type' => 'INT', 'unsigned' => true],
            'entity_type'      => ['type' => 'VARCHAR', 'constraint' => 32],
            'entity_id'        => ['type' => 'INT', 'unsigned' => true],
            'first_accessed_at'=> ['type' => 'DATETIME'],
            'last_accessed_at' => ['type' => 'DATETIME'],
            'access_count'     => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['user_id', 'entity_type', 'entity_id'], 'uq_portal_access_user_entity');
        $this->forge->addKey(['entity_type', 'entity_id'], false, false, 'ix_portal_access_entity');
        $this->forge->addKey(['user_id', 'last_accessed_at'], false, false, 'ix_portal_access_user_recent');
        $this->forge->createTable('portal_entity_access', true);
    }

    public function down()
    {
        $this->forge->dropTable('portal_entity_access', true);
        if ($this->db->fieldExists('LastLoginAt', 'users')) {
            $this->forge->dropColumn('users', 'LastLoginAt');
        }
    }
}
