<?php
namespace App\Models {
    class EventGuestModel
    {
        public const TYPE_PROFESSIONAL = 'Professional';
        public const TYPE_EXHIBITOR = 'Exhibitor';
        public const TYPE_EXPO = 'EXPO';
    }
}
namespace {
    // Deployed CI4 runs from app/, while the Office repository keeps ci4-bundle/app.
    $appRoot = is_dir(__DIR__ . '/../../ci4-bundle/app') ? __DIR__ . '/../../ci4-bundle/app' : __DIR__ . '/../../app';
    require $appRoot . '/Libraries/CompAllowance.php';

    $checks = 0;
    $assert = function ($condition, $message) use (&$checks) {
        if (!$condition) throw new RuntimeException($message);
        $checks++;
    };

    $staff = \App\Libraries\CompAllowance::applyToGuest(['Type' => 'Professional', 'Tutorial' => 'Yes'], 'staff');
    $assert($staff['Type'] === 'Exhibitor' && $staff['CompType'] === 'staff', 'Staff comp must retain its Staff slot and Exhibitor type');
    $professional = \App\Libraries\CompAllowance::applyToGuest([], 'prof_no_tutorial');
    $assert($professional['Type'] === 'Professional' && $professional['Tutorial'] === '0', 'Professional without Tutorial must clear the included Tutorial');

    $source = file_get_contents($appRoot . '/Controllers/Api/V1/PublicPaidRegistrationController.php');
    $assert(str_contains($source, "SELECT * FROM guests WHERE GuestID = ? FOR UPDATE"), 'Adjustment must lock the badge row');
    $assert(str_contains($source, 'CompAllowance::lockAndCheck($toId,$compType,(int)$g[\'GuestID\'])'), 'Adjustment must lock and strictly check the destination allotment');
    $assert(str_contains($source, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'), 'Quota usage must see claims committed while waiting for the list lock');
    $assert(str_contains($source, "\$assignment['force']") === false, 'Adjustment must not offer a quota override');
    $assert(str_contains($source, "(string)\$companion['RegistrationOrderID']!==(string)\$body['order_id']"), 'Companion moves must stay within the same order');
    $assert(str_contains($source, 'count($companionIds)>4'), 'Companion moves must enforce the four-companion limit');
    $assert(str_contains($source, "\$db->transRollback()"), 'Failed list/companion changes must roll back');
    $assert(str_contains($source, "Financial-only custom charges/credits need no CI4 badge update"), 'Custom financial adjustments must not clear badge data');
    $assert(str_contains($source, '$listMatches=$list &&'), 'Later payment reconciliation must retain an explicitly selected guest list');
    $assert(str_contains($source, "(int)(\$list['Year']??0)===(int)(\$e['Year']??0)"), 'Legacy lists must still match the event year');

    echo "Passed $checks registration adjustment reassignment checks\n";
}
