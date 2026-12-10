<?php
namespace App\Controllers\Api\V1 {
    class BaseApiController {}
}
namespace {
    require __DIR__ . '/../../ci4-bundle/app/Controllers/Api/V1/PublicPaidRegistrationController.php';
    $controller = (new ReflectionClass(\App\Controllers\Api\V1\PublicPaidRegistrationController::class))->newInstanceWithoutConstructor();
    $pendingMethod = new ReflectionMethod($controller, 'pendingInvitation');
    $verifiedMethod = new ReflectionMethod($controller, 'verifiedInvitation');
    $pending = fn($guest) => $pendingMethod->invoke($controller, $guest);
    $verified = fn($guest, $body) => $verifiedMethod->invoke($controller, $guest, $body);
    $invite = ['GuestID' => 8360, 'CompType' => 'prof_no_tutorial', 'RegistrationOrderID' => null, 'RegistrationOrderAttendeeID' => null];
    $proof = ['invitation_verified' => true, 'invitation_guest_id' => 8360, 'invitation_comp_type' => 'prof_no_tutorial'];
    $checks = 0;
    $assert = function ($condition, $message) use (&$checks) {
        if (!$condition) throw new RuntimeException($message);
        $checks++;
    };

    $assert($pending($invite), 'Quick Assign placeholder must remain open for completion');
    $assert(!$pending(null), 'No guest is not a pending invitation');
    $assert(!$pending(array_merge($invite, ['RegistrationOrderID' => 'd88952e7-878a-4574-aae1-d155514962f1'])), 'Completed order must block another registration');
    $assert(!$pending(array_merge($invite, ['RegistrationOrderAttendeeID' => 'd88952e7-878a-4574-aae1-d155514962f1'])), 'Linked attendee must block another registration');
    $assert(!$pending(['GuestID' => 1, 'CompType' => null]), 'Non-complimentary guest is not a Quick Assign invitation');
    $assert($verified($invite, $proof), 'Trusted server proof unlocks the matching invitation');
    $assert(!$verified($invite, ['invitation_verified' => false] + $proof), 'Unsigned lookup cannot unlock CRM fields');
    $assert(!$verified($invite, ['invitation_guest_id' => 8361] + $proof), 'Guest ID substitution must fail');
    $assert(!$verified($invite, ['invitation_comp_type' => 'prof_tutorial'] + $proof), 'Pass type substitution must fail');
    $completed = $invite;
    $completed['RegistrationOrderID'] = 'd88952e7-878a-4574-aae1-d155514962f1';
    $assert(!$verified($completed, $proof), 'A signed invitation cannot reopen a completed registration');

    echo "Passed $checks registration invitation checks\n";
}
