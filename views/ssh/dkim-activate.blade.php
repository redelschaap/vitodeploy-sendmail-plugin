{{-- Makes $selector the signing key for $domain. Idempotent. --}}
set -e

@include('sendmail::ssh.partials.functions')

DOMAIN={!! escapeshellarg($domain) !!}
SELECTOR={!! escapeshellarg($selector) !!}
KEY_ID="$SELECTOR._domainkey.$DOMAIN"

if ! sudo awk -v v="$KEY_ID" '$1 == v { found = 1 } END { exit !found }' /etc/opendkim/KeyTable; then
    echo "VITO_SSH_ERROR: $KEY_ID is not in /etc/opendkim/KeyTable"
    exit 1
fi

sendmail_remove_first_field /etc/opendkim/SigningTable "*@$DOMAIN"
echo "*@$DOMAIN $KEY_ID" | sudo tee -a /etc/opendkim/SigningTable > /dev/null

sendmail_reload_opendkim
