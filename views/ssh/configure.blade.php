{{-- Configures Postfix as a send-only MTA with OpenDKIM as milter. Idempotent. --}}
{{-- Expects: $myhostname (string, may be empty to auto-detect), $inetProtocols ("ipv4" | "all") --}}
set -e

@include('sendmail::ssh.partials.functions')

MYHOSTNAME={!! escapeshellarg($myhostname ?? '') !!}
INET_PROTOCOLS={!! escapeshellarg($inetProtocols ?? 'ipv4') !!}
MILTER="inet:127.0.0.1:8891"

if [ -z "$MYHOSTNAME" ]; then
    MYHOSTNAME="$(hostname -f 2> /dev/null || hostname)"
fi

# --- Postfix: send-only, no relayhost, no mail accepted from outside --------
# postconf -e only changes the given parameters, manual changes to main.cf stay.
sudo postconf -e "myhostname = $MYHOSTNAME"
sudo postconf -e "myorigin = \$myhostname"
sudo postconf -e "mydestination = localhost"
sudo postconf -e "inet_interfaces = loopback-only"
sudo postconf -e "inet_protocols = $INET_PROTOCOLS"
sudo postconf -e "mynetworks = 127.0.0.0/8 [::1]/128"
sudo postconf -e "relayhost ="
sudo postconf -e "smtp_tls_security_level = may"
sudo postconf -e "smtp_tls_loglevel = 1"
sudo postconf -e "smtpd_milters = $MILTER"
sudo postconf -e "non_smtpd_milters = $MILTER"
sudo postconf -e "milter_default_action = accept"
sudo postconf -e "milter_protocol = 6"
echo "$MYHOSTNAME" | sudo tee /etc/mailname > /dev/null

# --- OpenDKIM ----------------------------------------------------------------
sudo mkdir -p /etc/opendkim/keys
sudo touch /etc/opendkim/KeyTable /etc/opendkim/SigningTable /etc/opendkim/TrustedHosts
sendmail_ensure_line /etc/opendkim/TrustedHosts "127.0.0.1"
sendmail_ensure_line /etc/opendkim/TrustedHosts "::1"
sendmail_ensure_line /etc/opendkim/TrustedHosts "localhost"
sudo chown -R opendkim:opendkim /etc/opendkim
sudo chmod 750 /etc/opendkim
sudo chmod 700 /etc/opendkim/keys

sendmail_set_conf /etc/opendkim.conf Syslog "yes"
sendmail_set_conf /etc/opendkim.conf UMask "007"
sendmail_set_conf /etc/opendkim.conf Mode "s"
sendmail_set_conf /etc/opendkim.conf Canonicalization "relaxed/simple"
sendmail_set_conf /etc/opendkim.conf OversignHeaders "From"
sendmail_set_conf /etc/opendkim.conf KeyTable "refile:/etc/opendkim/KeyTable"
sendmail_set_conf /etc/opendkim.conf SigningTable "refile:/etc/opendkim/SigningTable"
sendmail_set_conf /etc/opendkim.conf ExternalIgnoreList "refile:/etc/opendkim/TrustedHosts"
sendmail_set_conf /etc/opendkim.conf InternalHosts "refile:/etc/opendkim/TrustedHosts"
sendmail_set_conf /etc/opendkim.conf Socket "inet:8891@127.0.0.1"

# On Debian/Ubuntu, /etc/default/opendkim can override the socket via a systemd drop-in.
if [ -f /etc/default/opendkim ]; then
    sudo sed -i -E '/^SOCKET=/d' /etc/default/opendkim
    echo 'SOCKET="inet:8891@127.0.0.1"' | sudo tee -a /etc/default/opendkim > /dev/null
    if [ -x /lib/opendkim/opendkim.service.generate ]; then
        sudo /lib/opendkim/opendkim.service.generate
    fi
    sudo systemctl daemon-reload
fi

if ! sudo opendkim -n -x /etc/opendkim.conf; then
    echo "VITO_SSH_ERROR: the OpenDKIM configuration in /etc/opendkim.conf is invalid"
    exit 1
fi

if ! sudo postfix check; then
    echo "VITO_SSH_ERROR: the Postfix configuration is invalid (postfix check failed)"
    exit 1
fi

sudo systemctl enable opendkim postfix > /dev/null 2>&1
sudo systemctl restart opendkim
# inet_interfaces/inet_protocols changes need a full restart, a reload is not enough.
sudo systemctl restart postfix

echo "VITO_SENDMAIL_MYHOSTNAME=$MYHOSTNAME"
