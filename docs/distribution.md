# Installing and releasing JoomChecker

## Ubuntu

VDM publishes [JoomChecker](https://get.vastdevelopmentmethod.com/octoleo/-/packages/debian/joomchecker/versions) in the shared OctoLeo APT repository. Both Ubuntu releases use the same architecture-independent package (`all`).

| Ubuntu release | APT suite | Component |
| --- | --- | --- |
| 24.04 LTS | `noble` | `main` |
| 26.04 LTS | `resolute` | `main` |

### Set up the repository once

If you already added OctoLeo through the [VDM setup guide](https://get.vastdevelopmentmethod.com/explore/organizations?view=install&owner=octoleo&format=debian&package=joomchecker) or another OctoLeo package, [skip to installation](#install-and-verify). Adding the same repository twice with different keyring paths can cause a `Signed-By` conflict.

On a **fresh Ubuntu machine**, [run the Bash commands in the README](../README.md#add-the-octoleo-repository). They select the suite automatically and verify the key before installing it.

If you have a **trusted source checkout**, you can use the [setup script](../packaging/configure-vdm-apt.sh) instead. Run these commands from the project root.

```bash
sudo apt-get update
sudo apt-get install -y ca-certificates curl gnupg
sudo bash packaging/configure-vdm-apt.sh
```

Both methods create `/etc/apt/sources.list.d/vdm-octoleo.sources`. Its `Signed-By` field points to `/etc/apt/keyrings/vdm-octoleo.gpg`. The website uses different filenames for the same repository.

To inspect the public key yourself, run the following with `curl` and GnuPG installed. The [primary fingerprint](../packaging/vdm-apt-fingerprint) must match `D7AA CCAC 6EDB 97EF 1906 EB46 248D 29AA C16B BD7F`. Stop if it differs.

```bash
curl -fsSL --proto '=https' https://get.vastdevelopmentmethod.com/api/packages/octoleo/debian/repository.key |
    gpg --show-keys --fingerprint
```

### Install and verify

```bash
sudo apt update &&
apt-cache policy joomchecker
```

Look for a candidate version from `https://get.vastdevelopmentmethod.com/api/packages/octoleo/debian` with `noble/main` or `resolute/main`. Then install the package and check the CLI.

```bash
sudo apt install joomchecker &&
joomchecker --version &&
man joomchecker
```

APT installs PHP CLI and the required extensions. The package includes Bash completion and a manual page. If you disabled recommended packages, install `bash-completion` and `man-db` to use them.

### Updates and removal

- To upgrade JoomChecker, run `sudo apt update && sudo apt install --only-upgrade joomchecker`.
- To install a specific version, check `apt-cache madison joomchecker` first. For example, `sudo apt install joomchecker=1.0.0` installs [version 1.0.0](https://get.vastdevelopmentmethod.com/octoleo/-/packages/debian/joomchecker/1.0.0) while it is available.
- To remove JoomChecker, run `sudo apt purge joomchecker`. The shared repository and user reports remain available.

### Troubleshooting

If APT skips `main/binary-i386/Packages`, cannot locate the package or reports conflicting `Signed-By` values, find the configured sources.

```bash
grep -nHF 'get.vastdevelopmentmethod.com/api/packages/octoleo/debian' \
    /etc/apt/sources.list /etc/apt/sources.list.d/*.{list,sources} 2>/dev/null
```

For the `i386` notice, check `dpkg --print-architecture`. On amd64, set `Architectures: amd64` in the OctoLeo `.sources` entry. In an older `gitea.list`, add `arch=amd64` before `signed-by=` inside the brackets on the OctoLeo line. APT still fetches architecture-independent packages. Other repositories keep their own architecture settings.

Keep one active entry for your Ubuntu suite and `main`. Disable only the duplicate entry if you used more than one setup method. For a signature error, check the fingerprint and the keyring path in `Signed-By`. Run `sudo apt update` again and resolve any errors before installing.

## Composer

Install the CLI from [Packagist](https://packagist.org/packages/octoleo/joomchecker) globally or add it to a development project.

```bash
composer global require octoleo/joomchecker
"$(composer global config bin-dir --absolute)/joomchecker" --version
```

```bash
composer require --dev octoleo/joomchecker
vendor/bin/joomchecker --version
```

Use a regular production dependency when your application calls the PHP library at runtime. To try the development branch, Composer can read the public Git repository directly.

```bash
composer config repositories.joomchecker vcs https://github.com/octoleo/joomchecker
composer require --dev octoleo/joomchecker:dev-main
```

## Standalone PHAR

The archive bundles the runtime Composer dependencies. Install PHP 8.2 or later in the 8.x series with cURL, DOM, fileinfo, mbstring, OpenSSL, Phar, SimpleXML, tokenizer and ZIP. Run the following commands with the GitHub CLI to obtain the latest verified release.

```bash
gh release download --repo octoleo/joomchecker --pattern joomchecker.phar --pattern SHA256SUMS
sha256sum --ignore-missing --check SHA256SUMS
gh attestation verify joomchecker.phar --repo octoleo/joomchecker \
    --signer-workflow octoleo/joomchecker/.github/workflows/release.yml
php joomchecker.phar --version
```

## Local builds

Run `bash tools/build.sh` from a checkout with PHP, Composer 2, Bash, GNU coreutils, gzip and dpkg installed. The script stages locked production dependencies separately from the development installation, disables Composer plugins and scripts, and produces three files under `dist/`.

- `joomchecker.phar` contains the executable and bundled rules.
- `joomchecker_VERSION_all.deb` installs the same PHAR through APT.
- `SHA256SUMS` covers both files.

Use `COMPOSER_BINARY` to select a Composer executable. The Debian package uses the checkout commit time unless `SOURCE_DATE_EPOCH` is supplied.

On a disposable Ubuntu VM with passwordless sudo, run the package smoke test after refreshing APT.

```bash
bash packaging/test-package.sh "dist/joomchecker_$(cat VERSION)_all.deb"
```

The test installs the package, checks the manual and completion registration, inspects a Joomla module as the current user, then purges the package.

## Publishing a release

1. Set the stable version in `VERSION` as `MAJOR.MINOR.PATCH`. Commit the matching Composer lockfile. Prepare the release environments before merging.
2. Configure the GitHub environment `vdm-packages` with variable `VDM_PACKAGES_USER` and secret `VDM_PACKAGES_TOKEN`. The default registry is `https://get.vastdevelopmentmethod.com`. Set the repository variable `VDM_PACKAGES_URL` only when using another trusted origin for the same signed feed.
3. For Composer, register the GitHub repository on Packagist with automatic updates, or configure the GitHub environment `packagist` with variable `PACKAGIST_USER` and secret `PACKAGIST_TOKEN`. [First registration via the API](https://packagist.org/apidoc#create-package) requires a main token. A safe token is enough for subsequent updates. Prefer one-time registration on Packagist and a safe token for CI.
4. Merge the reviewed changes into `main`. Any push to `main` that changes `VERSION` starts **Publish JoomChecker**. You can also dispatch the workflow manually on `main` to retry it. Limit release environment access to trusted releases.

The release workflow runs the test workflow, attests both artifacts and verifies their provenance. It publishes the tested Debian package to the Noble and Resolute suites and compares anonymous downloads byte for byte. Fresh runners verify the signed APT index and installation on both releases before the GitHub release is created. Each release advances the major Action branch, such as `v1`, by fast-forward only. This keeps `octoleo/joomchecker@v1` available without creating a second tag that Composer would interpret as `v1.0.0`.

Packagist synchronization runs after the GitHub release. It checks the published source commit and, when credentials are configured, requests registration or reindexing and waits for that commit to appear. If a hook has not indexed the release yet and no credentials are set, the job posts a warning. Confirm the version on Packagist before announcing Composer availability.

If a retry finds different bytes at the same APT version, publishing stops. Use a new version for changed builds. Rerun failed jobs on the original commit to resume a partial release.
