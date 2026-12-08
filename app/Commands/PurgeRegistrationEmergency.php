<?php
namespace App\Commands;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use App\Libraries\RegistrationEmergency;
class PurgeRegistrationEmergency extends BaseCommand
{
    protected $group = 'Registration';
    protected $name = 'registration:purge-emergency';
    protected $description = 'Erase emergency contact details for manually or automatically closed events.';
    public function run(array $params) { $count = RegistrationEmergency::purgeClosed(); CLI::write("Emergency contact cleanup completed for {$count} closed events."); }
}
