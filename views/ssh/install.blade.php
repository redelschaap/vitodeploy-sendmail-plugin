{{-- Installs Postfix (send-only) and OpenDKIM. Idempotent. --}}
set -e
export DEBIAN_FRONTEND=noninteractive

MAILNAME={!! escapeshellarg($myhostname ?? '') !!}
if [ -z "$MAILNAME" ]; then
    MAILNAME="$(hostname -f 2> /dev/null || hostname)"
fi

echo "postfix postfix/main_mailer_type select Internet Site" | sudo debconf-set-selections
echo "postfix postfix/mailname string $MAILNAME" | sudo debconf-set-selections

sudo apt-get update -y

# dnsutils is a transitional package on newer releases; prefer bind9-dnsutils when available.
DNS_PACKAGE="dnsutils"
if apt-cache show bind9-dnsutils > /dev/null 2>&1; then
    DNS_PACKAGE="bind9-dnsutils"
fi

sudo DEBIAN_FRONTEND=noninteractive apt-get install -y postfix opendkim opendkim-tools mailutils "$DNS_PACKAGE" netcat-openbsd

@include('sendmail::ssh.configure', ['myhostname' => $myhostname ?? '', 'inetProtocols' => $inetProtocols ?? 'ipv4'])
