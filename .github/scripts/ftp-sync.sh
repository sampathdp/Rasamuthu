#!/usr/bin/env bash
# Uploads only the files whose content changed since the last successful deploy.
#
# lftp "mirror --only-newer" compares timestamps, and a CI runner creates every file afresh,
# so it re-uploads nearly everything. This compares SHA-256 hashes against a manifest that the
# previous run left on the server.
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
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
export LC_ALL=C

open="open -u \"$FTP_USERNAME\",\"$FTP_PASSWORD\" \"$FTP_HOST\""

(cd "$local_dir" && find . -type f ! -name '.env*' -print0 | xargs -0 -r sha256sum) | sort > "$work/new"

: > "$work/old"
if [ "${FULL_UPLOAD:-false}" != "true" ]; then
  lftp -c "$open; get \"$remote_manifest\" -o \"$work/remote\"" && sort "$work/remote" > "$work/old" \
    || echo "No manifest on the server - uploading everything."
fi

# A sha256sum line is 64 hex characters, two separators, then ./path
comm -13 "$work/old" "$work/new" | cut -c69- | sort > "$work/upload"
comm -23 <(cut -c69- "$work/old" | sort) <(cut -c69- "$work/new" | sort) > "$work/delete"
echo "$remote_dir: $(wc -l < "$work/upload") to upload, $(wc -l < "$work/delete") to delete, $(wc -l < "$work/new") total"

# Folders first, in one session, so the parallel uploads never race to create the same one.
if [ -s "$work/upload" ]; then
  {
    echo "$open"
    awk -v r="$remote_dir" '{ d = $0; if (!sub(/\/[^\/]*$/, "", d)) d = ""; print "mkdir -p -f \"" r (d == "" ? "" : "/" d) "\"" }' \
      "$work/upload" | sort -u
  } > "$work/mkdir.lftp"
  lftp -f "$work/mkdir.lftp" || true

  # Upload in batches and save the manifest after each one, so a cancelled or failed run
  # resumes where it stopped instead of re-uploading everything.
  batch=${BATCH:-500}
  mkdir "$work/batches"
  split -l "$batch" -d -a 4 "$work/upload" "$work/batches/b"
  : > "$work/uploaded"
  total_batches=$(ls "$work/batches" | wc -l)
  n=0
  for bf in "$work"/batches/b*; do
    n=$((n + 1))
    pids=()
    for i in $(seq 0 $((parallel - 1))); do
      {
        echo "set cmd:fail-exit yes"
        echo "$open"
        awk -v r="$remote_dir" -v l="$local_dir" -v n="$parallel" -v i="$i" \
          '(NR - 1) % n == i { d = $0; if (!sub(/\/[^\/]*$/, "", d)) d = ""; print "put -O \"" r (d == "" ? "" : "/" d) "\" \"" l "/" $0 "\"" }' \
          "$bf"
      } > "$work/put$i.lftp"
      lftp -f "$work/put$i.lftp" &
      pids+=($!)
    done
    failed=0
    for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
    [ "$failed" = 0 ] || { echo "::error::upload to $remote_dir failed in batch $n/$total_batches (re-run to resume)"; exit 1; }
    cat "$bf" >> "$work/uploaded"
    # Manifest = old entries for files not uploaded yet + new entries for files already uploaded.
    awk -v up="$work/uploaded" -v oldf="$work/old" 'BEGIN {
        while ((getline p < up) > 0) u[p] = 1
        while ((getline l < oldf) > 0) if (!(substr(l, 69) in u)) print l
      }
      { if (substr($0, 69) in u) print }' "$work/new" | sort > "$work/partial"
    lftp -c "$open; mkdir -p -f \"${remote_manifest%/*}\"; set cmd:fail-exit yes; put \"$work/partial\" -o \"$remote_manifest\"" \
      || echo "::warning::could not save partial manifest"
    echo "batch $n/$total_batches done"
  done
fi

if [ -s "$work/delete" ]; then
  {
    echo "$open"
    awk -v r="$remote_dir" '{ print "rm -f \"" r "/" $0 "\"" }' "$work/delete"
  } > "$work/delete.lftp"
  lftp -f "$work/delete.lftp" || echo "::warning::some old files could not be deleted in $remote_dir"
fi

# Saved last: it must only describe files that really are on the server.
lftp -c "$open; mkdir -p -f \"${remote_manifest%/*}\"; set cmd:fail-exit yes; put \"$work/new\" -o \"$remote_manifest\""
