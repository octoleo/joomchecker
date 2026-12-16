# Joomla Extensions Directory checks

JoomChecker ships a standalone adaptation of the [14 rule families in JED Checker 3.4.0](https://github.com/joomla-extensions/jedchecker/tree/27e35c6516ec47066f7dc2a861f5a9a9fa33835a/src/administrator/components/com_jedchecker/src/Rule). A scan uses the data shipped with the selected JoomChecker release. The rules do not contact the JED or install the extension. Passing the checks leaves listing details, trademarks, installation and actual functionality for [JED review](https://extensions.joomla.org/support/knowledgebase/submission-requirements/jed-entries-checklists/).

## Rule identifiers

Rule IDs in the report and custom policy are case-sensitive.

- `jed.INFO_XML` checks manifest metadata and extension names, resolving the extension's own English system language file.
- `jed.PH3` checks the XML licence declaration.
- `jed.MANIFEST` checks extension type, structure, required elements and attributes.
- `jed.XMLFILES` checks referenced files and directories in the staged package.
- `jed.US1` checks update server declarations and honours package-level servers. It does not request the URLs.
- `jed.PH1` checks PHP licence notices.
- `jed.PH2` checks PHP direct access guards, including the upstream third-party library exceptions.
- `jed.Framework` checks Joomla compatibility, legacy aliases, direct database use and leftover development files.
- `jed.PHP` checks known deprecated and removed PHP APIs.
- `jed.Security` flags suspect filenames, executable content and encoded loaders.
- `jed.errorreporting` checks for suppressed error reporting.
- `jed.encoding` reports encoding operations for review.
- `jed.Jamss` checks Joomla Anti-Malware Scan Script indicators. Use `--deep` to include additional common strings. Review these warnings in context.
- `jed.LANG` checks language files and unresolved translation keys.

## What the standalone adapter changes

JoomChecker uses isolated PHP namespaces, Joomla Framework libraries and the English JED message catalogue. It reads source and manifests from the staged tree. It shares PHP file lists and parsed manifests across rules, checks literal candidates before running line-level expressions, and routes deep scanning through an explicit option. The adapter rejects language file references outside the current extension and ignores XML documents declaring entities. It never treats an uploaded file as checker configuration.

Versioned compatibility patterns run through the selected Joomla and PHP versions. A major version such as `6` means `6.0`. The 3.4.0 datasets include versioned checks through Joomla 6.0 and PHP 8.4. Selecting a newer target keeps every applicable known check. It does not add knowledge of later changes. Unversioned rules always run. Core translation keys use the Joomla 4.4.14, 5.4.0 or 6.0.0 snapshot for the selected major version.

The engine omits successful checks and raw source excerpts from findings. A failed rule produces an incomplete scan. The JSON report records the reference release, selected targets and successful rule IDs. The original authors and licences are listed in [the attribution notice](../resources/jed/LICENSE).

## Maintaining compatibility

Run these commands from the repository root after installing the development dependencies.

```bash
vendor/bin/phpunit tests/JedEngineTest.php
bash tools/jed-test.sh
bash tools/jed-watch.sh > /tmp/joomchecker-watch.json
diff -u tools/jed-watch.json /tmp/joomchecker-watch.json
```

The first command runs offline. The differential test downloads the SHA-256-pinned JED release and runs its own PHPUnit rule tests. In a temporary directory, the test helper runs both implementations on each fixture and compares the complete raw findings using the same test language catalogue. The production English output is covered separately by the offline tests. Pass a downloaded release archive to `bash tools/jed-test.sh` as its first argument to run this comparison offline too.

The [weekly workflow](../.github/workflows/upstream.yml) compares the latest published sources, rule data, tests, English catalogue, changes on `develop` and the text of the official checklist. If anything changes, a draft PR records the changed file hashes in `tools/jed-watch.json`. The repository must allow GitHub Actions to create pull requests. An unavailable or unrecognisable upstream response fails the comparison. The workflow never runs unreviewed upstream PHP or changes the installed rules.

1. Inspect changed files in the [upstream comparison](https://github.com/joomla-extensions/jedchecker/compare/3.4.0...develop). Check the published checklist when its digest changes. Record intended behaviour and any deliberate differences in the PR.
2. For a new baseline, verify the release source and archive digest. Update the pins in the two maintenance scripts and the version and rule map in `src/Jed/Engine.php`. Port the reviewed logic to `src/Jed/Upstream` and retain authorship notices.
3. Run `bash tools/jed-import.sh` to refresh the static datasets and core keys. This requires Bash, curl, GNU tar, sed and sha256sum. The script checks pinned hashes and never replaces adapted PHP. Remove any obsolete datasets during review.
4. Run both suites, add coverage for intentional differences, and test a representative package. Release the reviewed changes with a new JoomChecker version. A monitoring snapshot records observations only.
