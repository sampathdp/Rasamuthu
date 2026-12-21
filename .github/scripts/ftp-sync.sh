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
parallel=${PARALLEL:-8}
batch_size=${BATCH_SIZE:-500}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
export LC_ALL=C

open="open -u \"$FTP_USERNAME\",\"$FTP_PASSWORD\" \"$FTP_HOST\""

save_manifest() {
  lftp -c "$open; mkdir -p -f \"${remote_manifest%/*}\"; set cmd:fail-exit yes; put \"$1\" -o \"$remote_manifest\""
}

(cd "$local_dir" && find . -type f ! -name '.env*' -print0 | xargs -0 -r sha256sum) | sort > "$work/new"

# "No manifest yet" and "could not download it" must not be confused: the second would upload
# everything again. So list the folder first, and stop on any failure.
: > "$work/old"
if [ "${FULL_UPLOAD:-false}" != "true" ]; then
  manifest_dir=${remote_manifest%/*}
  # A hosting FTP server can refuse logins for a while after a run was cancelled mid-upload
  # (its connection limit is still held by the dead sessions). So retry with a pause, and fail
  # fast per attempt instead of hanging for minutes on lftp's own retry loop.
  listed=0
  for attempt in 1 2 3 4; do
    if timeout 120 lftp -c "set net:max-retries 2; set net:timeout 30; $open; mkdir -p -f \"$manifest_dir\"; cls -1 -B \"$manifest_dir/\"" > "$work/list"; then
      listed=1; break
    fi
    echo "::warning::listing $manifest_dir failed (attempt $attempt of 4)"
    [ "$attempt" = 4 ] || sleep $((attempt * 20))
  done
  [ "$listed" = 1 ] \
    || { echo "::error::cannot list $manifest_dir on the server - check the FTP connection, then re-run (or run with full_upload to skip the manifest)"; exit 1; }
  if tr -d '\r' < "$work/list" | grep -xF "${remote_manifest##*/}" > /dev/null; then
    lftp -c "$open; get \"$remote_manifest\" -o \"$work/remote\"" \
      || { echo "::error::cannot download $remote_manifest - re-run, or run with full_upload to ignore it"; exit 1; }
    sort "$work/remote" > "$work/old"
  else
    echo "No manifest on the server - uploading everything."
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
    pids=()
    for i in $(seq 0 $((parallel - 1))); do
      {
        echo "set cmd:fail-exit yes"
        echo "$open"
        awk -v r="$remote_dir" -v l="$local_dir" -v n="$parallel" -v i="$i" \
          '(NR - 1) % n == i { d = $0; if (!sub(/\/[^\/]*$/, "", d)) d = ""; print "put -O \"" r (d == "" ? "" : "/" d) "\" \"" l "/" $0 "\"" }' \
          "$batch"
      } > "$work/put$i.lftp"
      lftp -f "$work/put$i.lftp" &
      pids+=($!)
    done
    failed=0
    for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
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
