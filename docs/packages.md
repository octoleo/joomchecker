# Selecting Joomla packages

Pass a ZIP, an extracted extension directory, a distribution directory or a glob. Quote globs in the shell so JoomChecker receives the complete pattern. Paths are sorted and deduplicated for each input. A direct file may have any name and must contain a ZIP.

An extracted Joomla extension takes precedence over ZIPs inside it. This keeps a package and all of its declared members in a single scan. A directory without a root Joomla manifest selects its immediate ZIP files. Use `--recursive` to discover extension directories and ZIPs further down the tree. Discovery stops at an extension root. When no candidates are found, the requested directory is inspected and a missing or invalid manifest is reported. Source checkouts omit Git, Mercurial and Subversion metadata.

## Package boundaries

JoomChecker reads the root extension XML, then follows each package member in manifest order. Members may be directories, ZIPs or nested Joomla packages. A single enclosing directory in a ZIP is accepted. A missing member, conflicting declaration, missing ID, mismatched type or plugin group produces a package finding. Missing, ambiguous or unreadable manifests are errors.

A nested ZIP such as `parts/mod_news.zip` becomes `parts/mod_news/` in a private working copy. The inventory records the extension root relative to that copy. Files within one package are checked together so the package-level update server stays visible to JED rules. Embedded ZIPs are expanded even if they contain resources. Only declared members appear as extensions. The original checkout and ZIPs are never modified.

## Limits

Each input has its own budget of 500 MiB for the outer archive and 500 MiB for staged content. Nested ZIP files count towards staged content along with their expanded data. The limit is 50,000 paths including directories, 200 nested ZIPs, five nested archive levels and 1,000 declared members. XML, PHP, PHP3–5, PHPS, PHTML, INC, HTML, .htaccess and GIF files are limited to 8 MiB each. JS, CSS and INI files are limited to 32 MiB each. Individual analysis rules may apply smaller limits.

Staging rejects symbolic links, special files, encrypted or corrupt ZIP entries, overlapping expanded paths, case collisions and unsafe names. Use relative UTF-8 paths with forward slashes, up to 64 segments, 255 bytes per segment and 2,048 bytes overall. Do not include dot segments, empty segments, colons, backslashes or control characters. Staging errors stop inspection of the affected input so skipped content cannot produce a passing scan.
