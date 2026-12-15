#!/bin/bash
#
# Start an fdbserver for the Docker Compose stack.
#
# Replaces /var/fdb/scripts/fdb.bash from the upstream image so the compose
# stack can give the blob manager a real, shared blob store. This script is
# compose-specific: it always uses the container-network address from
# `hostname -i` and does NOT support FDB_NETWORKING_MODE=host (the upstream
# script maps that mode to a 127.0.0.1 public address).
#
# The knob name is lowercase: --knob-bg_url works, while --knob-BG_URL is
# ignored with a warning (FDB prints "WARNING: Invalid knob option 'BG_URL'"
# and logs InvalidKnobName) and the blob manager crash-loops with
# Error="backup_invalid_url".
set -euo pipefail

cluster_file="${FDB_CLUSTER_FILE:-/etc/foundationdb/fdb.cluster}"
mkdir -p "$(dirname "$cluster_file")"
printf '%s\n' "${FDB_CLUSTER_FILE_CONTENTS:?FDB_CLUSTER_FILE_CONTENTS is required}" > "$cluster_file"

# `hostname -i` can be empty or list several addresses; both make fdbserver
# fail later with a confusing address error, so validate it here.
addresses=$(hostname -i) || true
public_ip=$(printf '%s' "$addresses" | awk '{print $1}')
address_count=$(printf '%s' "$addresses" | awk '{count += NF} END {print count + 0}')
if [ -z "$public_ip" ]; then
    echo "error: hostname -i returned no address; cannot determine the public IP for fdbserver." >&2
    exit 1
fi
if [ "$address_count" -gt 1 ]; then
    echo "error: hostname -i returned $address_count addresses ($addresses); this script needs exactly one container-network address." >&2
    exit 1
fi

# Only file:// blob URLs are handled: create the directory it points at.
# The default file:///var/fdb/blobs/ is the shared fdb-blobs volume mount.
bg_url="${FDB_BG_URL:-file:///var/fdb/blobs/}"
case "$bg_url" in
    file:///*)
        mkdir -p "${bg_url#file://}"
        ;;
    *)
        echo "error: FDB_BG_URL '$bg_url' is not supported by docker/fdb/start-fdb.sh; only file:// URLs are handled (default file:///var/fdb/blobs/)." >&2
        exit 1
        ;;
esac

# Start from empty trace logs so the healthcheck cannot see a crash loop from
# a previous run of the same volume.
mkdir -p /var/fdb/logs
rm -rf /var/fdb/logs/*

echo "Starting FDB server on ${public_ip}:${FDB_PORT}"
exec fdbserver \
    --listen-address "0.0.0.0:${FDB_PORT}" \
    --public-address "${public_ip}:${FDB_PORT}" \
    --datadir /var/fdb/data \
    --logdir /var/fdb/logs \
    --locality-zoneid="$(hostname)" \
    --locality-machineid="$(hostname)" \
    --class "${FDB_PROCESS_CLASS:-unset}" \
    --knob-bg_url="$bg_url"
