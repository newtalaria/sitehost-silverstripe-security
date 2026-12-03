<?php

declare(strict_types=1);

require dirname(__DIR__) . '/php/ExpireMemberPasswordsSupport.php';
require dirname(__DIR__) . '/php/ExpireMemberSessionSupport.php';

function assert_true(bool $value, string $message): void
{
    if (!$value) {
        fwrite(STDERR, "FAIL: ${message}\n");
        exit(1);
    }
}

$emails = ExpireMemberPasswordsSupport::parseExcludeEmails("  admin@example.com , ops@test.com\n");
assert_true(count($emails) === 2, 'parse two emails');
assert_true($emails[0] === 'admin@example.com', 'first email normalized');

assert_true(
    ExpireMemberPasswordsSupport::isExcluded('Ops@Test.COM', $emails),
    'case insensitive exclude'
);
assert_true(
    !ExpireMemberPasswordsSupport::isExcluded('other@example.com', $emails),
    'non excluded'
);

assert_true(
    ExpireMemberPasswordsSupport::isExpiredDate('2020-01-01'),
    'past date expired'
);
assert_true(
    !ExpireMemberPasswordsSupport::isExpiredDate(date('Y-m-d', strtotime('+2 days'))),
    'future date not expired'
);

assert_true(
    ExpireMemberPasswordsSupport::pickFrameworkVersion(['c4.13.0', '5.2.0']) === 'c4.13.0',
    'pick framework version'
);

assert_true(
    ExpireMemberSessionSupport::parseSessionSavePath('2;700;/var/lib/php/sessions') === '/var/lib/php/sessions',
    'parse session save path'
);
assert_true(
    ExpireMemberSessionSupport::fileHandlerSupported('files', null),
    'native files supported'
);
assert_true(
    !ExpireMemberSessionSupport::fileHandlerSupported('redis', null),
    'redis unsupported'
);
assert_true(
    !ExpireMemberSessionSupport::fileHandlerSupported('user', 'SilverStripe\\Session\\RedisSessionHandler'),
    'custom redis class unsupported'
);

fwrite(STDOUT, "All expire-support tests passed.\n");