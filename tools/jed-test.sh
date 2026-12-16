#!/usr/bin/env bash
# Compare both engines on Joomla's own fixtures, inside a temporary test harness.
set -euo pipefail

cd "$(dirname "$0")/.."
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

archive=$work/jed.tar.gz
if [[ $# -eq 1 ]]; then
    cp -- "$1" "$archive"
else
    curl --fail --silent --show-error --location --retry 3 --max-time 90 \
        https://codeload.github.com/joomla-extensions/jedchecker/tar.gz/refs/tags/3.4.0 -o "$archive"
fi

# Only execute reviewed, pinned upstream code. An upstream tag or archive change requires review.
echo "5aadea3121fc04808c53a2f6928cec940be7f029650605cb14d7ef25ece39bc1  $archive" | sha256sum --check
tar -xzf "$archive" --strip-components=1 -C "$work"
ln -s "$PWD/vendor" "$work/vendor"
cat > "$work/compare.php" <<'PHP'
<?php
$loader = require __DIR__ . '/vendor/autoload.php';
$loader->addPsr4('Joomla\\Component\\Jedchecker\\Administrator\\', __DIR__ . '/src/administrator/components/com_jedchecker/src/');
$loader->addPsr4('Joomla\\Component\\Jedchecker\\Tests\\Unit\\', __DIR__ . '/tests/unit/');
require __DIR__ . '/tests/unit/bootstrap.php';

// Use exactly the same untranslated messages during differential testing.
class_alias(Joomla\CMS\Language\Text::class, Octoleo\JoomChecker\Jed\Text::class);
$classes = Joomla\Component\Jedchecker\Administrator\Rule\RuleDiscovery::getRules();
$ids = array_map(static fn ($class) => 'jed.' . (new $class())->getId(), $classes);
if ($ids !== array_keys(Octoleo\JoomChecker\Jed\Engine::RULES)) {
    throw new RuntimeException('The JED rule inventories differ.');
}
PHP

# Each Joomla test still runs all original assertions on its original rule.
# Add one assertion to the shared test helper comparing the complete raw result.
cat > "$work/compare.inc" <<'PHP'
        $class = \Octoleo\JoomChecker\Jed\Engine::RULES['jed.' . $rule->getId()];
        $adapted = new $class($this->packageDir);
        $adapted->getReport()->setBasedir($this->packageDir);
        $adapted->check();
        self::assertSame($rule->getReport()->getData(), $adapted->getReport()->getData(), $class);
PHP
sed -i "/^        \\\$rule->check();/r $work/compare.inc" "$work/tests/unit/RuleTestCase.php"
grep -Fq 'adapted->check();' "$work/tests/unit/RuleTestCase.php"
vendor/bin/phpunit --no-configuration --bootstrap "$work/compare.php" --fail-on-skipped "$work/tests/unit/Rule"
