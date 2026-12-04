{{-- Removes the DKIM key $domain/$selector from OpenDKIM and deletes its files. Idempotent. --}}
set -e

@include('sendmail::ssh.partials.functions')

DOMAIN={!! escapeshellarg($domain) !!}
SELECTOR={!! escapeshellarg($selector) !!}
KEY_DIR="/etc/opendkim/keys/$DOMAIN"
KEY_ID="$SELECTOR._domainkey.$DOMAIN"

sendmail_remove_first_field /etc/opendkim/KeyTable "$KEY_ID"
sendmail_remove_second_field /etc/opendkim/SigningTable "$KEY_ID"

sudo rm -f "$KEY_DIR/$SELECTOR.private" "$KEY_DIR/$SELECTOR.txt"
if sudo test -d "$KEY_DIR"; then
    sudo rmdir --ignore-fail-on-non-empty "$KEY_DIR"
fi

sendmail_reload_opendkim
