#!/usr/bin/env bash
# Runs on a disposable Ubuntu VM with passwordless sudo.
set -euo pipefail
export LC_ALL=C
[[ $# == 1 ]] || { echo "Usage: $0 DEB_OR_PACKAGE=VERSION" >&2; exit 2; }
cd -- "$(dirname -- "$0")/.."
version=$(<VERSION)
if dpkg-query -W joomchecker &>/dev/null; then
    echo 'Use a clean test machine without JoomChecker installed.' >&2
    exit 1
fi
if [[ $1 == "joomchecker=$version" ]]; then
    package=$1
else
    package=$(realpath "$1")
    [[ $(dpkg-deb -f "$package" Package) == joomchecker ]]
    [[ $(dpkg-deb -f "$package" Version) == "$version" ]]
    [[ $(dpkg-deb -f "$package" Architecture) == all ]]
fi

work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
sudo apt-get install -qy "$package" bash-completion man-db jq
[[ $(dpkg-query -W -f='${Version}' joomchecker) == "$version" ]]
[[ $(command -v joomchecker) == /usr/bin/joomchecker ]]
cp -R tests/fixtures/mod_sample "$work/"
cd "$work"
joomchecker --version | grep -F "$version"
joomchecker check --help | grep -F -- '--profile'
MANPAGER=cat MANWIDTH=100 man joomchecker | grep -F 'Joomla'
bash -ec 'source /usr/share/bash-completion/completions/joomchecker; complete -p joomchecker'

joomchecker check mod_sample --profile=jcb --format=json > report.json
jq -e '.status == "passed" and .summary.extensions == 1 and (.packages[0].rules | length >= 14)' report.json

sudo apt-get purge -qy joomchecker
for path in /usr/bin/joomchecker /usr/share/joomchecker /usr/share/man/man1/joomchecker.1.gz \
    /usr/share/bash-completion/completions/joomchecker; do
    [[ ! -e $path ]]
done
test -s report.json
