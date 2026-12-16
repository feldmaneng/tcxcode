<?php
// Source-level checks for the late author-discount adjustment path.
$appRoot = is_dir(__DIR__ . '/../../ci4-bundle/app') ? __DIR__ . '/../../ci4-bundle/app' : __DIR__ . '/../../app';
$source = file_get_contents($appRoot . '/Controllers/Api/V1/PublicPaidRegistrationController.php');
$checks = 0;
$assert = function ($condition, $message) use (&$checks) { if (!$condition) throw new RuntimeException($message); $checks++; };

$assert(str_contains($source, "\$staffAdjustment=!empty(\$body['staff_adjustment']) && \$this->publicationStaff(\$eventId);"), 'Closed-event author lookup must require the flag and pricing staff');
$assert(str_contains($source, '$e=$this->event($eventId,!$staffAdjustment)'), 'Lookup must stay closed for everyone except a staff adjustment');
$assert(substr_count($source, '$this->event($eventId,!$staffAdjustment)') === 1, 'Only lookup may bypass the open-registration check');
$assert(str_contains($source, "!\$selfService && !\$managerDeadline && empty(\$after['swap']) && empty(\$after['cancelled']) && (\$after['comp_reason']??null)==='author' && (int)(\$after['presentation_id']??0)>0"), 'Only a staff author-discount adjustment may record a claimed presentation');
$assert(str_contains($source, "\$claim=['ClaimedPresentationID'=>(int)\$after['presentation_id'],'ComplimentaryReason'=>'author','UpdatedBy'=>\$actor];"), 'The claim must change only the claimed presentation and its reason');
$claimAt = strpos($source, "\$claim=['ClaimedPresentationID'");
$staffAt = strpos($source, "return \$this->jsonError(403,'pricing_staff_required')");
$scopeAt = strpos($source, "return \$this->jsonError(403,'registration_scope_mismatch')", $staffAt);
$assert($staffAt !== false && $scopeAt !== false && $claimAt > $scopeAt, 'The claim must follow the staff and event-scope checks');
echo "Passed $checks author-discount adjustment checks\n";
