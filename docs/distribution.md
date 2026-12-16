# Installing and releasing JoomChecker

## Ubuntu

Ubuntu 24.04 Noble and 26.04 Resolute share one architecture-independent Debian package. If your machine already uses the signed OctoLeo feed, run `sudo apt update` and `sudo apt install joomchecker`.

On a new machine, run these commands from a trusted checkout of the release.

```bash
sudo apt-get update
sudo apt-get install -y ca-certificates curl gnupg
sudo bash packaging/configure-vdm-apt.sh
sudo apt-get update
sudo apt-get install -y joomchecker
joomchecker --version
man joomchecker
```

The setup script checks the registry key against `packaging/vdm-apt-fingerprint` and limits trust to the OctoLeo source in `/etc/apt/sources.list.d/vdm-octoleo.sources`. APT verifies the signed repository metadata and installs the required PHP packages. The package includes the CLI, manual page and Bash completion.

Remove the checker with `sudo apt purge joomchecker`. The shared feed and user reports remain available.

## Composer

After the first release is indexed on [Packagist](https://packagist.org/packages/octoleo/joomchecker), install the CLI globally or add it to a development project.

```bash
composer global require octoleo/joomchecker
"$(composer global config bin-dir --absolute)/joomchecker" --version
```

```bash
composer require --dev octoleo/joomchecker
vendor/bin/joomchecker --version
```

Use a regular production dependency when your application calls the PHP library at runtime. Before Packagist registration, Composer can read the public Git repository directly.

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
