<?php

declare(strict_types=1);

require dirname(__DIR__) . '/php/ExpireMemberPasswordsSupport.php';

function assert_true(bool $value, string $message): void
{
    if (!$value) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/**
 * @param list<int> $hashMemberIds
 * @param list<int> $excludedMemberIds
 * @return array{clear: int, keep: int}
 */
function hash_plan(array $hashMemberIds, array $excludedMemberIds): array
{
    $clear = 0;
    $keep = 0;
    foreach ($hashMemberIds as $memberId) {
        if (ExpireMemberPasswordsSupport::rememberHashShouldClear($memberId, $excludedMemberIds)) {
            $clear++;
        } else {
            $keep++;
        }
    }

    return ['clear' => $clear, 'keep' => $keep];
}

// Shotoverjet: 14 hashes for current members and 1 orphan. Nothing is excluded.
$memberHashIds = range(1, 14);
$orphanId = 99999;
$plan = hash_plan(array_merge($memberHashIds, [$orphanId]), []);
assert_true($plan['clear'] === 15, 'the orphan is cleared with the member hashes');
assert_true($plan['keep'] === 0, 'no hashes kept without an exclusion');
assert_true(
    ExpireMemberPasswordsSupport::rememberHashShouldClear(0, [0]),
    'member id 0 is always an orphan'
);

$excludedPlan = hash_plan([5, 5, 0, $orphanId], [5]);
assert_true($excludedPlan['clear'] === 2, 'orphan hashes cleared beside an exclusion');
assert_true($excludedPlan['keep'] === 2, 'excluded member hashes kept');
assert_true(
    ExpireMemberPasswordsSupport::expectedRememberCleared(15, 0) === 15,
    'expected clear is every row when none are kept'
);

// The live run cleared only the 14 member rows and left the orphan, so verification failed.
$observed = ExpireMemberPasswordsSupport::verificationFailures(
    19,
    0,
    19,
    0,
    0,
    15,
    0,
    14,
    1,
    0,
    0,
    true,
    false
);
assert_true(
    ExpireMemberPasswordsSupport::formatVerificationFailures($observed) === 'remember_hashes_cleared:14,remember_hashes_remaining:1',
    'observed 15/14 gap names the remaining hash'
);

// After orphans are deleted, the same member counts pass. Zero session files do not fail.
$fixed = ExpireMemberPasswordsSupport::verificationFailures(
    19,
    0,
    19,
    0,
    0,
    15,
    0,
    15,
    0,
    0,
    0,
    true,
    false
);
assert_true($fixed === [], 'clearing the orphan passes with no session files');

// A second live run on an already-expired site, with no hashes and no sess_* files, passes.
$again = ExpireMemberPasswordsSupport::verificationFailures(
    19,
    0,
    19,
    0,
    0,
    0,
    0,
    0,
    0,
    0,
    0,
    true,
    false
);
assert_true($again === [], 'already-expired site is idempotent');

$kept = ExpireMemberPasswordsSupport::verificationFailures(
    10,
    1,
    9,
    0,
    0,
    4,
    2,
    2,
    2,
    2,
    0,
    true,
    false
);
assert_true($kept === [], 'excluded hashes that remain are an exact match');

$droppedExcluded = ExpireMemberPasswordsSupport::verificationFailures(
    10,
    1,
    9,
    0,
    0,
    4,
    2,
    3,
    1,
    1,
    0,
    true,
    false
);
assert_true(
    in_array('remember_hashes_excluded_removed:1', $droppedExcluded, true),
    'deleting an excluded hash is its own failure'
);
assert_true(
    in_array('remember_hashes_excluded_kept:1', $droppedExcluded, true),
    'kept-after count is compared with the pre-delete keep count'
);

$sessions = ExpireMemberPasswordsSupport::verificationFailures(
    19,
    0,
    19,
    0,
    0,
    0,
    0,
    0,
    0,
    0,
    0,
    false,
    false
);
assert_true($sessions === ['sessions_unsupported:1'], 'unsupported sessions still fail closed');

fwrite(STDOUT, "All remember-hash verification tests passed.\n");
