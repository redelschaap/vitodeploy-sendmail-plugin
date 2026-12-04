<?php

use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\EnvEditor;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\SiteMail;

test('replaces existing keys in place and keeps everything else', function () {
    $env = implode("\n", [
        'APP_NAME="My App"',
        'APP_KEY=base64:abc=',
        '',
        '# Mail',
        'MAIL_MAILER=smtp',
        'MAIL_HOST=mailpit',
        'MAIL_FROM_ADDRESS="hello@old.test"',
        'MAIL_FROM_NAME="${APP_NAME}"',
    ]);

    expect(EnvEditor::apply($env, SiteMail::laravelEnvValues('hello@example.com')))->toBe(implode("\n", [
        'APP_NAME="My App"',
        'APP_KEY=base64:abc=',
        '',
        '# Mail',
        'MAIL_MAILER=sendmail',
        'MAIL_HOST=mailpit',
        'MAIL_FROM_ADDRESS=hello@example.com',
        'MAIL_FROM_NAME="${APP_NAME}"',
        '',
        'MAIL_SENDMAIL_PATH="/usr/sbin/sendmail -bs -i"',
    ]));
});

test('appends missing keys after a blank line', function () {
    expect(EnvEditor::apply("APP_ENV=production\n", ['MAIL_MAILER' => 'sendmail']))
        ->toBe("APP_ENV=production\n\nMAIL_MAILER=sendmail")
        ->and(EnvEditor::apply('APP_ENV=production', ['MAIL_MAILER' => 'sendmail']))
        ->toBe("APP_ENV=production\n\nMAIL_MAILER=sendmail");
});

test('removes duplicate keys and handles export prefixes', function () {
    expect(EnvEditor::apply("export MAIL_MAILER=smtp\nMAIL_MAILER=log", ['MAIL_MAILER' => 'sendmail']))
        ->toBe('MAIL_MAILER=sendmail');
});

test('only touches optional keys that already exist', function () {
    expect(EnvEditor::apply('MAIL_DRIVER=smtp', [], ['MAIL_DRIVER' => 'sendmail']))->toBe('MAIL_DRIVER=sendmail')
        ->and(EnvEditor::apply('APP_ENV=local', [], ['MAIL_DRIVER' => 'sendmail']))->toBe('APP_ENV=local');
});

test('does not match keys that only share a prefix or are commented out', function () {
    expect(EnvEditor::apply("MAIL_MAILER_X=1\n# MAIL_MAILER=smtp", ['MAIL_MAILER' => 'sendmail']))
        ->toBe("MAIL_MAILER_X=1\n# MAIL_MAILER=smtp\n\nMAIL_MAILER=sendmail");
});

test('quotes values that need it', function () {
    expect(EnvEditor::apply('', ['A' => 'plain', 'B' => 'with space', 'C' => 'a"b$c']))
        ->toBe("A=plain\nB=\"with space\"\nC=\"a\\\"b\\\$c\"");
});
