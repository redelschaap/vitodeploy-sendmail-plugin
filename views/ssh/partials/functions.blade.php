# --- sendmail plugin helpers -------------------------------------------------

# Remove every line whose first field equals $2 from file $1 (exact match, no regex).
sendmail_remove_first_field() {
    local file="$1" value="$2" tmp
    sudo touch "$file"
    tmp="$(mktemp)"
    # The temp file belongs to the SSH user, so the redirect intentionally runs without sudo.
    # shellcheck disable=SC2024
    sudo awk -v v="$value" '$1 != v' "$file" > "$tmp"
    sudo cp "$tmp" "$file"
    rm -f "$tmp"
}

# Remove every line whose second field equals $2 from file $1 (exact match, no regex).
sendmail_remove_second_field() {
    local file="$1" value="$2" tmp
    sudo touch "$file"
    tmp="$(mktemp)"
    # The temp file belongs to the SSH user, so the redirect intentionally runs without sudo.
    # shellcheck disable=SC2024
    sudo awk -v v="$value" '$2 != v' "$file" > "$tmp"
    sudo cp "$tmp" "$file"
    rm -f "$tmp"
}

# Append line $2 to file $1 unless the exact line already exists.
sendmail_ensure_line() {
    local file="$1" line="$2"
    sudo touch "$file"
    if ! sudo grep -qxF -- "$line" "$file"; then
        echo "$line" | sudo tee -a "$file" > /dev/null
    fi
}

# Set "Key value" in an OpenDKIM style config file: drop active lines for the key, append the new one.
# Commented-out lines and all other settings are left alone.
sendmail_set_conf() {
    local file="$1" key="$2" value="$3"
    sendmail_remove_first_field "$file" "$key"
    echo "$key $value" | sudo tee -a "$file" > /dev/null
}

sendmail_reload_opendkim() {
    if ! sudo systemctl reload opendkim 2> /dev/null; then
        sudo systemctl restart opendkim
    fi
}
