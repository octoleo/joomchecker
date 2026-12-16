#!/usr/bin/env bash
# Build the release files in a temporary tree, leaving the development vendor intact.
set -euo pipefail
umask 022
export LC_ALL=C
cd -- "$(dirname -- "$0")/.."
version=$(<VERSION)
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo 'Expected MAJOR.MINOR.PATCH in VERSION.' >&2; exit 1; }
export SOURCE_DATE_EPOCH=${SOURCE_DATE_EPOCH:-$(git log -1 --format=%ct 2>/dev/null || echo 0)}
[[ $SOURCE_DATE_EPOCH =~ ^[0-9]+$ ]] || { echo 'Invalid SOURCE_DATE_EPOCH.' >&2; exit 1; }

mkdir -p dist
work=$(mktemp -d dist/.joomchecker-XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
app=$work/app
mkdir "$app"
cp -R bin src resources composer.json composer.lock VERSION LICENSE "$app/"
unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR
export COMPOSER_ROOT_VERSION="$version"
"${COMPOSER_BINARY:-composer}" install --working-dir="$app" --no-dev --no-interaction \
    --prefer-dist --optimize-autoloader --no-scripts --no-plugins --no-progress
php -d phar.readonly=0 tools/build-phar.php "$app" "$work/joomchecker.phar"
php "$work/joomchecker.phar" --version | grep -F "$version"

root=$work/package
install -Dm755 packaging/joomchecker "$root/usr/bin/joomchecker"
install -Dm644 "$work/joomchecker.phar" "$root/usr/share/joomchecker/joomchecker.phar"
install -Dm644 packaging/joomchecker.bash "$root/usr/share/bash-completion/completions/joomchecker"
install -dm755 "$root/usr/share/man/man1" "$root/usr/share/doc/joomchecker" "$root/DEBIAN"
gzip -n -9 -c packaging/joomchecker.1 > "$root/usr/share/man/man1/joomchecker.1.gz"
gzip -n -9 -c README.md > "$root/usr/share/doc/joomchecker/README.md.gz"
{
    cat LICENSE packaging/LICENSE
    find "$app/vendor" "$app/resources" -type f \( -iname 'license*' -o -iname 'copying*' \) \
        -print0 | sort -z | while IFS= read -r -d '' license; do
        printf '\n%s\n' "${license#"$app"/}"
        cat "$license"
    done
} > "$root/usr/share/doc/joomchecker/copyright"
{
    printf 'Version: %s\n' "$version"
    printf 'Installed-Size: %s\n' "$(find "$root/usr" -printf '%y %s\n' |
        awk '{n += ($1 == "f" ? int(($2 + 1023) / 1024) : 1)} END {print n}')"
    cat packaging/control
} > "$root/DEBIAN/control"
(cd "$root" && find usr -type f -print0 | sort -z | xargs -0 md5sum) > "$root/DEBIAN/md5sums"
find "$root" -exec touch -h -d "@$SOURCE_DATE_EPOCH" {} +
deb="joomchecker_${version}_all.deb"
dpkg-deb --root-owner-group -Zxz -z6 --threads-max=1 --build "$root" "$work/$deb"
(cd "$work" && sha256sum joomchecker.phar "$deb" > SHA256SUMS)
mv -- "$work/$deb" "$work/joomchecker.phar" "$work/SHA256SUMS" dist/
(cd dist && sha256sum --check SHA256SUMS)
