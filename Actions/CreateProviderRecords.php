<?php

namespace App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Actions;

use App\Actions\Domain\CreateDNSRecord;
use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Models\DNSRecord;
use App\Models\Domain;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dkim;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\Dmarc;
use App\Vito\Plugins\Redelschaap\VitodeploySendmailPlugin\Support\MailState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creates the DKIM and (missing) DMARC records through a DNS provider connected
 * in Vito. SPF is never changed automatically: there may only be one SPF record
 * and merging it safely needs a human.
 */
class CreateProviderRecords extends MailAction
{
    public function name(): string
    {
        return 'Create DNS records via provider';
    }

    public function active(): bool
    {
        return parent::active() && $this->zones(MailState::for($this->server)) !== [];
    }

    public function form(): ?DynamicForm
    {
        $zones = $this->zones(MailState::for($this->server));
        $options = array_keys($zones);
        $labels = array_map(fn (string $domain) => "$domain (".$zones[$domain]->dnsProvider->name.')', $options);

        return DynamicForm::make([
            DynamicField::make('provider_info')
                ->alert()
                ->description('Creates the DKIM record(s) and, when the zone has none yet, a DMARC record with p=none through the DNS provider connected in Vito'
                    .($labels === [] ? '' : ' ('.implode(', ', $labels).')')
                    .'. Records that already exist are not changed.'),
            DynamicField::make('provider_spf')
                ->alert()
                ->options(['type' => 'warning'])
                ->description('SPF is never changed automatically, because a domain may only have one SPF record. Add this server to your SPF record by hand, see "Check DNS records".'),
            DynamicField::make('domain')
                ->select()
                ->label('Domain')
                ->options($options)
                ->default($options[0] ?? null),
            DynamicField::make('dkim')
                ->checkbox()
                ->label('Create DKIM record(s)')
                ->default(true),
            DynamicField::make('dmarc')
                ->checkbox()
                ->label('Create a DMARC record (p=none) if there is none')
                ->default(true),
        ]);
    }

    public function handle(Request $request): void
    {
        $state = $this->state();
        $zones = $this->zones($state);

        Validator::make($request->all(), [
            'domain' => ['required', 'string', Rule::in(array_keys($zones))],
            'dkim' => ['nullable', 'boolean'],
            'dmarc' => ['nullable', 'boolean'],
        ])->validate();

        $domain = (string) $request->input('domain');
        $zone = $zones[$domain];

        try {
            $zone->syncDnsRecords();
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['domain' => 'Could not read the records from the DNS provider: '.$e->getMessage()]);
        }
        $zone->refresh();

        $wanted = [];
        if ($request->boolean('dkim')) {
            foreach ($state->keys($domain) as $key) {
                if ($key['status'] !== MailState::KEY_RETIRED && ! empty($key['record'])) {
                    $wanted[] = ['name' => Dkim::recordName($key['selector'], $domain), 'content' => (string) $key['record'], 'match' => 'dkim'];
                }
            }
        }
        if ($request->boolean('dmarc')) {
            $wanted[] = ['name' => Dmarc::recordName($domain), 'content' => Dmarc::proposal($domain), 'match' => 'dmarc'];
        }

        $created = [];
        $skipped = [];
        foreach ($wanted as $record) {
            $relative = self::relativeName($record['name'], $zone->domain);

            if ($this->exists($zone, $record['name'], $relative, $record['match'])) {
                $skipped[] = $record['name'];

                continue;
            }

            app(CreateDNSRecord::class)->create($zone, [
                'type' => 'TXT',
                'name' => $relative,
                'content' => $record['content'],
                'ttl' => 3600,
            ]);
            $created[] = $record['name'];
        }

        $message = $created === []
            ? 'No records created.'
            : 'Created: '.implode(', ', $created).'.';
        if ($skipped !== []) {
            $message .= ' Already present, left unchanged: '.implode(', ', $skipped).'.';
        }

        $request->session()->flash('success', $message.' Run "Check DNS records" in a few minutes to verify.');
    }

    /**
     * Mail domains of this server that live in a zone managed by a DNS provider in
     * this project, mapped to the most specific matching zone.
     *
     * @return array<string, Domain>
     */
    private function zones(?MailState $state): array
    {
        if ($state === null || $state->domains() === []) {
            return [];
        }

        /** @var array<int, Domain> $zones */
        $zones = Domain::query()
            ->where('project_id', $this->server->project_id)
            ->whereHas('dnsProvider')
            ->with('dnsProvider')
            ->get()
            ->all();

        $result = [];
        foreach (array_keys($state->domains()) as $domain) {
            $best = null;
            foreach ($zones as $zone) {
                $zoneName = strtolower(rtrim($zone->domain, '.'));
                if (($domain === $zoneName || str_ends_with($domain, '.'.$zoneName))
                    && ($best === null || strlen($zoneName) > strlen($best->domain))) {
                    $best = $zone;
                }
            }
            if ($best !== null) {
                $result[$domain] = $best;
            }
        }

        return $result;
    }

    private function exists(Domain $zone, string $fqdn, string $relative, string $kind): bool
    {
        return $zone->records()
            ->where('type', 'TXT')
            ->get()
            ->contains(function (DNSRecord $record) use ($fqdn, $relative, $kind, $zone): bool {
                $name = strtolower(rtrim($record->name, '.'));
                $sameName = $name === $fqdn || $name === $relative || $name.'.'.strtolower($zone->domain) === $fqdn;

                if (! $sameName) {
                    return false;
                }

                $value = trim($record->content, '"');

                return $kind === 'dmarc' ? Dmarc::records([$value]) !== [] : Dkim::isDkimRecord(str_replace('" "', '', $value));
            });
    }

    private static function relativeName(string $fqdn, string $zone): string
    {
        $zone = strtolower(rtrim($zone, '.'));

        return $fqdn === $zone ? '@' : substr($fqdn, 0, -strlen('.'.$zone));
    }
}
