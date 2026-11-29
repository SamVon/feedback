#!/usr/bin/env bash
set -euo pipefail

FEEDBACK_PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FEEDBACK_DIST_ROOT="$FEEDBACK_PROJECT_ROOT/dist"
FEEDBACK_STAGE="$(mktemp -d "${TMPDIR:-/tmp}/feedback-dist.XXXXXX")"
trap 'rm -rf "$FEEDBACK_STAGE"' EXIT

cd "$FEEDBACK_PROJECT_ROOT"
npm ci --ignore-scripts
npm run build

for FEEDBACK_DIRECTORY in app bootstrap config database lang public resources routes; do
    mkdir -p "$FEEDBACK_STAGE/$FEEDBACK_DIRECTORY"
    rsync -a --exclude '/storage' --exclude '/hot' --exclude '/fonts-manifest.dev.json' --exclude '/cache/*.php' \
        "$FEEDBACK_PROJECT_ROOT/$FEEDBACK_DIRECTORY/" "$FEEDBACK_STAGE/$FEEDBACK_DIRECTORY/"
done

for FEEDBACK_FILE in artisan composer.json composer.lock README.md compose.yaml .env.docker.example; do
    cp "$FEEDBACK_PROJECT_ROOT/$FEEDBACK_FILE" "$FEEDBACK_STAGE/$FEEDBACK_FILE"
done
cp Dockerfile.dist "$FEEDBACK_STAGE/Dockerfile"
cp .dockerignore.dist "$FEEDBACK_STAGE/.dockerignore"
cp Caddyfile.example "$FEEDBACK_STAGE/Caddyfile.example"

mkdir -p "$FEEDBACK_STAGE/storage/app/public" "$FEEDBACK_STAGE/storage/app/private" \
    "$FEEDBACK_STAGE/storage/framework/cache/data" "$FEEDBACK_STAGE/storage/framework/sessions" \
    "$FEEDBACK_STAGE/storage/framework/views" "$FEEDBACK_STAGE/storage/logs" "$FEEDBACK_STAGE/bootstrap/cache"

composer install --working-dir="$FEEDBACK_STAGE" --no-dev --no-scripts --prefer-dist \
    --no-interaction --optimize-autoloader
(cd "$FEEDBACK_STAGE" && php artisan package:discover --no-interaction && php artisan filament:assets --no-interaction)

# Keep compiled assets portable: do not ship development files, runtime data or credentials.
test -f "$FEEDBACK_STAGE/public/build/manifest.json"
test -f "$FEEDBACK_STAGE/vendor/autoload.php"
test ! -e "$FEEDBACK_STAGE/.env"
test ! -e "$FEEDBACK_STAGE/.env.docker"
test ! -e "$FEEDBACK_STAGE/public/hot"
test ! -e "$FEEDBACK_STAGE/public/storage"

mkdir -p "$FEEDBACK_DIST_ROOT/feedback-service"
rsync -a --delete "$FEEDBACK_STAGE/" "$FEEDBACK_DIST_ROOT/feedback-service/"
tar -czf "$FEEDBACK_DIST_ROOT/feedback-service-dist.tar.gz" -C "$FEEDBACK_DIST_ROOT" feedback-service
(cd "$FEEDBACK_DIST_ROOT" && shasum -a 256 feedback-service-dist.tar.gz > SHA256SUMS)
printf 'Created: %s\n' "$FEEDBACK_DIST_ROOT/feedback-service-dist.tar.gz"
