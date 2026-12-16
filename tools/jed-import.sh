#!/usr/bin/env bash
# Refresh reviewed static data only. Keep the executable adapters under source control.
set -euo pipefail
cd "$(dirname "$0")/.."
export LC_ALL=C
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# Allow an offline mirror containing the same versioned paths and archive.
mirror=${1:-}
fetch() {
    if [[ -n $mirror ]]; then
        cp -- "$mirror/$1" "$2"
    else
        curl --fail --silent --show-error --retry 3 --max-time 60 --proto '=https' "$3" -o "$2"
    fi
}
fetch upstream.tar.gz "$work/upstream.tar.gz" https://codeload.github.com/joomla-extensions/jedchecker/tar.gz/refs/tags/3.4.0
echo "5aadea3121fc04808c53a2f6928cec940be7f029650605cb14d7ef25ece39bc1  $work/upstream.tar.gz" | sha256sum -c
tar -xzf "$work/upstream.tar.gz" --strip-components=1 -C "$work"
src=$work/src/administrator
data=$src/components/com_jedchecker/src/Rule/Rules/data
# Normalize the extra blank line in upstream's legacy aliases file.
sed -i '${/^$/d;}' "$data/framework_legacy_aliases.ini"

for release in 4.4.14 5.4.0 6.0.0; do
    major=${release%%.*}
    for file in {,administrator/}language/en-GB/{joomla,lib_joomla}.ini; do
        fetch "$release/$file" "$work/strings.ini" \
            "https://raw.githubusercontent.com/joomla/joomla-cms/$release/$file"
        sed -n 's/^\([A-Z][A-Z_0-9]*\)=.*$/\1/p' "$work/strings.ini"
    done | sort -u > "$work/joomla-$major.txt"
done

# Pin the sorted key sets so a mutated or incomplete translation cannot silently ship.
(
    cd "$work"
    sha256sum --check <<'SUMS'
234cf6074aad3b3a225829aecb2aea2afdbc2fb895e4640029b390126b553422  joomla-4.txt
ae6366f3123e6dc3133a8dae14b3b81212199a47943e6fb2dc3ab50d9531bc0e  joomla-5.txt
894078b3298ca54c32cadd6674829d827df25d85479730d672c7e91a4c60d628  joomla-6.txt
SUMS
)
cp -R "$data/." resources/jed/data/
cp "$src/language/en-GB/en-GB.com_jedchecker.ini" resources/jed/en-GB.ini
cp "$work"/joomla-*.txt resources/jed/
