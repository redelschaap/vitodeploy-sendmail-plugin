{{-- Generates a DKIM key for $domain/$selector and adds it to the KeyTable. Idempotent: an existing key is reused. --}}
{{-- With $activate, the key also becomes the signing key for the domain. --}}
set -e

@include('sendmail::ssh.partials.functions')

DOMAIN={!! escapeshellarg($domain) !!}
SELECTOR={!! escapeshellarg($selector) !!}
KEY_DIR="/etc/opendkim/keys/$DOMAIN"
KEY_ID="$SELECTOR._domainkey.$DOMAIN"

sudo mkdir -p "$KEY_DIR"

if ! sudo test -f "$KEY_DIR/$SELECTOR.private"; then
    sudo opendkim-genkey -b 2048 -h sha256 -d "$DOMAIN" -s "$SELECTOR" -D "$KEY_DIR"
fi

sudo chown -R opendkim:opendkim "$KEY_DIR"
sudo chmod 700 "$KEY_DIR"
sudo chmod 600 "$KEY_DIR/$SELECTOR.private"

sendmail_remove_first_field /etc/opendkim/KeyTable "$KEY_ID"
echo "$KEY_ID $DOMAIN:$SELECTOR:$KEY_DIR/$SELECTOR.private" | sudo tee -a /etc/opendkim/KeyTable > /dev/null

@if($activate)
sendmail_remove_first_field /etc/opendkim/SigningTable "*@$DOMAIN"
echo "*@$DOMAIN $KEY_ID" | sudo tee -a /etc/opendkim/SigningTable > /dev/null
@endif

sendmail_reload_opendkim

echo "::VITO-SENDMAIL-KEY-BEGIN"
sudo cat "$KEY_DIR/$SELECTOR.txt"
echo "::VITO-SENDMAIL-KEY-END"
