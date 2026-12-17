#!/usr/bin/env bash
# Run on the FreshRSS host after configuring the account allowlist.
set -euo pipefail

container=linuxserver-freshrss-app-1
app=/DATA/AppData/freshrss
extensions=$app/config/www/freshrss/extensions
installed=$extensions/xExtension-ArticleTopics
backups=$app/article-topics-backups
root=/app/www

fail() { printf 'Article Topics update: %s\n' "$*" >&2; exit 1; }

check_only=false
if [[ "${1:-}" == --check ]]; then
    check_only=true
    shift
fi
[[ $# == 2 ]] || fail "Usage: sudo bash $0 [--check] TAG CHECKOUT"
tag=$1
checkout=$2
[[ $tag =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[a-zA-Z0-9]+(\.[a-zA-Z0-9]+)*)?$ ]] || fail 'Expected a version tag such as v0.2.2-rc.1.'
[[ $EUID == 0 ]] || fail 'Run this command with sudo.'
[[ -d $installed && ! -L $installed && -f $installed/metadata.json ]] || fail "Missing installed extension at $installed."

git_owner() {
    if [[ -n "${SUDO_USER:-}" && "$SUDO_USER" != root ]]; then
        sudo -u "$SUDO_USER" -H git -C "$checkout" "$@"
    else
        git -C "$checkout" "$@"
    fi
}
[[ $(git_owner remote get-url origin) == git@github.com:pupontech/rss-sorting.git ]] ||
    fail 'The checkout must use the SSH origin for pupontech/rss-sorting.'

umask 077
install -d -m 700 "$backups"
exec 9>"$backups/update.lock"
flock -n 9 || fail 'Another extension update is in progress.'
[[ $(docker inspect --format '{{.State.Running}}' "$container") == true ]] || fail 'FreshRSS must be running.'
docker exec "$container" php -r '
    $config = require "/app/www/data/config.php";
    exit(($config["extensions"]["ArticleTopics"]["allowed_users"] ?? null) === ["ay"] ? 0 : 1);
' || fail 'Set the FreshRSS system configuration allowed_users to ["ay"] before updating.'

ref=refs/tags/$tag
git_owner fetch --no-tags origin "$ref:$ref"
commit=$(git_owner rev-parse --verify "$ref^{commit}")
stage=$(mktemp -d "$extensions/.article-topics-update.XXXXXX")
backup=
stopped=false
swapped=false
cleanup() {
    local status=$?
    if (( status != 0 )) && $stopped; then
        if $swapped; then
            docker stop "$container" >/dev/null 2>&1 || true
            if [[ -e $installed ]] && ! mv -T -- "$installed" "$stage/failed-install"; then
                printf 'Rollback blocked. Previous code is at %s and %s.\n' "$stage/previous" "$backup" >&2
                exit "$status"
            fi
            if ! mv -T -- "$stage/previous" "$installed"; then
                printf 'Rollback failed. Previous code is at %s and %s.\n' "$stage/previous" "$backup" >&2
                exit "$status"
            fi
        fi
        docker start "$container" >/dev/null || printf 'FreshRSS requires a manual restart.\n' >&2
    fi
    if [[ $stage == "$extensions"/.article-topics-update.* && -d $stage ]]; then
        # Only remove the private staging directory created by this invocation.
        rm -rf -- "$stage"
    fi
    exit "$status"
}
trap cleanup EXIT

git_owner archive "$commit" xExtension-ArticleTopics | tar -x -C "$stage"
candidate=$stage/xExtension-ArticleTopics
git_owner show "$commit:LICENSE" > "$candidate/LICENSE"
git_owner show "$commit:scripts/NOTICE.txt" > "$candidate/NOTICE.txt"
docker exec -i "$container" php -r '
    $metadata = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    exit(($metadata["version"] ?? "") === $argv[1] ? 0 : 1);
' "${tag#v}" < "$candidate/metadata.json" || fail 'The extension version does not match the tag.'

while IFS= read -r -d '' file; do
    docker exec -i "$container" php -l < "$file" >/dev/null || fail "PHP lint failed for ${file#"$candidate/"}."
done < <(find "$candidate" -type f \( -name '*.php' -o -name '*.phtml' \) -print0)
printf 'Verified %s (%s).\n' "$tag" "$commit"
if $check_only; then exit 0; fi

backup=$(mktemp -d "$backups/$tag.XXXXXX")/xExtension-ArticleTopics
chown -R --reference="$installed" "$candidate"
find "$candidate" -type d -exec chmod 755 {} +
find "$candidate" -type f -exec chmod 644 {} +
stopped=true
docker stop "$container" >/dev/null
cp -a -- "$installed" "$backup"
mv -T -- "$installed" "$stage/previous"
swapped=true
mv -T -- "$candidate" "$installed"
docker start "$container" >/dev/null

for ((attempt = 0; attempt < 30; attempt++)); do
    if cron=$(docker exec "$container" crontab -l -u abc 2>/dev/null) &&
        grep -Fq '/app/www/app/actualize_script.php' <<< "$cron" &&
        grep -Fq 'cli/classify.php --user=ay' <<< "$cron" &&
        grep -Fq 'cli/backfill.php --user=ay --next' <<< "$cron" &&
        docker exec -u abc -e ARTICLETOPICS_FRESHRSS_ROOT="$root" "$container" php -r '
            foreach (["classify", "backfill"] as $worker) {
                if (!is_readable("/app/www/extensions/xExtension-ArticleTopics/cli/$worker.php")) { exit(1); }
            }
        '; then
        printf 'Installed %s. Previous code backed up at %s.\n' "$tag" "$backup"
        exit 0
    fi
    sleep 2
done
fail 'FreshRSS did not reload its feed refresh and Article Topics jobs. Restoring the previous extension.'
