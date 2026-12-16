#!/usr/bin/env bash
# Emit a deterministic upstream snapshot for review. Never update executable rules here.
set -euo pipefail
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

github() {
    local headers=()
    if [[ -n ${GH_TOKEN:-} ]]; then
        headers=(-H "Authorization: Bearer $GH_TOKEN")
    fi
    curl --fail --silent --show-error --retry 2 --max-time 30 "${headers[@]}" \
        "https://api.github.com/repos/joomla-extensions/jedchecker/$1"
}

release=$(github releases/latest | jq -er '.tag_name | select(test("^v?[0-9]+\\.[0-9]+\\.[0-9]+$"))')
for ref in "$release" develop; do
    github "git/trees/$ref?recursive=1" | jq -e '
        if .truncated then error("Incomplete GitHub tree") else . end
        | [.tree[] | select(.type == "blob") | .path |= sub("^src/administrator/components/com_jedchecker/src/"; "")
        | select(.path | test("^(Rule/|Api/|Report/|Helper/|tests/unit/|src/administrator/language/en-GB/)"))]
        | if length < 10 then error("No JED sources found") else . end
        | map({key:.path, value:.sha}) | from_entries
    ' > "$work/$ref.json"
done

# Only compare article text. Timestamps, navigation and unrelated markup can change daily.
curl -fsSL --proto '=https' --proto-redir '=https' --max-time 45 --retry 2 \
    https://extensions.joomla.org/support/knowledgebase/submission-requirements/jed-entries-checklists/ \
    -o "$work/checklist.html"
# shellcheck disable=SC2016 # This is PHP source, not a shell expression.
digest=$(php -r '
    $dom = new DOMDocument();
    if (!$dom->loadHTMLFile($argv[1], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new RuntimeException("JED checklist could not be read");
    }
    $content = (new DOMXPath($dom))->query("//div[contains(@class, \"com-content-article__body\")]")->item(0);
    $text = trim(preg_replace("/\s+/", " ", $content?->textContent ?? ""));
    if (strlen($text) < 1000) {
        throw new RuntimeException("JED checklist content missing");
    }
    echo hash("sha256", $text);
' "$work/checklist.html")

jq -S -n --arg release "$release" --arg digest "$digest" \
    --slurpfile stable "$work/$release.json" --slurpfile dev "$work/develop.json" '
    {
        release: $release, checklist_sha256: $digest, published: $stable[0],
        develop_changes: (($stable[0] + $dev[0]) | keys
            | map(select($stable[0][.] != $dev[0][.]) | {key: ., value: ($dev[0][.] // "deleted")})
            | from_entries)
    }'
