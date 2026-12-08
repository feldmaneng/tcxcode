<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
use Config\Database;
class AddRegistrationContactFields extends Migration
{
    public function up()
    {
        $db = Database::connect('registration'); $fields = [];
        foreach (['WorkPhone' => 50, 'WorkAddress1' => 150, 'WorkAddress2' => 150, 'WorkCity' => 100, 'WorkRegion' => 100, 'WorkPostalCode' => 30, 'Country' => 100, 'EmergencyContactName' => 100, 'EmergencyContactPhone' => 50] as $name => $length) {
            if (!$db->fieldExists($name, 'guests')) $fields[$name] = ['type' => 'VARCHAR', 'constraint' => $length, 'null' => true, 'default' => null];
        }
        if ($fields) Database::forge('registration')->addColumn('guests', $fields);
    }
    public function down()
    {
        $db = Database::connect('registration');
        foreach (['WorkPhone','WorkAddress1','WorkAddress2','WorkCity','WorkRegion','WorkPostalCode','Country','EmergencyContactName','EmergencyContactPhone'] as $name) if ($db->fieldExists($name, 'guests')) Database::forge('registration')->dropColumn('guests', $name);
    }
}
