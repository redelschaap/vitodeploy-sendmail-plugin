{{-- DNS lookups via a public resolver, so caches on the Vito host and the server play no role. --}}
{{-- Output format is parsed by Support/Dns/DnsOutputParser.php. Read-only: changes nothing. --}}
{{-- Expects: $queries (array of [type, name]), $keyFiles (array of [domain, selector]), $port25 (bool), $ipv4Only (bool) --}}
set -e

RESOLVER="1.1.1.1"
MARKER="::VITO-SENDMAIL"

sendmail_query() {
    local type="$1" name="$2" output rc=0
    echo "$MARKER Q $type $name"
    if [ "$type" = "PTR" ]; then
        output="$(dig +short +time=3 +tries=2 "@$RESOLVER" -x "$name" 2>&1)" || rc=$?
    else
        output="$(dig +short +time=3 +tries=2 "@$RESOLVER" "$type" "$name" 2>&1)" || rc=$?
    fi
    if [ -n "$output" ]; then
        echo "$output"
    fi
    echo "$MARKER RC $rc"
}

sendmail_keyfile() {
    local domain="$1" selector="$2" rc=0
    echo "$MARKER KEYFILE $domain $selector"
    sudo cat "/etc/opendkim/keys/$domain/$selector.txt" 2> /dev/null || rc=$?
    echo ""
    echo "$MARKER RC $rc"
}

@foreach($queries as $query)
sendmail_query {!! escapeshellarg($query[0]) !!} {!! escapeshellarg($query[1]) !!}
@endforeach

@foreach($keyFiles as $keyFile)
sendmail_keyfile {!! escapeshellarg($keyFile[0]) !!} {!! escapeshellarg($keyFile[1]) !!}
@endforeach

@if($port25)
echo "$MARKER PORT25"
PORT25_RC=0
nc -vz @if($ipv4Only) -4 @endif -w 5 gmail-smtp-in.l.google.com 25 2>&1 || PORT25_RC=$?
echo "$MARKER RC $PORT25_RC"
@endif

echo "$MARKER END"
