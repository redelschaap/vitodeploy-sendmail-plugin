# Sendmail (Postfix + DKIM) plugin for VitoDeploy

Send mail from your [VitoDeploy](https://vitodeploy.com) servers without an external mail service.

The plugin installs **Postfix as a send-only MTA** with **OpenDKIM** signing on a server managed by Vito 4.x. Apps on that server can then send mail through `sendmail`, for example Laravel with `MAIL_MAILER=sendmail`. Postfix delivers the mail itself to the receiving mail servers on port 25. There is no relayhost and no external mail service, and the plugin deliberately has no option for one.

What you get:

- **Postfix (send-only)** as a service on the Services page: install, uninstall, status, restart, and editing `main.cf` and `opendkim.conf`.
- **DKIM keys per server and per domain**: each server gets its own selector (`vito-<server name>`) and 2048-bit key. Supports multiple domains, rotation in two steps, and deletion.
- **DNS records** to copy: DKIM (split into 255-character strings when needed), SPF (merged into your existing record), DMARC, reverse DNS (PTR) and the A record for the hostname.
- **DNS check** that runs on the server against `1.1.1.1` and reports OK / warning / error per domain for DKIM, SPF, DMARC, PTR, the hostname and outgoing port 25.
- **Test mail** through `sendmail`, with the matching lines from the mail log.
- **Per site**: choose the sender address, get the DKIM key for its domain, and see the app settings. For Laravel sites the plugin can also update the `.env` file. There are also DNS records, a DNS check and a test mail for the site's sender domain.
- Optional: **create the DKIM and DMARC records via a DNS provider** connected in Vito. SPF is never changed automatically.

> _Screenshot placeholder: Features page with "Mail (Postfix + DKIM)" and its actions (`docs/screenshots/features.png`)_

## Requirements

- VitoDeploy 4.x
- A server running Ubuntu 18.04, 20.04, 22.04, 24.04 or 26.04, or Debian 12 or 13 (the operating systems Vito 4.x supports)
- **Outgoing port 25** must be open. Many cloud providers block it by default (see [Troubleshooting](#port-25-is-blocked)).
- Access to the DNS of your sender domain(s), and to the **reverse DNS (PTR)** setting at your hosting provider

## Installation

1. In Vito, go to **Admin > Plugins**, find **Sendmail (Postfix + DKIM)** under **Community** (or install it from `https://github.com/redelschaap/vitodeploy-sendmail-plugin`), and install and enable it.
2. Open a server, go to **Services > Install service**, choose **Postfix (send-only)** and install it.
   - Vito's install dialog only asks for the service and version, so the hostname (`myhostname`) is taken from `hostname -f` on the server. Change it afterwards under **Features > Mail (Postfix + DKIM) > Configure**.
   - If another MTA is installed (for example `exim4`, which some Debian images include), apt replaces it with Postfix.
3. Go to **Features > Mail (Postfix + DKIM)** on the server for the server-wide settings and keys, and to **Features > Mail** on each site that sends mail.

For local plugin development, place the repository in `app/Vito/Plugins/Redelschaap/VitodeploySendmailPlugin` in your Vito installation and use **Admin > Plugins > Discover**.

> _Screenshot placeholder: Services page with "Postfix (send-only)" installed (`docs/screenshots/services.png`)_

## Usage

Postfix, the DKIM keys and the hostname belong to the **server**: one key per sender domain, shared by every site on the server that sends from that domain. The **site** feature is a shortcut per app: it works with the sender domain of that site and uses the same keys. All actions are active only once Postfix is installed on the server.

### Server: Features > Mail (Postfix + DKIM)

| Action | What it does |
|---|---|
| **Configure** | Set `myhostname` (a fully qualified name such as `mail.example.com`) and whether to send over IPv4 only (default) or IPv4 + IPv6. |
| **Generate DKIM key** | Creates a key for a domain (e.g. `example.com`) with a selector (default `vito-<server name>`) and starts signing mail from that domain. |
| **Check DNS records** | Shows the records to create per domain, ready to copy, and the results of the last DNS check. Submitting runs a new check, which also updates the SPF/DMARC proposals to your current DNS. |
| **Send test mail** | Sends a mail with `sendmail` and shows the delivery status and log lines. |
| **Rotate DKIM key** / **Activate DKIM key** | Replaces a key in two steps (see [DKIM key rotation](#dkim-key-rotation)). |
| **Delete DKIM key** | Deletes a key (or all keys) after confirmation. |
| **Create DNS records via provider** | Only shown when a sender domain is in a zone of a DNS provider connected in Vito. Creates the DKIM record(s) and, if there is none, a DMARC record. |

### Site: Features > Mail

Available for every site type that runs an app (not for load balancers and phpMyAdmin).

| Action | What it does |
|---|---|
| **Set up mail** | Sets the sender address of the site (default `hello@<site domain>`, or a parent domain that already has a key: `app.example.com` → `example.com`). If the domain has no DKIM key yet, it generates one (the box is ticked by default). It shows the settings for the app: `.env` lines for Laravel, `wp_mail_from` for WordPress, `mail()` with `-f` for PHP, and Nodemailer for Node/Bun. |
| **Check DNS records** | The records and DNS check for the site's sender domain, plus hostname, PTR and port 25. The results are merged with those of other domains on the Features page of the server. |
| **Send test mail** | Like the server action, with the site's sender address filled in. |

> _Screenshot placeholder: site Features page with "Mail" and "Set up mail" (`docs/screenshots/site-mail.png`)_

### Laravel

**Set up mail** on a Laravel site offers both options:

- **Copy** the lines from "App settings":

  ```dotenv
  MAIL_MAILER=sendmail
  MAIL_SENDMAIL_PATH="/usr/sbin/sendmail -bs -i"
  MAIL_FROM_ADDRESS="hello@example.com"
  ```

- or tick **Update the .env file of this site**. The plugin then:
  - reads the current `.env`;
  - changes only `MAIL_MAILER`, `MAIL_SENDMAIL_PATH`, `MAIL_FROM_ADDRESS` (and `MAIL_DRIVER` if present);
  - saves the file through Vito's own `.env` editor, so comments, order and other values stay as they are.

  If the `.env` cannot be read (missing or empty), nothing is written. With **Refresh the config cache** ticked, `php artisan config:cache` runs as the site user, but only when the app already caches its config.

The domain of `MAIL_FROM_ADDRESS` must be a domain **with an active DKIM key on this server**. Otherwise the mail is not signed, and DKIM and DMARC fail. If you edit `.env` yourself, refresh the config cache afterwards (`php artisan config:cache`, or `config:clear` if you don't cache it).

## DNS setup

Open **Check DNS records** for the exact values. Per sender domain you need:

1. **DKIM**: a TXT record at `<selector>._domainkey.<domain>` with the public key (`v=DKIM1; h=sha256; k=rsa; p=…`). The value is longer than 255 characters. Most DNS panels split it automatically; for zone files or panels that don't, use the split version (`"…" "…"`) that the plugin shows.
2. **SPF**: the server's IP must be in the SPF record of the domain: `ip4:<server IPv4>` (and `ip6:<server IPv6>` when sending over IPv6).
   - **A domain may have only one SPF record.** If the domain already has one (for example for Google Workspace or Microsoft 365), *edit* it and add the server; don't add a second `v=spf1` record. After a DNS check, the plugin shows the existing record with the server added.
   - Without an SPF record: `v=spf1 ip4:<server IPv4> ~all`.
3. **DMARC**: if the domain has no DMARC record yet, add a TXT record at `_dmarc.<domain>`, for example `v=DMARC1; p=none; rua=mailto:dmarc-reports@<domain>`. Use a mailbox you read for `rua`. If a DMARC record already exists, the plugin shows it and leaves it alone.

Per server:

4. **A record for `myhostname`**: `myhostname` (e.g. `mail.example.com`) must resolve to the server's IP (A, and AAAA for IPv6).
5. **Reverse DNS (PTR)**: the server's IP must point back to `myhostname`, and `myhostname` must resolve to the same IP (forward-confirmed reverse DNS). **PTR records are not part of your DNS zone.** You set them at your hosting provider: in the control panel of the server or IP (often called "Reverse DNS" or "rDNS"), or via their support.

Then click **Check DNS records** in that dialog. DNS changes can take a while to propagate; the check uses `1.1.1.1` from the server, so caches on the Vito host play no role.

> _Screenshot placeholder: "Check DNS records" guide with the DKIM record (`docs/screenshots/dns-records.png`)_
>
> _Screenshot placeholder: "Check DNS records" results (`docs/screenshots/check-dns.png`)_

### What the DNS check verifies

| Check | OK when |
|---|---|
| DKIM | Exactly one DKIM TXT record exists at `<selector>._domainkey.<domain>`, and its `p=` value equals the public key in `/etc/opendkim/keys/<domain>/<selector>.txt` on the server. |
| SPF | Exactly one SPF record exists and it authorizes the server IP. `ip4`, `ip6`, `a`, `mx`, `include` and `redirect` are evaluated. `include`/`redirect` are followed one level deep; deeper includes, `exists`, `ptr` and macros give a warning that the result is uncertain. More than 10 DNS lookups gives a warning. |
| DMARC | Exactly one DMARC record exists and it is syntactically valid (`v=DMARC1` first, valid `p`, `sp`, `pct`, `adkim`, `aspf`, `fo`, `rua`/`ruf`). A missing record is a warning. |
| Hostname | `myhostname` is fully qualified and resolves to the server IP. |
| PTR | The IP has a PTR record, the name resolves back to the same IP, and that name equals `myhostname` (a different, forward-confirmed name is a warning). |
| Port 25 | `nc -vz -w 5 gmail-smtp-in.l.google.com 25` succeeds from the server. |

## Testing delivery

Use **Send test mail** to send to a Gmail address or to the address shown on [mail-tester.com](https://www.mail-tester.com). In Gmail, open the message, choose **Show original** and check for:

```
SPF:   PASS
DKIM:  'PASS' with domain example.com
DMARC: PASS
```

Or look in the `Authentication-Results` header for `dkim=pass`, `spf=pass` and `dmarc=pass`.

## DKIM key rotation

Rotation takes two steps, so mail is never signed with a key whose record is not in DNS yet:

1. **Rotate DKIM key** creates a new key with a new selector (default `vito-<server name>-<yyyymm>`). The old key keeps signing.
2. Publish the new TXT record (see **Check DNS records**) and wait until the check reports it as OK.
3. **Activate DKIM key** checks the record again and switches signing to the new key. The old key is marked as old.
4. After a few days (mail that is still underway may still be verified against the old key), delete the old TXT record and **Delete DKIM key** for the old selector.

## Uninstalling

Uninstall Postfix on the Services page. Because uninstalling would also destroy the private keys, the plugin refuses to uninstall while it still has DKIM keys. First delete them with **Delete DKIM key** (choose "All keys on this server" and confirm), then uninstall.

Uninstalling purges `postfix`, `opendkim`, `opendkim-tools` and `mailutils` and removes `/etc/postfix`, `/etc/opendkim` and `/etc/opendkim.conf`. DKIM keys that were added by hand (outside the plugin) are archived to `/root/opendkim-keys-<timestamp>.tar.gz` first. The DNS tools (`dnsutils`/`bind9-dnsutils`) and `netcat-openbsd` stay installed because other tools often use them. The plugin data (keys, check results) is stored on the Postfix service in Vito and is deleted with it.

## Troubleshooting

### Port 25 is blocked

**Check DNS records** reports "Outgoing port 25: Error", or the test mail stays `deferred` with `Connection timed out`. Many cloud providers block outgoing port 25 by default to prevent spam. Ask your provider to unblock it; some do so after a support request or once the account is verified. Until then, this server cannot deliver mail directly. You can test it yourself with:

```sh
nc -vz -w 5 gmail-smtp-in.l.google.com 25
```

### Mail ends up in spam

- Run **Check DNS records** and fix every error and warning: DKIM, SPF, DMARC, PTR and the hostname all matter.
- Send to [mail-tester.com](https://www.mail-tester.com) for a score with explanations.
- Make sure the From address uses a domain with an active DKIM key on this server, and that SPF and DKIM pass for that same domain (DMARC alignment).
- A new IP has no reputation yet. Send low volumes at first, and check whether the IP is on a blocklist (e.g. via mxtoolbox.com).
- Send real content: test mails with little text score worse.

### DKIM fails (`dkim=fail` or `dkim=neutral (no key)`)

- `no key for signature`: the TXT record is missing or not propagated yet, or it is published under a different name. Check that the name is `<selector>._domainkey.<domain>` and that your DNS panel did not append the domain twice (`…_domainkey.example.com.example.com`).
- `signature did not verify` / `bad signature`: the value in DNS differs from the key on the server. The usual cause is a value that was truncated or cut at 255 characters without being split into separate strings. Paste the value again, or use the split version. **Check DNS records** compares the published key with the key on the server.
- No DKIM signature at all: the From domain has no active key on this server, or OpenDKIM is not running. Check the OpenDKIM journal on the Logs page, or `systemctl status opendkim`.

### Missing or wrong reverse DNS (PTR)

Without a PTR record, or with one that does not resolve back to the IP, many receivers (including Gmail and Microsoft) reject the mail or mark it as spam. Set the PTR of the server IP to `myhostname` **at your hosting provider** (it is not a record in your own DNS zone), and make sure `myhostname` has an A record pointing to the same IP. If the PTR points to a name of the provider (like `static.10.2.0.192.clients.provider.net`), you can also change `myhostname` to that name under **Configure**, as long as it resolves back to the IP.

### IPv6

By default Postfix only sends over IPv4 (`inet_protocols = ipv4`). Receivers like Gmail are strict for IPv6 senders: they require a PTR record for the IPv6 address and an `ip6:` entry in SPF. Only switch to "all" under **Configure** after you have set those up; the DNS check then checks IPv6 too.

### Where are the logs?

On the server's **Logs** page (service logs), under Postfix: the mail log (`/var/log/mail.log`), the Postfix journal and the OpenDKIM journal. `/var/log/mail.log` is written by rsyslog; on servers without rsyslog, use the journals (the test mail action falls back to `journalctl` automatically). Every remote command of the plugin is also logged under the server's logs (`sendmail-dkim-generate`, `sendmail-dns-check`, `sendmail-test-mail`, …).

## What the plugin changes on the server

Postfix settings are changed with `postconf -e`, so manual changes to other settings in `main.cf` stay in place:

| Setting | Value |
|---|---|
| `myhostname` | from Configure (default: `hostname -f`) |
| `myorigin` | `$myhostname` |
| `mydestination` | `localhost` |
| `inet_interfaces` | `loopback-only` (no mail is accepted from outside) |
| `inet_protocols` | `ipv4` or `all` (Configure) |
| `mynetworks` | `127.0.0.0/8 [::1]/128` |
| `relayhost` | empty (direct delivery) |
| `smtp_tls_security_level` | `may` |
| `smtpd_milters`, `non_smtpd_milters` | `inet:127.0.0.1:8891` (OpenDKIM) |
| `milter_default_action` | `accept` (mail is still delivered, unsigned, if OpenDKIM is down) |

Both milter settings are set: mail submitted with the `sendmail` command goes through `non_smtpd_milters`, and Laravel's `sendmail -bs` runs a stand-alone `smtpd` that uses `smtpd_milters`.

OpenDKIM: in `/etc/opendkim.conf`, only the keys the plugin needs are set (`Mode s`, `Canonicalization relaxed/simple`, `KeyTable`, `SigningTable`, `InternalHosts`, `Socket inet:8891@127.0.0.1`, …). Keys are stored in `/etc/opendkim/keys/<domain>/<selector>.private` (owned by `opendkim`, mode 600). `KeyTable`, `SigningTable` and `TrustedHosts` in `/etc/opendkim/` are updated line by line, so entries you added yourself stay.

All scripts are idempotent: running them twice does not break anything.

## Development

The plugin has no dependencies of its own. Its tests run inside a Vito 4.x checkout, with Vito's test case, factories and `SSH::fake()`:

```sh
git clone -b 4.x https://github.com/vitodeploy/vito.git && cd vito
composer install && cp .env.example .env && php artisan key:generate
git clone https://github.com/redelschaap/vitodeploy-sendmail-plugin.git app/Vito/Plugins/Redelschaap/VitodeploySendmailPlugin

vendor/bin/pest app/Vito/Plugins/Redelschaap/VitodeploySendmailPlugin/tests
vendor/bin/pint --test app/Vito/Plugins/Redelschaap/VitodeploySendmailPlugin
vendor/bin/phpstan analyse -c phpstan.neon app/Vito/Plugins/Redelschaap/VitodeploySendmailPlugin/{Actions,Services,Support,Plugin.php}
```

The GitHub Actions workflow in `.github/workflows/tests.yml` does the same. The tests require `bash` and `ssh-keygen` on the machine.

Structure:

```
Plugin.php                 registrations only (service type, feature, actions, views)
Services/Postfix.php       the service: install, configure, uninstall, logs
Actions/                   the server feature actions (one class per action)
Actions/Site/              the site feature actions
Support/                   validation, type_data access, DKIM/SPF/DMARC logic, DNS check
views/ssh/                 Blade shell scripts (rendered with escapeshellarg for every value)
tests/                     Pest tests (unit + feature) and a fixture with real dig output
```

### Notes on the Vito plugin API

These points were checked against the Vito 4.x source; where the docs differ, the plugin follows the code:

- `RegisterServiceType::form()` exists, but the service install dialog only sends `name` and `version`, so a service cannot ask for input at install time. That is why `myhostname` is detected and is configurable afterwards.
- The docs only show `form()` on `RegisterServerFeatureAction`. Vito calls the handler's `form()` on every load of the Features page when the registration has no form. This plugin uses that for per-server forms, which therefore only read the database.
- Vito uses an action's label for the menu item, the dialog title and the submit button alike, so labels are chosen to read well in all three places ("Configure", "Check DNS records").
- Server feature actions can only report back through a toast (`session()->flash`). Results (DNS check, test mail) are stored in the service's `type_data` and shown in the action's form.
- Server features are registered for all servers; each action is only `active()` when Postfix is installed and ready.
- A service uninstall cannot ask for input, only validate through `deletionRules()`. Deleting DKIM keys therefore is a separate action with a confirmation.
- Site features are registered per site type (`RegisterSiteFeature::make($type, …)`). The plugin registers its site feature for every site type that exists when it boots, except load balancers and phpMyAdmin.
- `UpdateEnv` with `variables` replaces the whole `.env` with the given variables. The plugin therefore edits the raw content line by line and saves it with `env`.
- Blade turns `@@` into `@`, which matters for markers in shell scripts.

## Release checklist

- [ ] Tests, Pint and PHPStan pass (GitHub Actions)
- [ ] Add the GitHub topic **`vitodeploy-plugin`** to the repository (Settings > About > Topics). Vito uses it to list the plugin under Admin > Plugins.
- [ ] The repository is public
- [ ] Create a GitHub **release** (not only a tag). Vito installs the zipball of the latest release.
- [ ] Replace the screenshot placeholders in this README
- [x] Choose a license (MIT)

## License

MIT, see [LICENSE](LICENSE).
