<?php
namespace App\Models;

use CodeIgniter\Model;

class CompanyGuestListsModel extends Model
{
    protected $DBGroup          = 'registration';
    protected $table            = 'companyguestlists';
    protected $primaryKey       = 'CompanyID';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps    = false;
    // Deleting a list hides it (DeletedAt) so it can be restored later.
    protected $useSoftDeletes   = true;
    protected $deletedField     = 'DeletedAt';
    protected $dateFormat       = 'datetime';
    protected $allowedFields    = [
        'EventYear', 'Year', 'Name', 'SecretKey', 'Company',
        'InviteCount', 'EmployeeCount', 'BanquetCount', 'GolfCount', 'StaffID',
        'FullConfToken', 'ExhibitorToken', 'CcPrimaryOnRegistration',
        'EventID', 'DeletedAt', 'DeletedBy',
        'RelatedDomains', 'ExcludedDomains', 'Notes',
        'ProfTutorialCount', 'ProfNoTutorialCount', 'ExpoOnlyCount',
        'ProfTutorialToken', 'ProfNoTutorialToken', 'ExpoOnlyToken',
    ];


    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Finds a guest list by either public registration token. */
    public function findByToken(string $token, string $kind): ?array
    {
        $col = match ($kind) {
            'exhibitor'        => 'ExhibitorToken',
            'prof_tutorial'    => 'ProfTutorialToken',
            'prof_no_tutorial' => 'ProfNoTutorialToken',
            'expo_only'        => 'ExpoOnlyToken',
            default            => 'FullConfToken',
        };
        $token = trim($token);
        if ($token === '') return null;
        $row = $this->where($col, $token)->first();
        return $row ?: null;
    }
}
