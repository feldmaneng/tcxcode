<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\Database;

/**
 * Registration model per event (Attendee Paid / Exhibitor Hosted / None) and
 * complimentary registration allowances:
 *   events (default DB): RegistrationModel + default complimentary counts
 *   companyguestlists (registration DB): per-type limits and public tokens
 *   guests (registration DB): CompType
 */
class AddRegistrationModel extends Migration
{
    public function up()
    {
        $def = Database::connect('default');
        $defForge = Database::forge('default');
        $add = [];
        if (!$def->fieldExists('RegistrationModel', 'events')) {
            $add['RegistrationModel'] = ['type' => 'VARCHAR', 'constraint' => 20, 'null' => false, 'default' => 'exhibitor_hosted'];
        }
        foreach (['CompFullExpoDefault', 'CompProfTutorialDefault', 'CompProfNoTutorialDefault', 'CompExpoOnlyDefault', 'CompStaffDefault'] as $c) {
            if (!$def->fieldExists($c, 'events')) $add[$c] = ['type' => 'INT', 'constraint' => 11, 'null' => true, 'default' => null];
        }
        if ($add) $defForge->addColumn('events', $add);

        $reg = Database::connect('registration');
        $regForge = Database::forge('registration');
        $add = [];
        foreach (['ProfTutorialCount', 'ProfNoTutorialCount', 'ExpoOnlyCount'] as $c) {
            if (!$reg->fieldExists($c, 'companyguestlists')) $add[$c] = ['type' => 'INT', 'constraint' => 11, 'null' => true, 'default' => null];
        }
        $newTokens = [];
        foreach (['ProfTutorialToken', 'ProfNoTutorialToken', 'ExpoOnlyToken'] as $c) {
            if (!$reg->fieldExists($c, 'companyguestlists')) {
                $add[$c] = ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true, 'default' => null];
                $newTokens[] = $c;
            }
        }
        if ($add) $regForge->addColumn('companyguestlists', $add);
        foreach ($newTokens as $c) {
            try { $reg->query("ALTER TABLE companyguestlists ADD UNIQUE KEY uq_cgl_{$c} ({$c})"); } catch (\Throwable $e) {
                log_message('warning', "companyguestlists {$c} unique key skipped: " . $e->getMessage());
            }
        }

        if (!$reg->fieldExists('CompType', 'guests')) {
            $regForge->addColumn('guests', ['CompType' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true, 'default' => null]]);
            try { $reg->query('ALTER TABLE guests ADD KEY idx_guests_comptype (InvitedByCompanyID, CompType)'); } catch (\Throwable $e) {}
        }
    }

    public function down()
    {
        $def = Database::connect('default');
        foreach (['RegistrationModel', 'CompFullExpoDefault', 'CompProfTutorialDefault', 'CompProfNoTutorialDefault', 'CompExpoOnlyDefault', 'CompStaffDefault'] as $c) {
            if ($def->fieldExists($c, 'events')) Database::forge('default')->dropColumn('events', $c);
        }
        $reg = Database::connect('registration');
        foreach (['ProfTutorialCount', 'ProfNoTutorialCount', 'ExpoOnlyCount', 'ProfTutorialToken', 'ProfNoTutorialToken', 'ExpoOnlyToken'] as $c) {
            if ($reg->fieldExists($c, 'companyguestlists')) Database::forge('registration')->dropColumn('companyguestlists', $c);
        }
        if ($reg->fieldExists('CompType', 'guests')) Database::forge('registration')->dropColumn('guests', 'CompType');
    }
}
