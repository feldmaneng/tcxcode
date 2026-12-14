<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\Database;

/** Staff-only exhibitor payment status: paid / invoiced / overdue (NULL = not set). */
class AddExpoDirectoryPaymentStatus extends Migration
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
        if (!$this->db->fieldExists('PaymentStatus', 'expodirectory')) {
            $this->forge->addColumn('expodirectory', [
                'PaymentStatus' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true, 'default' => null],
            ]);
        }
    }

    public function down()
    {
        if ($this->db->fieldExists('PaymentStatus', 'expodirectory')) $this->forge->dropColumn('expodirectory', 'PaymentStatus');
    }
}
