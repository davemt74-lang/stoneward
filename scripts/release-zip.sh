#!/usr/bin/env bash
set -euo pipefail
# Deterministic source-only deploy package from the verified Git HEAD.
root="$(git rev-parse --show-toplevel)"
out="${1:-$root/dist}"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/site"
git -C "$root" archive --format=tar HEAD | tar -xf - -C "$stage/site"
rm -rf "$stage/site/.github" "$stage/site/tests" "$stage/site/scripts"
# Source updates must never overwrite the host's configuration or user data.
rm -rf "$stage/site/storage" "$stage/site/uploads" "$stage/site/data"
# The host generates these lists from its own catalog and release data.
rm -f "$stage/site/assets/js/catalog.js" "$stage/site/assets/js/releases.js"
rm -f "$stage/site/config/store.php" "$stage/site/config/database.php" \
 "$stage/site/config/secrets.php" "$stage/site/config/app-secret.php" "$stage/site/.env" "$stage/site/.env.local"
# The separate ElevenLabs Node gateway must not be published under the PHP web root.
rm -rf "$stage/site/speech-gateway"
# Keep the private media-preparation tools outside the deployed web tree.
rm -rf "$stage/site/tools/vp3m"
rm -f "$stage/site/.gitignore" "$stage/site/.gitattributes"
# Discard older static release claims; stamp the actual archive source commit.
rm -f "$stage/site/AUDIT-REPORT.md" "$stage/site/RELEASE-NOTES.md" \
 "$stage/site/TEST-RESULTS.txt" "$stage/site/UPGRADE-NOTES.md" \
 "$stage/site/DEPLOY-MANIFEST.txt"
{
  echo "Stonefellow — exact-source deployment"
  echo "Source commit: $(git -C "$root" rev-parse HEAD)"
  echo "Built at UTC: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "Scope: Stonefellow PHP/JS application source at the commit above"
  echo "Private data: config/secrets, storage and host settings are not included"
  echo "Schema: inspect upgrade.php and api/migrations.php before deployment"
  echo "Pilot readiness: Section 83 local source tests do not constitute external Stripe, POD or mailer acceptance"
  echo "Safety: no Stripe live payment activation"
} > "$stage/site/DEPLOY-MANIFEST.txt"
for file in index.php upgrade.php admin/index.php api/bootstrap.php config/store.default.php \
  api/vp3-music-core.php api/vp3-music-reference.php api/vp3-music-source.php api/vp3-music-site.php \
  admin/api/vp3-music.php admin/assets/vp3-music.js admin/assets/vp3-music.css assets/js/vp3-music-player.js \
  api/vp3-publishing-batch.php api/vp3-catalog-mapping.php api/vp3-catalog-preview.php api/vp3-catalog-progress.php \
  api/vp3-provider-http.php api/public-asset-version.php admin/assets/admin-modules.js \
  cron-vp3-catalog.php api/vp3-catalog-sync.php api/vp3-connect-tools.php admin/assets/vp3-connect-tools.js \
  api/vp3-connect-v2.php api/vp3-connect-domain.php api/vp3-music-connect.php api/vp3-music-pair.php api/vp3-music-export-source.php admin/assets/vp3-connect.js admin/assets/vp3-connect.css \
  assets/css/vp3-connections.css assets/js/vp3-connections.js vp3-connections.php api/stoneward-vp3.php api/stoneward-vp3-settings.php api/stoneward-vp3-core.php api/stoneward-vp3-audio.php api/agent-scene-repair.php docs/VP3-LISTENER.txt \
  docs/VP3-MUSIC-DEPLOY.txt \
  api/canvas-data.php api/canvas-geography-core.php api/canvas-map-core.php api/canvas-earthquakes-core.php \
  api/canvas-libraries.php api/canvas-library-core.php api/media-artwork-palette.php \
  assets/js/canvas-library-runtime.js assets/js/media-artwork-palette.js \
  assets/vendor/canvas/{anime,color-thief,d3,matter,meyda,pixi,three}.{js,LICENSE} \
  assets/js/canvas-data-picker.js assets/js/canvas-location.js \
  config/canvas-data-places/us-places-{01,02,03}.tsv config/canvas-maps/us-{regions,overview}.json; do
  test -s "$stage/site/$file" || { echo "Missing required deploy file: $file" >&2; exit 1; }
done
(cd "$stage/site" && zip -X -q -r "$out/stonefellow-deploy.zip" .)
unzip -tqq "$out/stonefellow-deploy.zip"
if unzip -Z1 "$out/stonefellow-deploy.zip" | grep -E '^(storage/|uploads/|data/|assets/js/(catalog|releases)\.js$|config/(store|database|secrets|app-secret)\.php$|\.env($|\.))' >/dev/null; then
  echo 'Host configuration or runtime data found in deployment ZIP.' >&2; exit 1
fi
(unzip -p "$out/stonefellow-deploy.zip" DEPLOY-MANIFEST.txt | grep -Fx "Source commit: $(git -C "$root" rev-parse HEAD)")
(cd "$out" && sha256sum stonefellow-deploy.zip > stonefellow-deploy.zip.sha256)
printf 'Built %s from %s\n' "$out/stonefellow-deploy.zip" "$(git -C "$root" rev-parse HEAD)"
