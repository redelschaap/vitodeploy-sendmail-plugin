<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support;

/**
 * Line-based .env editing: only the given keys change, everything else
 * (comments, blank lines, order, other values) stays exactly as it was.
 */
final class EnvEditor
{
    /**
     * @param  array<string, string>  $values  set these keys (added when missing)
     * @param  array<string, string>  $onlyIfPresent  set these keys only when they already exist
     */
    public static function apply(string $content, array $values, array $onlyIfPresent = []): string
    {
        $lines = $content === '' ? [] : (preg_split('/\r\n|\n|\r/', $content) ?: []);
        $all = $values + $onlyIfPresent;
        $done = [];

        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z0-9_.]+)\s*=/', $line, $m) !== 1 || ! array_key_exists($m[1], $all)) {
                continue;
            }

            $key = $m[1];

            // A key that appears twice: keep the first occurrence only, as dotenv would be ambiguous otherwise.
            if (isset($done[$key])) {
                unset($lines[$i]);

                continue;
            }

            $lines[$i] = $key.'='.self::quote($all[$key]);
            $done[$key] = true;
        }

        $missing = array_diff_key($values, $done);

        if ($missing !== []) {
            if ($lines !== [] && trim((string) end($lines)) !== '') {
                $lines[] = '';
            }
            foreach ($missing as $key => $value) {
                $lines[] = $key.'='.self::quote($value);
            }
        }

        return implode("\n", $lines);
    }

    private static function quote(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_.@\/:+-]*$/', $value) === 1) {
            return $value;
        }

        return '"'.addcslashes($value, '"\\$').'"';
    }
}
