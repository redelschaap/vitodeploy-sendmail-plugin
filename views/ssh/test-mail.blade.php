{{-- Sends a test mail through the local sendmail binary and prints the matching mail log lines. --}}
{{-- Expects: $from, $to (validated addresses), $myhostname, $wait (seconds) --}}
set -e

MARKER="::VITO-SENDMAIL"
FROM={!! escapeshellarg($from) !!}
TO={!! escapeshellarg($to) !!}
MAILHOST={!! escapeshellarg($myhostname) !!}
MESSAGE_ID="<vito-test-$(date +%s)-$RANDOM@$MAILHOST>"

{
    printf 'From: %s\n' "$FROM"
    printf 'To: %s\n' "$TO"
    printf 'Subject: Test mail from %s (VitoDeploy)\n' "$MAILHOST"
    printf 'Message-ID: %s\n' "$MESSAGE_ID"
    printf 'Date: %s\n' "$(LC_ALL=C date -R)"
    printf 'MIME-Version: 1.0\n'
    printf 'Content-Type: text/plain; charset=UTF-8\n'
    printf '\n'
    printf 'This is a test mail sent by the VitoDeploy Sendmail plugin from %s.\n\n' "$MAILHOST"
    printf 'Check the headers of this message for dkim=pass and spf=pass.\n'
} | /usr/sbin/sendmail -i -f "$FROM" -- "$TO"

echo "$MARKER MESSAGE-ID $MESSAGE_ID"

sendmail_log() {
    # -f, not -r: the Rust coreutils "test" on Ubuntu 26.04 reports -r as false for root
    # on files like mail.log (640 syslog:adm), although root can read them.
    if sudo test -f /var/log/mail.log; then
        sudo tail -n 2000 /var/log/mail.log
    else
        sudo journalctl --since "-10 min" --no-pager -o short 2> /dev/null || true
    fi
}

# Wait for the queue id, then for a delivery status (sent/deferred/bounced).
QUEUE_ID=""
for _ in $(seq 1 {{ (int) $wait }}); do
    if [ -z "$QUEUE_ID" ]; then
        QUEUE_ID="$(sendmail_log | grep -F "message-id=$MESSAGE_ID" | tail -n 1 | sed -E 's/.*: ([0-9A-Za-z]+): message-id=.*/\1/' || true)"
    fi
    if [ -n "$QUEUE_ID" ] && sendmail_log | grep -F "$QUEUE_ID:" | grep -qE 'status=(sent|deferred|bounced)'; then
        break
    fi
    sleep 1
done

echo "$MARKER QUEUE-ID $QUEUE_ID"
echo "$MARKER LOG"
if [ -n "$QUEUE_ID" ]; then
    sendmail_log | grep -F "$QUEUE_ID" | tail -n 30 || true
else
    sendmail_log | tail -n 30 || true
fi
echo "$MARKER END"
