<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

/**
 * DKIM key and record helpers.
 */
final class Dkim
{
    public static function recordName(string $selector, string $domain): string
    {
        return $selector.'._domainkey.'.$domain;
    }

    /**
     * Extract the TXT value from the `<selector>.txt` file written by opendkim-genkey:
     *
     *   sel._domainkey IN TXT ( "v=DKIM1; h=sha256; k=rsa; "
     *        "p=MIIBIjAN..." "...AQAB" )  ; ----- DKIM key sel for example.com
     */
    public static function parseKeyFile(string $contents): ?string
    {
        // Ignore the trailing zone file comment, it is not part of the record.
        $withoutComments = preg_replace('/\)\s*;.*$/s', ')', $contents) ?? $contents;

        if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $withoutComments, $matches) === 0) {
            return null;
        }

        $value = trim(implode('', $matches[1]));

        return self::publicKey($value) === null ? null : $value;
    }

    /**
     * The base64 public key (p= tag) of a DKIM record, without whitespace.
     * Returns null when there is no p= tag; an empty string means the key is revoked.
     */
    public static function publicKey(string $record): ?string
    {
        $tags = Txt::tags($record);

        if (! array_key_exists('p', $tags)) {
            return null;
        }

        return preg_replace('/\s+/', '', $tags['p']) ?? '';
    }

    public static function isDkimRecord(string $record): bool
    {
        $tags = Txt::tags($record);

        // v= is optional, but if present it must be DKIM1 and come first.
        if (array_key_exists('v', $tags) && strtoupper($tags['v']) !== 'DKIM1') {
            return false;
        }

        return array_key_exists('p', $tags);
    }
}
