<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dns;

/**
 * The answer to one DNS query, as performed on the server with `dig +short`.
 */
final readonly class DnsAnswer
{
    /**
     * @param  array<int, string>  $records  normalized records (TXT joined, names without trailing dot)
     */
    public function __construct(
        public array $records = [],
        public bool $failed = false,
        public string $error = '',
    ) {}

    public static function failed(string $error): self
    {
        return new self([], true, $error);
    }

    public function isEmpty(): bool
    {
        return ! $this->failed && $this->records === [];
    }
}
