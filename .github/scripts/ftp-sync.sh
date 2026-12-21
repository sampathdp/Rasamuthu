#!/usr/bin/env bash
# Uploads only the files whose content changed since the last successful deploy.
#
# lftp "mirror --only-newer" compares timestamps, and a CI runner creates every file afresh,
# so it re-uploads nearly everything. This compares SHA-256 hashes against a manifest that the
# previous run left on the server. Files are uploaded in batches and the manifest is saved after
# each one, so a failed or cancelled run does not upload the finished batches again.
#
# Usage: ftp-sync.sh <local_dir> <remote_dir> <remote_manifest>
# Env:   FTP_HOST FTP_USERNAME FTP_PASSWORD, FULL_UPLOAD=true to ignore the manifest.
#
# Only files listed in the previous manifest are ever deleted, so files created on the server
# (.env, logs, uploads) are left alone. Keep the manifest outside the web root.
set -euo pipefail

local_dir=$(cd "$1" && pwd)
remote_dir=$2
remote_manifest=$3
# Shared hosts cap connections per IP (often 8) and their firewall blocks an IP that opens many
# at once, so stay well below that.
parallel=${PARALLEL:-3}
batch_size=${BATCH_SIZE:-500}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
export LC_ALL=C

open="open -u \"$FTP_USERNAME\",\"$FTP_PASSWORD\" \"$FTP_HOST\""

# A marker file inside the synced folder proves the folder still holds what the manifest lists.
# If someone empties or recreates the folder by hand, the marker is gone and the manifest is ignored.
marker="$remote_dir/.deploy-marker"
date -u +%Y-%m-%dT%H:%M:%SZ > "$work/marker"

save_manifest() {
  lftp -c "$open; mkdir -p -f \"${remote_manifest%/*}\"; mkdir -p -f \"$remote_dir\"; set cmd:fail-exit yes; put \"$1\" -o \"$remote_manifest\"; put \"$work/marker\" -o \"$marker\""
}

# The host's firewall sometimes drops connections from CI runners for a few minutes (the control
# connection itself times out). Wait for the login to work instead of failing the whole deploy.
wait_for_ftp() {
  local n
  for n in 1 2 3 4 5 6 7 8; do
    if lftp -c "set net:max-retries 1; set net:timeout 20; $open; cls -1 /" > /dev/null 2> "$work/probe"; then
      return 0
    fi
    echo "::warning::FTP server not reachable (try $n of 8): $(tail -n 1 "$work/probe")"
    sleep 30
  done
  echo "::error::FTP server did not accept a connection for about 5 minutes. Test the login in FileZilla; the host may be blocking GitHub runner IPs - re-run later or ask the host to allow them"
  return 1
}
wait_for_ftp

(cd "$local_dir" && find . -type f ! -name '.env*' -print0 | xargs -0 -r sha256sum) | sort > "$work/new"

# "No manifest yet" and "could not download it" must not be confused: the second would upload
# everything again. A missing file is the server's 550 / "No such file" answer; anything else
# (login refused, timeout, TLS) stops the deploy and prints lftp's own message.
: > "$work/old"
if [ "${FULL_UPLOAD:-false}" != "true" ]; then
  # Fail fast (about 2 minutes, not 25) and keep lftp's protocol log so the cause is visible.
  # If the data connection cannot be opened, the second try pins TLS 1.2: some FTP servers
  # reject the TLS 1.3 session reuse on data connections that a newer runner image offers.
  got=0
  for tls in "" "set ssl:min-proto-version TLS1.2; set ssl:max-proto-version TLS1.2;"; do
    if lftp -c "set net:max-retries 2; set net:timeout 20; set net:reconnect-interval-base 3; $tls debug -o \"$work/debug\" 3; $open; get \"$remote_manifest\" -o \"$work/remote\"" 2> "$work/err"; then
      got=1; break
    fi
    grep -qiE 'no such file|not found|550' "$work/err" && break
    echo "::warning::manifest download failed${tls:+ (TLS 1.2 pinned)}"; cat "$work/err"; tail -n 25 "$work/debug" 2>/dev/null || true
  done
  if [ "$got" = 1 ]; then
    if lftp -c "set cmd:fail-exit yes; set net:max-retries 2; set net:timeout 20; $open; cat \"$marker\"" > /dev/null 2>&1; then
      sort "$work/remote" > "$work/old"
    else
      echo "::warning::$remote_dir has no deploy marker (folder emptied by hand, or first run of this check) - ignoring the manifest and uploading everything"
    fi
  elif grep -qiE 'no such file|not found|550' "$work/err"; then
    echo "No manifest on the server - uploading everything."
  else
    echo "::error::cannot download $remote_manifest - the FTP server did not open a data connection. Test the same login in FileZilla, check the host, then re-run (full_upload does not help if uploads are blocked too)"
    exit 1
  fi
fi

# A sha256sum line is 64 hex characters, two separators, then ./path
comm -13 "$work/old" "$work/new" | cut -c69- | sort > "$work/upload"
comm -23 <(cut -c69- "$work/old" | sort) <(cut -c69- "$work/new" | sort) > "$work/delete"
total=$(wc -l < "$work/upload")
echo "$remote_dir: $total to upload, $(wc -l < "$work/delete") to delete, $(wc -l < "$work/new") total"

# Folders first, in one session, so the parallel uploads never race to create the same one.
if [ -s "$work/upload" ]; then
  {
    echo "$open"
    awk -v r="$remote_dir" '{ d = $0; if (!sub(/\/[^\/]*$/, "", d)) d = ""; print "mkdir -p -f \"" r (d == "" ? "" : "/" d) "\"" }' \
      "$work/upload" | sort -u
  } > "$work/mkdir.lftp"
  lftp -f "$work/mkdir.lftp" || true

  # What is on the server so far; saved as the manifest after each batch.
  cp "$work/old" "$work/state"
  uploaded=0
  split -l "$batch_size" "$work/upload" "$work/batch."

  for batch in "$work"/batch.*; do
    for i in $(seq 0 $((parallel - 1))); do
      {
        echo "set cmd:fail-exit yes"
        echo "$open"
        awk -v r="$remote_dir" -v l="$local_dir" -v n="$parallel" -v i="$i" \
          '(NR - 1) % n == i { print "rm -f \"" r "/" $0 "\""; d = $0; if (!sub(/\/[^\/]*$/, "", d)) d = ""; print "put -O \"" r (d == "" ? "" : "/" d) "\" \"" l "/" $0 "\"" }' \
          "$batch"
      } > "$work/put$i.lftp"
    done
    # Uploading a file again is harmless, so a dropped connection just means another round.
    failed=1
    for round in 1 2 3; do
      pids=()
      for i in $(seq 0 $((parallel - 1))); do
        lftp -f "$work/put$i.lftp" &
        pids+=($!)
      done
      failed=0
      for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
      [ "$failed" = 0 ] && break
      echo "::warning::upload round $round to $remote_dir failed, retrying in 30s"
      sleep 30
      wait_for_ftp || break
    done
    # The manifest does not list this batch yet, so the next run retries it.
    [ "$failed" = 0 ] || { echo "::error::upload to $remote_dir failed after $uploaded of $total files"; exit 1; }

    {
      awk 'NR == FNR { b[$0]; next } !(substr($0, 69) in b)' "$batch" "$work/state"
      awk 'NR == FNR { b[$0]; next } substr($0, 69) in b' "$batch" "$work/new"
    } | sort > "$work/state.next"
    mv "$work/state.next" "$work/state"
    save_manifest "$work/state" || echo "::warning::could not save progress for $remote_dir"
    uploaded=$((uploaded + $(wc -l < "$batch")))
    echo "$remote_dir: uploaded $uploaded of $total"
  done
fi

if [ -s "$work/delete" ]; then
  {
    echo "$open"
    awk -v r="$remote_dir" '{ print "rm -f \"" r "/" $0 "\"" }' "$work/delete"
  } > "$work/delete.lftp"
  lftp -f "$work/delete.lftp" || echo "::warning::some old files could not be deleted in $remote_dir"
fi

# Now it matches this build exactly, with deleted files gone.
save_manifest "$work/new"
