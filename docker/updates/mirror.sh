#!/bin/sh
# Mirrors the desktop app's latest GitHub release into /updates, which the app container serves at /updates/
# (feedback item 7, D-055). Every few minutes: read the latest release (never a draft or a prerelease: GitHub's
# "latest" excludes both), and when its tag is new, download its latest.json and every installer that file names,
# check each against the release's size and SHA-256, point the file's URLs at this server, and publish latest.json
# last, so the app never reads a latest.json whose installer is not here yet. The installers' signatures are
# checked by the app itself (the Tauri updater's public key), not here.
#
# Settings (compose.yaml):
#   DESKTOP_RELEASES_REPO     owner/name of the desktop app's repository; unset: nothing is mirrored
#   DESKTOP_RELEASES_TOKEN    a read-only token, for a private repository or a higher rate limit (optional)
#   UPDATES_BASE_URL          the address latest.json names its installers under; default: $APP_URL/updates
#   UPDATES_INTERVAL_SECONDS  default 300
#   GITHUB_API_URL            default https://api.github.com (the tests point it elsewhere)
set -u

REPO="${DESKTOP_RELEASES_REPO:-}"
TOKEN="${DESKTOP_RELEASES_TOKEN:-}"
DEST="${UPDATES_DIR:-/updates}"
BASE="${UPDATES_BASE_URL:-${APP_URL:-}/updates}"
BASE="${BASE%/}"
API="${GITHUB_API_URL:-https://api.github.com}"
EVERY="${UPDATES_INTERVAL_SECONDS:-300}"

log() { echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) updates: $*"; }

# fetch URL FILE [ACCEPT]: GitHub's API, with the token when there is one.
fetch() {
    if [ -n "$TOKEN" ]; then
        curl -fsSL --retry 3 --max-time 900 -H "Authorization: Bearer $TOKEN" \
            -H "Accept: ${3:-application/vnd.github+json}" -H "X-GitHub-Api-Version: 2022-11-28" -o "$2" "$1"
    else
        curl -fsSL --retry 3 --max-time 900 \
            -H "Accept: ${3:-application/vnd.github+json}" -H "X-GitHub-Api-Version: 2022-11-28" -o "$2" "$1"
    fi
}

# once WORK: mirror the latest release if it is new. Returns non-zero, leaving /updates as it was, on any doubt.
once() {
    work="$1"
    release="$work/release.json"

    fetch "$API/repos/$REPO/releases/latest" "$release" || { log "cannot read the latest release of $REPO"; return 1; }
    tag=$(jq -r '.tag_name // empty' "$release")
    [ -n "$tag" ] || { log "the latest release has no tag"; return 1; }

    if [ -f "$DEST/.tag" ] && [ "$(cat "$DEST/.tag")" = "$tag" ] && [ -f "$DEST/latest.json" ]; then
        return 0
    fi

    manifest=$(jq -r '.assets[] | select(.name == "latest.json") | .url' "$release")
    [ -n "$manifest" ] || { log "$tag has no latest.json"; return 1; }
    fetch "$manifest" "$work/latest.json" application/octet-stream || { log "cannot download latest.json of $tag"; return 1; }
    jq -e '(.version | type == "string") and (.platforms | type == "object") and (.platforms | length > 0)' "$work/latest.json" >/dev/null \
        || { log "latest.json of $tag is not an updater manifest"; return 1; }

    names=$(jq -r '.platforms[].url | split("?")[0] | split("/") | last' "$work/latest.json" | sort -u)

    for name in $names; do
        case "$name" in */* | .* | "" | latest.json) log "refusing the file name «$name»"; return 1 ;; esac

        asset=$(jq -c --arg n "$name" '.assets[] | select(.name == $n) | {url, size, digest}' "$release")
        [ -n "$asset" ] || { log "$tag names $name, which the release does not have"; return 1; }

        fetch "$(echo "$asset" | jq -r .url)" "$work/$name" application/octet-stream || { log "cannot download $name"; return 1; }

        size=$(wc -c < "$work/$name" | tr -d ' ')
        [ "$size" = "$(echo "$asset" | jq -r .size)" ] || { log "$name: $size bytes, the release says otherwise"; return 1; }

        digest=$(echo "$asset" | jq -r '.digest // empty')
        case "$digest" in
            sha256:*)
                [ "$(sha256sum "$work/$name" | cut -d' ' -f1)" = "${digest#sha256:}" ] || { log "$name: SHA-256 differs from the release's"; return 1; }
                ;;
        esac
    done

    if [ -n "${BASE%/updates}" ]; then
        jq --arg base "$BASE" '.platforms |= with_entries(.value.url = ($base + "/" + (.value.url | split("?")[0] | split("/") | last)))' \
            "$work/latest.json" > "$work/latest.rewritten" && mv "$work/latest.rewritten" "$work/latest.json" || return 1
    fi

    # The installers first, each renamed into place; latest.json last.
    for name in $names; do
        cp "$work/$name" "$DEST/.$name.part" && chmod 0644 "$DEST/.$name.part" && mv "$DEST/.$name.part" "$DEST/$name" || return 1
    done

    cp "$work/latest.json" "$DEST/.latest.json.part" && chmod 0644 "$DEST/.latest.json.part" && mv "$DEST/.latest.json.part" "$DEST/latest.json" || return 1
    echo "$tag" > "$DEST/.tag"

    # Installers of earlier releases go a day later: a PC may still be downloading the one it read before.
    for old in "$DEST"/*; do
        [ -f "$old" ] || continue
        base=$(basename "$old")
        [ "$base" = latest.json ] && continue
        echo "$names" | grep -qxF "$base" && continue
        [ -n "$(find "$old" -mtime +0 2>/dev/null)" ] && rm -f "$old"
    done

    log "published $tag: $(echo "$names" | tr '\n' ' ')"
}

if [ -z "$REPO" ]; then
    log "DESKTOP_RELEASES_REPO is not set: nothing to mirror"
    exec sleep 2147483647
fi

mkdir -p "$DEST"

while :; do
    work=$(mktemp -d)
    once "$work" || log "nothing changed; trying again in ${EVERY}s"
    rm -rf "$work"
    [ "${UPDATES_ONCE:-0}" = 1 ] && exit 0
    sleep "$EVERY"
done
