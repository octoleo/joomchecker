#!/usr/bin/env bash
# Trigger indexing and verify that the tag resolves to the commit we released.
set +x
set -euo pipefail
: "${VERSION:?Missing version}" "${GITHUB_SHA:?Missing commit SHA}"
api=https://packagist.org
package=octoleo/joomchecker
repository=https://github.com/$package
info=$api/packages/$package.json
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
curl_args=(--disable --silent --show-error --proto '=https' --connect-timeout 10 --max-time 45)
fetch() {
    curl "${curl_args[@]}" --retry 2 -o "$work/metadata.json" -w '%{http_code}' "$info"
}
indexed() {
    jq -e --arg ref "$GITHUB_SHA" --arg v "$VERSION" '
        (.package.versions["v"+$v] // .package.versions[$v]) | .source.reference == $ref
    ' "$work/metadata.json" >/dev/null
}

case $(fetch) in
    200)
        if indexed; then echo "Packagist already indexes $GITHUB_SHA."; exit 0; fi
        operation=update-package ;;
    404) operation=create-package ;;
    *) echo 'Could not query Packagist.' >&2; exit 1 ;;
esac
if [[ -z ${PACKAGIST_USER:-} && -z ${PACKAGIST_TOKEN:-} ]]; then
    echo "::warning::Packagist has not indexed v$VERSION yet. Configure PACKAGIST_USER and PACKAGIST_TOKEN or register $repository with automatic updates."
    exit 0
fi
: "${PACKAGIST_USER:?Missing Packagist user}" "${PACKAGIST_TOKEN:?Missing Packagist token}"
printf 'Authorization: Bearer %s:%s\n' "$PACKAGIST_USER" "$PACKAGIST_TOKEN" |
    curl "${curl_args[@]}" --fail --header @- --header 'Content-Type: application/json' \
        --data "{\"repository\":\"$repository\"}" "$api/api/$operation" |
    jq -e '.status == "success"' >/dev/null
for delay in 3 5 10 20 30 60 60; do
    sleep "$delay"
    if [[ $(fetch) == 200 ]] && indexed; then
        echo "Packagist indexes $package v$VERSION at $GITHUB_SHA."
        exit 0
    fi
done
echo "Packagist has not indexed $GITHUB_SHA yet. Retry the sync after indexing." >&2
exit 1
