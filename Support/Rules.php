<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

use Illuminate\Support\Str;

/**
 * Input validation for everything that ends up in a shell script or a DNS name.
 *
 * The patterns are intentionally strict: only lowercase ASCII (IDNs must be
 * entered in punycode), no trailing dots, no wildcards.
 */
final class Rules
{
    /** One DNS label: 1-63 chars, letters/digits/hyphens, no leading/trailing hyphen. */
    private const LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    /** Top level label: letters only, or a punycode TLD. */
    private const TLD = '(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})';

    public const DOMAIN_REGEX = '/^(?=.{4,253}$)(?:'.self::LABEL.'\.)+'.self::TLD.'$/';

    public const SELECTOR_REGEX = '/^'.self::LABEL.'$/';

    public static function normalizeDomain(?string $value): string
    {
        return rtrim(strtolower(trim((string) $value)), '.');
    }

    public static function isDomain(?string $value): bool
    {
        return is_string($value) && preg_match(self::DOMAIN_REGEX, $value) === 1;
    }

    /** A hostname must be fully qualified, so the same rules as a domain apply. */
    public static function isHostname(?string $value): bool
    {
        return self::isDomain($value);
    }

    public static function isSelector(?string $value): bool
    {
        return is_string($value) && preg_match(self::SELECTOR_REGEX, $value) === 1;
    }

    /**
     * An email address that is safe to pass to sendmail and to put in a header:
     * RFC-ish local part without quotes or whitespace, and a valid domain.
     */
    public static function isEmail(?string $value): bool
    {
        if (! is_string($value) || strlen($value) > 254) {
            return false;
        }

        if (preg_match('/^([a-zA-Z0-9.!#$%&*+\/=?^_`{|}~-]{1,64})@(.+)$/', $value, $m) !== 1) {
            return false;
        }

        if (str_starts_with($m[1], '.') || str_ends_with($m[1], '.') || str_contains($m[1], '..')) {
            return false;
        }

        return self::isDomain(strtolower($m[2]));
    }

    public static function domainOf(string $email): string
    {
        return strtolower(Str::afterLast($email, '@'));
    }

    /**
     * Laravel validation rule arrays, for use with Validator::make().
     *
     * @return array<int, mixed>
     */
    public static function domain(): array
    {
        return ['required', 'string', 'max:253', 'regex:'.self::DOMAIN_REGEX];
    }

    /**
     * @return array<int, mixed>
     */
    public static function selector(): array
    {
        return ['required', 'string', 'max:63', 'regex:'.self::SELECTOR_REGEX];
    }

    /**
     * @return array<int, mixed>
     */
    public static function hostname(): array
    {
        return ['required', 'string', 'max:253', 'regex:'.self::DOMAIN_REGEX];
    }

    /**
     * @return array<int, mixed>
     */
    public static function email(): array
    {
        return [
            'required',
            'string',
            'max:254',
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (! self::isEmail(is_string($value) ? $value : null)) {
                    $fail('The :attribute must be a valid email address.');
                }
            },
        ];
    }

    /**
     * Default selector for a server: "vito-<server name slug>", limited to a valid DNS label.
     */
    public static function defaultSelector(string $serverName): string
    {
        $slug = Str::of($serverName)->lower()->ascii()->replaceMatches('/[^a-z0-9]+/', '-')->trim('-')->toString();
        $selector = $slug === '' ? 'vito' : 'vito-'.$slug;

        return rtrim(substr($selector, 0, 50), '-');
    }
}
