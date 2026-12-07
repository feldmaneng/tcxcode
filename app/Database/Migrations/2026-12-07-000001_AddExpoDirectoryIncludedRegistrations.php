<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\Database;

/**
 * Included registrations per exhibitor: Full Conference (Professional) and
 * EXPO invites. Exhibitor Staff already uses StaffQuantity.
 */
class AddExpoDirectoryIncludedRegistrations extends Migration
{
    protected $DBGroup = 'registration';

    public function __construct()
    {
        parent::__construct();
        $this->db    = Database::connect($this->DBGroup);
        $this->forge = Database::forge($this->DBGroup);
    }

    public function up()
    {
        $add = [];
        foreach (['ProfessionalQuantity', 'ExpoInviteQuantity'] as $col) {
            if (!$this->db->fieldExists($col, 'expodirectory')) {
                $add[$col] = ['type' => 'INT', 'constraint' => 11, 'null' => true, 'default' => null];
            }
        }
        if ($add) $this->forge->addColumn('expodirectory', $add);
    }

    public function down()
    {
        foreach (['ProfessionalQuantity', 'ExpoInviteQuantity'] as $col) {
            if ($this->db->fieldExists($col, 'expodirectory')) $this->forge->dropColumn('expodirectory', $col);
        }
    }
}
