<?php
namespace CodeIgniter { class Model {} }
namespace App\Controllers\Api\V1 { class BaseApiController {} }
namespace {
    require __DIR__.'/../../ci4-bundle/app/Models/EventGuestModel.php';
    require __DIR__.'/../../ci4-bundle/app/Controllers/Api/V1/EventGuestsController.php';

    $checks = 0;
    function check($condition, $message) { global $checks; if (!$condition) throw new RuntimeException($message); $checks++; }

    $controller = new App\Controllers\Api\V1\EventGuestsController();
    $method = new ReflectionMethod($controller, 'validateRequired');
    $invitation = [
        'Email' => 'invitee@example.com',
        'GivenName' => 'Invited',
        'FamilyName' => 'Attendee',
        'Company' => 'Example Exhibitor',
        'Title' => '',
        'Mobile' => '',
    ];

    $paid = $method->invoke($controller, $invitation, true);
    check($paid === [], 'Attendee Paid Quick Assign must not require job title or mobile phone');

    $hosted = $method->invoke($controller, $invitation, false);
    check(($hosted['title'] ?? null) === 'Job title is required', 'Exhibitor Hosted must still require job title');
    check(($hosted['mobile'] ?? null) === 'Mobile phone is required', 'Exhibitor Hosted must still require mobile phone');

    $incompleteProfile = array_merge($invitation, ['Title' => null, 'Mobile' => null, 'Nickname' => 'Dave']);
    $paidEdit = $method->invoke($controller, $incompleteProfile, true);
    check($paidEdit === [], 'Attendee Paid profile corrections must work before registration completion');

    $missingName = array_merge($invitation, ['GivenName' => '', 'FamilyName' => '', 'NativeName' => '']);
    $paidMissingName = $method->invoke($controller, $missingName, true);
    check(($paidMissingName['name'] ?? null) === 'Native name, or both given and family name, is required', 'Quick Assign must still require a name');

    echo "Passed {$checks} event-guest validation checks\n";
}
