#!/usr/bin/env bash
# Exercise both directions of Connect at an explicit provider revision.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${VP3_TEST_REPOSITORY:?Set the path to the matching VP3 Cloud checkout}"
: "${VP3_TEST_REVISION:?Set the full VP3 commit SHA}"
vp3="$(cd "$VP3_TEST_REPOSITORY" && pwd -P)"
[[ "$VP3_TEST_REVISION" =~ ^[0-9a-f]{40}$ && "$(git -C "$vp3" rev-parse HEAD)" == "$VP3_TEST_REVISION" ]]
echo "Stoneward $(git rev-parse HEAD) with VP3 $VP3_TEST_REVISION"
test -s "$vp3/tests/music-provider-publish-v1.php"
test -s "$vp3/includes/connected-stoneward-v1.php"
test -s "$vp3/includes/ddd-windows-v10.php"
out="$(mktemp)"
trap 'rm -f "$out"' EXIT
for test in vp3-storage-compatibility stoneward-vp3-listener vp3-music-roundtrip vp3-campaign-roundtrip; do
  echo "Checking $test"
  php "tests/$test.php" "$vp3" | tee "$out"
  grep -q '^PASS ' "$out"
  if grep -Eiq '^(FAIL|Skip|VP3 consumer not requested)' "$out"; then exit 1; fi
  if [[ "$test" == stoneward-vp3-listener ]]; then grep -q '^PASS DDD clears Media counts after disconnect' "$out"; fi
done
php tests/vp3-connect-v2.php
# The compatibility job also runs against the last v1-only reference.
if [[ -s "$vp3/includes/music-connect-v2.php" ]]; then
  php tests/vp3-connect-v2.php "$vp3"
  php tests/vp3-managed-full-copy.php "$vp3"
fi
echo 'PAIRED_CONNECT=PASS'
