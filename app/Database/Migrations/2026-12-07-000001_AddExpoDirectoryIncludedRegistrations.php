<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\Database;

/**
 * Included complimentary registrations per exhibitor (Attendee Paid events):
 * Professional with Tutorial, Professional without Tutorial and EXPO Only.
 * Exhibitor Staff already uses StaffQuantity.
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
        foreach (['ProfTutorialQuantity', 'ProfNoTutorialQuantity', 'ExpoOnlyQuantity'] as $col) {
            if (!$this->db->fieldExists($col, 'expodirectory')) {
                $add[$col] = ['type' => 'INT', 'constraint' => 11, 'null' => true, 'default' => null];
            }
        }
        if ($add) $this->forge->addColumn('expodirectory', $add);
    }

    public function down()
    {
        foreach (['ProfTutorialQuantity', 'ProfNoTutorialQuantity', 'ExpoOnlyQuantity'] as $col) {
            if ($this->db->fieldExists($col, 'expodirectory')) $this->forge->dropColumn('expodirectory', $col);
        }
    }
}
