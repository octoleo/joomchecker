# JoomChecker in GitHub Actions

Use the composite action for a step in an existing job. Use the reusable workflow to run checks in a separate GitHub.com job. Both produce a job summary and a downloadable artifact called `joomchecker-report` by default. The examples target the published `v1` major release. Pin a reviewed commit SHA for a fully reproducible source revision.

## Scan a build and read the results

Place this step after your build. For source trees, use `actions/checkout` first. A quoted glob remains one argument and JoomChecker resolves the matching files. A package ZIP can contain multiple Joomla extensions.

```yaml
- name: Check every extension
  id: quality
  uses: octoleo/joomchecker@v1
  with:
    source: 'dist/*.zip'
    profile: jcb
    fail-on: error
    sarif: true

- name: Inspect the report even on a failed check
  if: ${{ !cancelled() && steps.quality.outputs.report != '' }}
  env:
    REPORT: ${{ steps.quality.outputs.report }}
  run: jq '.status, .summary' "$REPORT"
```

On Linux runners the action sets up PHP 8.4 and Composer by default. Set `setup-php: false` to keep a compatible existing runtime. The `php` input selects the analysis target independently. The official release tags and major alias use the release PHAR and verify it against the release SHA256SUMS. Checksum mismatches stop the job. If the assets are unavailable, the action falls back to the source install. Local actions, branch refs and commit pins install the locked production dependencies in the runner temporary directory. The caller's dependencies are never changed.

The action accepts one `source` or one `artifact`. Omit both to scan the current directory. For directories containing nested builds, enable `recursive`. Set `working-directory` to resolve relative inputs and configuration from a subdirectory. Set `config` to the path of a JSON policy, and use `profile`, `fail-on`, `joomla` or `php` to override individual settings. Set `deep` to enable JED deep scanning.

## Check an artifact from a previous job

```yaml
jobs:
  build:
    runs-on: ubuntu-24.04
    steps:
      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1
        with:
          persist-credentials: false
      - run: bash tools/build.sh
      - uses: actions/upload-artifact@cf430e030ddbb5b0abf93d22962f4752f3646cd9 # v7.0.2
        with:
          name: extensions
          path: dist/*.zip
          if-no-files-found: error

  quality:
    needs: build
    permissions:
      contents: read
      actions: read
    uses: octoleo/joomchecker/.github/workflows/check.yml@v1
    with:
      artifact: extensions
      recursive: true
      profile: recommended
      sarif: true

  report:
    needs: quality
    if: ${{ !cancelled() && needs.quality.outputs.artifact-id != '' }}
    runs-on: ubuntu-24.04
    steps:
      - uses: actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333 # v8.0.2
        with:
          artifact-ids: ${{ needs.quality.outputs.artifact-id }}
          merge-multiple: true
          path: reports
      - run: jq '.summary' reports/joomchecker-report.json
```

The build job assumes your repository builds ZIPs into `dist/` with `tools/build.sh`. You can instead point the quality job at an existing artifact. For another workflow run, pass `run-id` as a string along with `artifact`. When handling a `workflow_run` event, take the ID from `github.event.workflow_run.id`. To read another repository, also pass `repository` in `owner/repo` form and supply a token with Actions read access to that repository through `github-token` on the action or the `JOOMCHECKER_ARTIFACT_TOKEN` secret on the reusable workflow. Treat artifacts from other runs as untrusted data. Avoid running scripts from those artifacts or combining them with write credentials.

## Authenticated downloads and delivery

```yaml
- name: Check a private download and deliver the JSON
  uses: octoleo/joomchecker@v1
  with:
    source: https://packages.example.org/releases/pkg_catalog.zip
    auth-header: X-API-Key
    report-url: ${{ secrets.JOOMCHECKER_REPORT_URL }}
  env:
    JOOMCHECKER_TRUSTED_HOSTS: packages.example.org
    JOOMCHECKER_TOKEN: ${{ secrets.PACKAGE_TOKEN }}
    JOOMCHECKER_REPORT_TOKEN: ${{ secrets.WEBHOOK_TOKEN }}
```

Use `auth-header` and `auth-scheme` for the package service, and `report-header` and `report-scheme` for the receiving API. The default is Bearer authentication. Custom headers default to the raw token. Supply `email` for SMTP delivery and configure the sender and SMTP credentials as described in [transport](transport.md). Keep destinations under the workflow owner's control. Never build a token-bearing URL from pull request content or expose credentials in a query string.

## Run manually or from another repository

Use **Actions → Check Joomla extensions → Run workflow** in a repository that contains `check.yml`, or call `octoleo/joomchecker/.github/workflows/check.yml@v1` from another repository. The reusable workflow checks out JoomChecker at its own workflow revision and the caller's source separately. It needs GitHub.com's [job workflow context](https://docs.github.com/en/actions/reference/workflows-and-actions/contexts#example-usage-of-job-context-workflow-identity). Local paths and `config` are relative to the caller's repository root. To scan uncommitted build outputs, upload an artifact in the originating job.

For an authenticated URL, store the trusted host list in the caller's `JOOMCHECKER_TRUSTED_HOSTS` repository variable and pass `JOOMCHECKER_TOKEN` as a secret. Optional repository variables are `JOOMCHECKER_PRIVATE_HOSTS`, `JOOMCHECKER_AUTH_HEADER`, `JOOMCHECKER_AUTH_SCHEME`, `JOOMCHECKER_REPORT_HEADER` and `JOOMCHECKER_REPORT_SCHEME`. Delivery requires `deliver: true` and at least one destination. Pass the webhook or email credentials explicitly.

```yaml
jobs:
  review:
    uses: octoleo/joomchecker/.github/workflows/check.yml@v1
    permissions:
      contents: read
      actions: read
    with:
      source: https://packages.example.org/releases/pkg_catalog.zip
      deliver: true
    secrets:
      JOOMCHECKER_TOKEN: ${{ secrets.PACKAGE_TOKEN }}
      JOOMCHECKER_REPORT_URL: ${{ secrets.WEBHOOK_URL }}
      JOOMCHECKER_REPORT_TOKEN: ${{ secrets.WEBHOOK_TOKEN }}
```

For SMTP delivery, pass `JOOMCHECKER_EMAIL`, `JOOMCHECKER_MAILER_DSN` and `JOOMCHECKER_MAIL_FROM`. For a manual run, set secrets with the same names in the repository running the workflow. Only enable delivery on trusted events.

## Outputs and failure handling

Both interfaces expose `status`, `exit-code`, `errors`, `warnings`, `notices`, `extensions`, `incomplete-rules`, `artifact-id` and `artifact-url`. The composite action also returns absolute file paths in `report`, `summary` and optionally `sarif`. Use those paths only in the same job. The report artifact contains `joomchecker-report.json`, `joomchecker-summary.md` and optionally `joomchecker.sarif`. Assign each scan a unique `report-name` when a run performs several checks. Set `upload-report: false` on the composite action to keep files on the runner only.

The action publishes available reports before returning the CLI exit code. Set `fail-on: never` to collect findings without blocking on policy violations. An acquisition error, incomplete check or failed delivery still fails the step. Infrastructure errors before the scanner starts, such as a missing artifact, can leave outputs empty.
