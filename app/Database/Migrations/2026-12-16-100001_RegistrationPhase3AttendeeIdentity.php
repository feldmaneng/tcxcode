<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
use Config\Database;
/** Review before deployment; durable saga identity, no cross-database FK. */
class RegistrationPhase3AttendeeIdentity extends Migration
{
    public function up()
    {
        $db = Database::connect('registration');
        if (!$db->fieldExists('RegistrationOrderAttendeeID', 'guests')) {
            Database::forge('registration')->addColumn('guests', ['RegistrationOrderAttendeeID'=>['type'=>'CHAR','constraint'=>36,'null'=>true]]);
        }
        if (!array_key_exists('uq_guests_reg_attendee', $db->getIndexData('guests'))) {
            $db->query('ALTER TABLE guests ADD UNIQUE INDEX uq_guests_reg_attendee (RegistrationOrderAttendeeID)');
        }
        $field = $db->query("SHOW COLUMNS FROM guests LIKE 'Type'")->getRowArray();
        $type = (string) ($field['Type'] ?? '');
        if (str_starts_with(strtolower($type), 'enum(')) {
            $values = substr($type, 5, -1);
            foreach (['Student','Companion'] as $extra) if (!str_contains($values, "'$extra'")) $values .= ",'$extra'";
            $null = ($field['Null'] ?? 'YES') === 'YES' ? 'NULL' : 'NOT NULL';
            $default = $field['Default'] === null ? '' : ' DEFAULT ' . $db->escape($field['Default']);
            $db->query("ALTER TABLE guests MODIFY Type ENUM($values) $null $default");
        }
    }
    public function down() { /* Keep durable paid-registration identity/history. */ }
}
