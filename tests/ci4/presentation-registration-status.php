<?php
namespace App\Controllers\Api\V1 { class BaseApiController {} }
namespace {
$appRoot = is_dir(__DIR__ . '/../../ci4-bundle/app') ? __DIR__ . '/../../ci4-bundle/app' : __DIR__ . '/../../app';
require $appRoot . '/Controllers/Api/V1/PublicPaidRegistrationController.php';
$controller = (new ReflectionClass(\App\Controllers\Api\V1\PublicPaidRegistrationController::class))->newInstanceWithoutConstructor();
$pending = new ReflectionMethod($controller, 'pendingInvitation');
if (!$pending->invoke($controller, ['RegistrationOrderID' => null, 'RegistrationOrderAttendeeID' => null, 'CompType' => 'prof_no_tutorial'])) {
    throw new \RuntimeException('An unclaimed complimentary guest must remain pending');
}
if ($pending->invoke($controller, ['RegistrationOrderID' => 'order', 'RegistrationOrderAttendeeID' => 'attendee', 'CompType' => 'prof_no_tutorial'])) {
    throw new \RuntimeException('An order-linked guest is not a pending invitation');
}
$source = file_get_contents($appRoot . '/Controllers/Api/V1/PublicPaidRegistrationController.php');
if (!str_contains($source, "'pending_invitation'=>\$pending")) {
    throw new \RuntimeException('The lookup must expose only the pending-invitation flag');
}
echo "Passed 3 presentation registration status checks\n";
}
