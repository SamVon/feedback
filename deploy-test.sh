#!/usr/bin/env bash
set -Eeuo pipefail

FEEDBACK_DEPLOY_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FEEDBACK_COMPOSE_DIR="${2:-$HOME/easygold-backend/docker}"
FEEDBACK_IMAGE="${1:-easy-gold-feedback:latest}"
FEEDBACK_COMPOSE=(docker compose --project-directory "$FEEDBACK_COMPOSE_DIR" -f "$FEEDBACK_COMPOSE_DIR/compose.yaml")
FEEDBACK_PREVIOUS_IMAGE=""
FEEDBACK_RUNNING_IMAGE=""
FEEDBACK_RECREATE_STARTED=false

feedback_deploy_failed() {
    local status=$?
    trap - ERR
    set +e
    printf '%s\n' 'Feedback deployment failed.' >&2
    if [[ -n "$FEEDBACK_PREVIOUS_IMAGE" ]]; then
        if docker image tag "$FEEDBACK_PREVIOUS_IMAGE" "$FEEDBACK_RUNNING_IMAGE"; then
            if [[ "$FEEDBACK_RECREATE_STARTED" == true ]]; then
                if ! "${FEEDBACK_COMPOSE[@]}" up -d --no-deps --no-build --pull never feedback; then
                    printf '%s\n' 'Could not restart the previous service. Inspect Compose logs immediately.' >&2
                fi
            fi
            printf '%s\n' 'Previous image reference restored. Verify service health.' >&2
        else
            printf '%s\n' 'Could not restore the previous image reference. Inspect Docker immediately.' >&2
        fi
    fi
    printf '%s\n' 'Check the deployment output. Applied database migrations require separate review.' >&2
    exit "$status"
}
trap feedback_deploy_failed ERR

cd "$FEEDBACK_DEPLOY_DIR"
for FEEDBACK_REQUIRED_FILE in app.tgz app.tgz.sha256; do
    if [[ ! -s "$FEEDBACK_REQUIRED_FILE" ]]; then
        printf 'Missing or empty file: %s/%s. Run make save and make upload first.\n' "$FEEDBACK_DEPLOY_DIR" "$FEEDBACK_REQUIRED_FILE" >&2
        exit 1
    fi
done
if [[ ! -f "$FEEDBACK_COMPOSE_DIR/compose.yaml" ]]; then
    printf 'Existing Compose file not found: %s/compose.yaml\n' "$FEEDBACK_COMPOSE_DIR" >&2
    exit 1
fi

command -v docker >/dev/null
docker compose version >/dev/null
command -v flock >/dev/null
exec 9> "$FEEDBACK_DEPLOY_DIR/.feedback-deploy.lock"
flock -n 9
"${FEEDBACK_COMPOSE[@]}" config --quiet
FEEDBACK_CONTAINER_ID="$("${FEEDBACK_COMPOSE[@]}" ps -q feedback)"
if [[ -z "$FEEDBACK_CONTAINER_ID" ]]; then
    printf '%s\n' 'The existing feedback service must be running before updating it.' >&2
    exit 1
fi
FEEDBACK_RUNNING_IMAGE="$(docker inspect --format '{{.Config.Image}}' "$FEEDBACK_CONTAINER_ID")"
if [[ "$FEEDBACK_RUNNING_IMAGE" == *@* ]]; then
    printf '%s\n' 'The Compose service uses an image digest. Update its image reference before using this tag-based deployment.' >&2
    exit 1
fi

sha256sum -c app.tgz.sha256
gzip -t app.tgz
FEEDBACK_PREVIOUS_IMAGE="$(docker inspect --format '{{.Image}}' "$FEEDBACK_CONTAINER_ID")"
docker image tag "$FEEDBACK_PREVIOUS_IMAGE" easy-gold-feedback:rollback
docker image load -i app.tgz

FEEDBACK_SERVER_ARCH="$(docker info --format '{{.Architecture}}')"
case "$FEEDBACK_SERVER_ARCH" in x86_64|amd64) FEEDBACK_SERVER_ARCH=amd64;; aarch64|arm64) FEEDBACK_SERVER_ARCH=arm64;; esac
FEEDBACK_IMAGE_ARCH="$(docker image inspect "$FEEDBACK_IMAGE" --format '{{.Architecture}}')"
if [[ "$FEEDBACK_SERVER_ARCH" != "$FEEDBACK_IMAGE_ARCH" ]]; then
    printf 'Image architecture %s does not match server %s.\n' "$FEEDBACK_IMAGE_ARCH" "$FEEDBACK_SERVER_ARCH" >&2
    false
fi

docker image tag "$FEEDBACK_IMAGE" "$FEEDBACK_RUNNING_IMAGE"
FEEDBACK_NEW_IMAGE="$(docker image inspect "$FEEDBACK_IMAGE" --format '{{.Id}}')"
"${FEEDBACK_COMPOSE[@]}" run --rm --no-deps feedback php artisan migrate --force --no-interaction
FEEDBACK_RECREATE_STARTED=true
"${FEEDBACK_COMPOSE[@]}" up -d --no-deps --no-build --pull never feedback

for FEEDBACK_ATTEMPT in {1..30}; do
    if "${FEEDBACK_COMPOSE[@]}" exec -T feedback php -r '
        ini_set("default_socket_timeout", "3");
        $body = @file_get_contents("http://127.0.0.1/up");
        exit($body !== false && str_contains($http_response_header[0] ?? "", "200") ? 0 : 1);
    '; then
        FEEDBACK_CONTAINER_ID="$("${FEEDBACK_COMPOSE[@]}" ps -q feedback)"
        test "$(docker inspect --format '{{.Image}}' "$FEEDBACK_CONTAINER_ID")" = "$FEEDBACK_NEW_IMAGE"
        "${FEEDBACK_COMPOSE[@]}" ps feedback
        printf '%s\n' 'Feedback deployment completed. Application health check passed.'
        exit 0
    fi
    sleep 1
done
printf '%s\n' 'Feedback application health check failed.' >&2
false
