# JoomChecker

Check Joomla extensions before shipping them. JoomChecker reads a ZIP, an extracted extension or a complete Joomla installation package. It checks the files without executing the extension, starting a browser, installing Joomla or contacting the JED.

The same PHP library powers the CLI, GitHub Action, reusable workflow, PHAR and Ubuntu package. It includes the 14 rule families from JED Checker 3.4.0, structural package validation and optional Joomla Component Builder checks.

[Install on Ubuntu](#ubuntu-with-apt) · [Install with Composer](#composer) · [Download the PHAR](docs/distribution.md#standalone-phar)

## GitHub Actions

Add this step after building your extension. The action writes a job summary, exposes step outputs and uploads the report even when a finding fails the build.

```yaml
- name: Check Joomla extensions
  id: checker
  uses: octoleo/joomchecker@v1
  with:
    source: 'dist/*.zip'
    profile: jcb
    fail-on: error
    sarif: true

- name: Read the report
  if: ${{ !cancelled() && steps.checker.outputs.report != '' }}
  env:
    REPORT: ${{ steps.checker.outputs.report }}
  run: jq '.status, .summary' "$REPORT"
```

Use `octoleo/joomchecker/.github/workflows/check.yml@v1` as a job to check a previous job's artifact or an earlier workflow run. The workflow also accepts manual dispatches. See the [workflow examples](docs/actions.md) for inputs, secrets, permissions and cross-repository downloads. For repeatable builds, pin the action to a reviewed commit SHA or a full release tag.

## Installation

### Ubuntu with APT

The [JoomChecker package on VDM](https://get.vastdevelopmentmethod.com/octoleo/-/packages/debian/joomchecker) supports Ubuntu **24.04 LTS** (`noble`) and **26.04 LTS** (`resolute`). If you already use the OctoLeo APT repository, reuse its entry and [skip to the install command](#install-joomchecker).

Even for a package marked `all`, use the native architecture shown by
`dpkg --print-architecture`. On amd64, check the OctoLeo entry in
`/etc/apt/sources.list.d/` to avoid requests for the `i386` index.
Keep the existing suite and keyring and use only one source.

- In the website’s `.sources` block, add `Architectures: amd64` above `Signed-By:` if missing.
- In `gitea.list`, put `arch=amd64` before `signed-by=` inside the brackets on the OctoLeo line.

#### Add the OctoLeo repository

Run this block once in Bash. It selects your Ubuntu release and checks the [signing key fingerprint](packaging/vdm-apt-fingerprint) before adding the source. You don't need Git or a checkout.

```bash
(
set -euo pipefail
. /etc/os-release
case "$ID/$VERSION_ID/$VERSION_CODENAME" in
    ubuntu/24.04/noble|ubuntu/26.04/resolute) ;;
    *) echo "JoomChecker requires Ubuntu 24.04 or 26.04 for APT." >&2; exit 1 ;;
esac

sudo apt update
sudo apt install -y ca-certificates curl gnupg
repo=https://get.vastdevelopmentmethod.com/api/packages/octoleo/debian
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
curl -fsSL --proto '=https' "$repo/repository.key" -o "$tmp/key.asc"
gpg --batch --homedir "$tmp" --dearmor -o "$tmp/key.gpg" "$tmp/key.asc"
fingerprint=$(gpg --batch --homedir "$tmp" --show-keys --with-colons "$tmp/key.gpg" |
    awk -F: '$1=="pub" {primary=1} $1=="fpr" && primary {print $10; primary=0}')
if [[ $fingerprint != D7AACCAC6EDB97EF1906EB46248D29AAC16BBD7F ]]; then
    echo "Unexpected OctoLeo signing key. Stopping." >&2
    exit 1
fi

sudo install -Dm644 "$tmp/key.gpg" /etc/apt/keyrings/vdm-octoleo.gpg
sudo tee /etc/apt/sources.list.d/vdm-octoleo.sources >/dev/null <<EOF
Types: deb
URIs: $repo
Suites: $VERSION_CODENAME
Components: main
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/vdm-octoleo.gpg
EOF
)
```

#### Install JoomChecker

```bash
sudo apt update &&
sudo apt install joomchecker &&
joomchecker --version
```

APT installs the PHP dependencies, manual page and Bash completion. Run `man joomchecker` for usage or see the [Ubuntu guide](docs/distribution.md#ubuntu) for verification, upgrades and troubleshooting.

### Composer

For an existing Composer project, install the CLI as a development dependency.

```bash
composer require --dev octoleo/joomchecker
vendor/bin/joomchecker --help
```

The [installation guide](docs/distribution.md) also covers global Composer installs, direct Git installs, standalone PHAR downloads, provenance verification and publishing.

## Command line

```bash
joomchecker check pkg_example.zip
joomchecker check ./mod_example ./plg_system_example --profile=strict
joomchecker check 'dist/*.zip' --profile=jcb --joomla=6 --php=8.4 \
    --output=report.json --summary=summary.md --sarif=results.sarif
```

Use `--recursive` to discover extensions in a repository tree. JoomChecker identifies the package manifest and checks related extensions together. Findings are grouped by extension and include package-relative paths. See [package handling and limits](docs/packages.md).

For an authenticated build service, supply the read-only download credential in `JOOMCHECKER_TOKEN` and explicitly set `JOOMCHECKER_TRUSTED_HOSTS`. Use `--report-url` for HTTPS JSON delivery or `--email` for a JSON attachment. Download, webhook and SMTP credentials are separate. See [transport and credentials](docs/transport.md).

## Check profiles

- `jed` runs the [JED rule families](docs/jed.md) and package integrity checks.
- `recommended` adds PHP syntax and Joomla web asset checks. This is the default.
- `strict` uses the recommended checks and fails on warnings or compatibility findings as well as errors.
- `jcb` adds [JCB Power, namespace and compiler checks](docs/rules.md). Recognising generated code never waives JED checks.
- `custom` enables all families and applies explicit rule overrides from a local JSON policy.

Use `--config=joomchecker.json` to load a policy. Only the checker options below are accepted. Command-line values take precedence over the file. Policy files do not control network destinations or load external code.

```json
{
  "profile": "custom",
  "joomla": "6",
  "php": "8.4",
  "deep": false,
  "recursive": true,
  "fail-on": "warning",
  "rules": {
    "jcb.placeholder": "error",
    "jcb.power.missing": "notice",
    "jed.INFO_XML": "off"
  }
}
```

Rule IDs are case-sensitive. A custom rule value of `off` omits its findings. The other supported overrides are `info`, `notice`, `warning` and `error`. Package integrity and execution failures cannot be suppressed. The optional `--deep` flag enables the additional JED JAMSS checks.

## PHP library

Install `octoleo/joomchecker` as a runtime dependency if the application itself calls the checker. Run this example from the repository after `composer install`.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Octoleo\JoomChecker\Checker;
use Octoleo\JoomChecker\Report\Renderer;

$report = (new Checker())->check(__DIR__ . '/tests/fixtures/mod_sample', [
    'profile' => 'jcb',
    'fail-on' => 'error',
]);

echo Renderer::json($report);
```

The library accepts one source or an array. It returns a report, leaving delivery and exit handling to the caller. Invalid policies raise `InvalidArgumentException`.

## Reading the report

The [JSON Schema](resources/report.schema.json) describes version 1.0. JSON goes to stdout by default. Use `--format=markdown` or `--format=sarif` to change the primary report. Diagnostics go to stderr. Webhooks and email always receive JSON.

- `status` is `passed`, `failed` or `incomplete`. A pass means the selected policy was met. JED approval, runtime behaviour and the provenance of a build require separate verification.
- `summary` counts top-level inputs, non-package extensions, findings by severity and incomplete checks.
- `packages[]` records each inspected source, the ZIP SHA-256 when available, its rules and its extension inventory. A package manifest is represented alongside its children. Unassigned findings stay on the container.
- `errors[]` records input or execution failures separately from policy findings. Successfully scanned inputs remain available when another input fails.
- `--fail-on=error` is the default except in strict mode. `warning` also includes compatibility findings. `notice` includes those and notices. `never` keeps findings visible without failing the job. Incomplete scans always return a failure.

Exit codes are `0` for pass, `1` for a policy failure, `2` for invalid arguments or configuration, `3` for input or extraction failure, `4` for incomplete analysis and `5` for failed report delivery. When multiple failures occur, execution and input failures take priority over delivery and policy. Delivery failure leaves the scan result intact.

## Development

```bash
composer install
composer test
bash tools/jed-test.sh
bash tools/build.sh
```

The first test suite runs locally, including loopback TLS and SMTP checks. The second runs the original JED fixtures against both implementations. A [weekly monitor](.github/workflows/upstream.yml) proposes changes for review when Joomla's sources, tests, data or submission checklist change. See [maintaining the JED rules](docs/jed.md).

JoomChecker is distributed under [GPL-3.0-or-later](LICENSE). See [upstream notices](resources/jed/LICENSE). JoomChecker is an independent OctoLeo project.
