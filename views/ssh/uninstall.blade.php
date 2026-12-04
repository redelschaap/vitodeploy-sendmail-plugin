{{-- Removes Postfix, OpenDKIM and their configuration. --}}
set -e
export DEBIAN_FRONTEND=noninteractive

# The plugin refuses to uninstall while it still manages DKIM keys. Keys that were
# added by hand are not deleted silently: they are archived first.
if sudo test -d /etc/opendkim/keys && [ -n "$(sudo find /etc/opendkim/keys -type f 2> /dev/null)" ]; then
    BACKUP="/root/opendkim-keys-$(date +%Y%m%d%H%M%S).tar.gz"
    sudo tar -czf "$BACKUP" -C /etc/opendkim keys
    sudo chmod 600 "$BACKUP"
    echo "Remaining DKIM keys were archived to $BACKUP"
fi

sudo systemctl stop postfix 2> /dev/null || true
sudo systemctl stop opendkim 2> /dev/null || true

sudo DEBIAN_FRONTEND=noninteractive apt-get purge -y postfix opendkim opendkim-tools mailutils
sudo DEBIAN_FRONTEND=noninteractive apt-get autoremove -y

sudo rm -rf /etc/opendkim /etc/opendkim.conf /etc/postfix /etc/systemd/system/opendkim.service.d
if [ -f /etc/default/opendkim ]; then
    sudo rm -f /etc/default/opendkim
fi
sudo systemctl daemon-reload
