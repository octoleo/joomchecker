#!/usr/bin/env bash
# Internal entry point for action.yml. All workflow inputs are environment values.
set -euo pipefail
umask 077

fail() {
    echo "::error::$1" >&2
    exit 2
}

install_checker() {
    if [[ -n $JC_ARTIFACT && -n $JC_SOURCE ]]; then
        fail 'Choose either artifact or source.'
    fi
    if [[ -n $JC_RUN_ID && ( -z $JC_ARTIFACT || ! $JC_RUN_ID =~ ^[0-9]+$ ) ]]; then
        fail 'A numeric run-id and an artifact name are required for another run.'
    fi
    if [[ -n $JC_ARTIFACT_REPOSITORY && -z $JC_RUN_ID ]]; then
        fail 'Set run-id when choosing an artifact repository.'
    fi

    local version work cli='' base expected asset
    version=$(<"$GITHUB_ACTION_PATH/VERSION")
    [[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail 'Invalid JoomChecker version.'
    work=$(mktemp -d "$RUNNER_TEMP/joomchecker.XXXXXXXX")
    mkdir "$work/reports" "$work/input" "$work/app"
    cd "$work/app"

    # A pinned commit always runs its exact source, even if a release tag moves.
    if [[ $JC_REPOSITORY == octoleo/joomchecker && ( $JC_ACTION_REF == "v$version" || $JC_ACTION_REF == "v${version%%.*}" ) ]]; then
        base="https://github.com/octoleo/joomchecker/releases/download/v$version"
        for asset in SHA256SUMS joomchecker.phar; do
            if ! curl --fail --silent --show-error --location --proto '=https' --max-time 120 \
                --retry 2 --output "$asset" "$base/$asset"; then
                echo '::warning::Release assets unavailable. Installing from the checked-out action revision.'
                rm -f -- "$asset"
                break
            fi
        done
        if [[ -f joomchecker.phar ]]; then
            expected=$(awk '$2 == "joomchecker.phar" {print $1}' SHA256SUMS)
            [[ $expected =~ ^[a-f0-9]{64}$ ]] || fail 'Invalid PHAR checksum manifest.'
            printf '%s  joomchecker.phar\n' "$expected" | sha256sum --check --strict -
            cli="$PWD/joomchecker.phar"
        fi
    fi
    if [[ -z $cli ]]; then
        cp -R "$GITHUB_ACTION_PATH"/{composer.json,composer.lock,bin,src,resources,VERSION,LICENSE} .
        unset COMPOSER COMPOSER_VENDOR_DIR COMPOSER_BIN_DIR
        COMPOSER_ROOT_VERSION="$version" composer install --no-dev --no-plugins --no-scripts \
            --prefer-dist --no-progress --no-interaction --quiet
        cli="$PWD/bin/joomchecker"
    fi

    printf 'work=%s\ncli=%s\n' "$work" "$cli" >> "$GITHUB_OUTPUT"
}

run_checker() {
    local report="$JC_WORK/reports/joomchecker-report.json"
    local summary="$JC_WORK/reports/joomchecker-summary.md"
    local sarif="$JC_WORK/reports/joomchecker.sarif"
    local source=${JC_SOURCE:-.} code=0
    local args=(check --format=json "--output=$report" "--summary=$summary")

    cd -- "$JC_DIRECTORY"
    if [[ -n $JC_ARTIFACT ]]; then
        source="$JC_WORK/input"
    fi
    [[ -z $JC_PROFILE ]] || args+=("--profile=$JC_PROFILE")
    [[ -z $JC_FAIL_ON ]] || args+=("--fail-on=$JC_FAIL_ON")
    [[ -z $JC_PHP ]] || args+=("--php=$JC_PHP")
    [[ -z $JC_JOOMLA ]] || args+=("--joomla=$JC_JOOMLA")
    [[ -z $JC_CONFIG ]] || args+=("--config=$JC_CONFIG")
    [[ -z $JC_REPORT_URL ]] || args+=("--report-url=$JC_REPORT_URL")
    [[ -z $JC_EMAIL ]] || args+=("--email=$JC_EMAIL")
    [[ $JC_DEEP != true ]] || args+=(--deep)
    [[ $JC_RECURSIVE != true ]] || args+=(--recursive)
    [[ $JC_SARIF != true ]] || args+=("--sarif=$sarif")

    [[ -z $JC_AUTH_HEADER ]] || export JOOMCHECKER_AUTH_HEADER="$JC_AUTH_HEADER"
    [[ -z $JC_AUTH_SCHEME ]] || export JOOMCHECKER_AUTH_SCHEME="$JC_AUTH_SCHEME"
    [[ -z $JC_REPORT_HEADER ]] || export JOOMCHECKER_REPORT_HEADER="$JC_REPORT_HEADER"
    [[ -z $JC_REPORT_SCHEME ]] || export JOOMCHECKER_REPORT_SCHEME="$JC_REPORT_SCHEME"

    # Preserve reports before returning the policy/operational failure to Actions.
    # Disable workflow commands while the CLI processes untrusted filenames.
    local marker
    marker=$(cat /proc/sys/kernel/random/uuid)
    printf '::stop-commands::%s\n' "$marker"
    php "$JC_CLI" "${args[@]}" -- "$source" || code=$?
    printf '\n::%s::\n' "$marker"

    if [[ ! -s $report ]]; then
        printf 'exit-code=%d\nstatus=incomplete\n' "$code" >> "$GITHUB_OUTPUT"
        fail 'JoomChecker produced no report. Review the CLI diagnostics above.'
    fi

    printf 'report=%s\nexit-code=%d\n' "$report" "$code" >> "$GITHUB_OUTPUT"
    jq -er '
        def count: if type == "number" and . >= 0 then . else error("Invalid summary count") end;
        if .status == "passed" or .status == "failed" or .status == "incomplete" then
            "status=\(.status)",
            "errors=\(.summary.errors | count)",
            "warnings=\(.summary.warnings | count)",
            "notices=\(.summary.notices | count)",
            "extensions=\(.summary.extensions | count)",
            "incomplete-rules=\(.summary.incomplete_rules | count)"
        else error("Invalid report status") end
    ' "$report" >> "$GITHUB_OUTPUT"
    if [[ -s $summary ]]; then
        printf 'summary=%s\n' "$summary" >> "$GITHUB_OUTPUT"
        if (( $(stat -c %s "$summary") < 1048576 )); then
            cat "$summary" >> "$GITHUB_STEP_SUMMARY"
        else
            echo 'The JoomChecker report exceeds the GitHub step summary limit. See the full report files.' >> "$GITHUB_STEP_SUMMARY"
        fi
    fi
    if [[ -s $sarif ]]; then
        printf 'sarif=%s\n' "$sarif" >> "$GITHUB_OUTPUT"
    fi
}

case "$1" in
    install) install_checker ;;
    scan) run_checker ;;
    *) fail 'Expected install or scan.' ;;
esac
