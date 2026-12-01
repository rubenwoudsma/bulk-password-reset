#!/usr/bin/env bash
# Isolated, explicitly authorized contributor correction for SVN 2.0.2.
set -euo pipefail

read_tag() {
  awk 'tolower($0) ~ /^stable tag:[[:space:]]*/ { sub(/^[^:]*:[[:space:]]*/, ""); sub(/[[:space:]]*$/, ""); print }' "$1"
}

release=2.0.2
if [[ ! "$release" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo 'Expected exactly one numeric Stable tag.' >&2
  exit 1
fi

checkout=$(mktemp -d)
trap 'rm -rf -- "$checkout"' EXIT
repository='https://plugins.svn.wordpress.org/bulk-password-reset'

# Do not create missing tags, and do not fetch or modify plugin code or assets.
svn checkout --non-interactive --depth empty "$repository" "$checkout"
svn update --non-interactive --depth empty "$checkout/trunk" "$checkout/tags"
svn update --non-interactive --depth empty "$checkout/tags/$release"
targets=("$checkout/trunk/readme.txt" "$checkout/tags/$release/readme.txt")
svn update --non-interactive "${targets[@]}"

for target in "${targets[@]}"; do
  if [[ ! -f "$target" ]] || [[ "$(read_tag "$target")" != "$release" ]]; then
    echo 'Both published readmes must already exist and name the same stable release as the local readme.' >&2
    exit 1
  fi
done

# Fail if either remote file changed since the reviewed two-line patch.
# Change only the verified Tested up to line in the two published 2.0.2 readmes.
python3 - "${targets[@]}" <<'PY'
import hashlib
from pathlib import Path
import sys

before = '326693df76da541830face2d5dba9a137a6b253f75eb65ee2832c5b279624fa8'
after = '0461f11d1fa76545938a13c900658f488ff4f78196007eaf5107a61d5c6bd35f'
updates = []
for argument in sys.argv[1:]:
    target = Path(argument)
    original = target.read_bytes()
    digest = hashlib.sha256(original).hexdigest()
    if digest == after:
        continue
    if digest != before:
        raise SystemExit('Published readme differs from the reviewed patch; no commit is permitted.')
    changed = original.replace(b'Tested up to: 7.1\n', b'Tested up to: 7.2\n', 1)
    if hashlib.sha256(changed).hexdigest() != after:
        raise SystemExit('Compatibility metadata transformation did not match the approved content.')
    updates.append((target, changed))
for target, changed in updates:
    target.write_bytes(changed)
print('Both 2.0.2 readmes match the reviewed Tested up to: 7.2 content.')
PY

if [[ -z "$(svn status "$checkout")" ]]; then
  echo 'The published readmes already match.'
  exit 0
fi

svn diff "${targets[@]}"
if [[ "${DRY_RUN:-true}" == true ]]; then
  echo 'Preview finished; no publication performed.'
  exit 0
fi

: "${SVN_USERNAME:?Configure SVN_USERNAME}"
: "${SVN_PASSWORD:?Configure SVN_PASSWORD}"
svn commit "${targets[@]}" --non-interactive --no-auth-cache \
  --username "$SVN_USERNAME" --password "$SVN_PASSWORD" \
  --message "Mark Bulk Password Reset $release tested up to WordPress 7.2"
