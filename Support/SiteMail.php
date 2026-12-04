<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

use App\Models\Site;

/**
 * Mail settings of a site: the sender address (stored in the site's type_data)
 * and the instructions for the kind of app the site runs.
 */
final class SiteMail
{
    public const TYPE_DATA_KEY = 'sendmail_from';

    public const SENDMAIL_PATH = '/usr/sbin/sendmail -bs -i';

    /**
     * Site types that cannot send mail themselves.
     */
    public const EXCLUDED_SITE_TYPES = ['load-balancer', 'phpmyadmin'];

    public static function storedSender(Site $site): ?string
    {
        $from = data_get($site->type_data, self::TYPE_DATA_KEY);

        return is_string($from) && Rules::isEmail($from) ? $from : null;
    }

    public static function storeSender(Site $site, string $from): void
    {
        $typeData = $site->type_data ?? [];
        data_set($typeData, self::TYPE_DATA_KEY, $from);
        $site->type_data = $typeData;
        $site->save();
    }

    /**
     * The sender address of the site: the stored one, or hello@ the domain of
     * the site (or the closest parent domain that has an active DKIM key).
     */
    public static function sender(Site $site, ?MailState $state): string
    {
        return self::storedSender($site) ?? 'hello@'.self::defaultDomain($site, $state);
    }

    public static function senderDomain(Site $site, ?MailState $state): string
    {
        return Rules::domainOf(self::sender($site, $state));
    }

    public static function defaultDomain(Site $site, ?MailState $state): string
    {
        $domain = Rules::normalizeDomain((string) preg_replace('/^www\./i', '', (string) $site->domain));
        $signing = $state?->signingDomains() ?? [];

        // app.example.com usually sends as example.com: prefer a parent domain that already signs.
        $candidate = $domain;
        while (substr_count($candidate, '.') >= 1) {
            if (in_array($candidate, $signing, true)) {
                return $candidate;
            }
            $candidate = substr($candidate, (int) strpos($candidate, '.') + 1);
        }

        return $domain;
    }

    /**
     * How to send mail through sendmail from the app of this site.
     *
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    public static function instructions(Site $site, string $from): array
    {
        return match ($site->type) {
            'laravel' => [
                [
                    'title' => '.env',
                    'description' => 'MAIL_SENDMAIL_PATH uses -bs (SMTP over stdin) and -i, which is what Laravel\'s sendmail transport expects.',
                    'code' => implode("\n", self::laravelEnvLines($from)),
                ],
                [
                    'title' => 'Apply the change',
                    'description' => 'Laravel reads .env only when the config is not cached. Refresh the cache after changing .env, for example in the deployment script.',
                    'code' => 'php artisan config:cache',
                ],
            ],
            'wordpress' => [
                [
                    'title' => 'Sender address',
                    'description' => "WordPress sends with PHP's mail(), which uses /usr/sbin/sendmail by default. By default the sender is wordpress@<site domain>; set it to $from, for example in a small (mu-)plugin. Setting the envelope sender too makes SPF check your domain instead of the server name.",
                    'code' => "add_filter('wp_mail_from', fn () => '$from');\nadd_action('phpmailer_init', function (\$mailer) {\n    \$mailer->Sender = \$mailer->From;\n});",
                ],
            ],
            'php', 'php-blank' => [
                [
                    'title' => "PHP's mail()",
                    'description' => "mail() uses sendmail_path from php.ini, which is /usr/sbin/sendmail -t -i by default. Set the From header to $from and pass the envelope sender with -f, so SPF checks your domain instead of the server name.",
                    'code' => "mail(\$to, \$subject, \$message, ['From' => '$from'], '-f$from');",
                ],
            ],
            'node', 'nodejs', 'bun' => [
                [
                    'title' => 'Nodemailer',
                    'description' => "Use the sendmail transport and send from $from.",
                    'code' => "const transporter = nodemailer.createTransport({\n  sendmail: true,\n  newline: 'unix',\n  path: '/usr/sbin/sendmail',\n});\n\nawait transporter.sendMail({ from: '$from', to, subject, text });",
                ],
            ],
            default => [
                [
                    'title' => 'sendmail',
                    'description' => "Hand mail to /usr/sbin/sendmail and use $from as the From address and envelope sender.",
                    'code' => "/usr/sbin/sendmail -t -i -f $from",
                ],
            ],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function laravelEnvLines(string $from): array
    {
        return [
            'MAIL_MAILER=sendmail',
            'MAIL_SENDMAIL_PATH="'.self::SENDMAIL_PATH.'"',
            'MAIL_FROM_ADDRESS="'.$from.'"',
        ];
    }

    /**
     * The values written to .env by "Set up mail".
     *
     * @return array<string, string>
     */
    public static function laravelEnvValues(string $from): array
    {
        return [
            'MAIL_MAILER' => 'sendmail',
            'MAIL_SENDMAIL_PATH' => self::SENDMAIL_PATH,
            'MAIL_FROM_ADDRESS' => $from,
        ];
    }
}
