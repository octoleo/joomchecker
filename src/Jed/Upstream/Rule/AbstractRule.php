<?php

/**
 * @package    Joomla.JEDChecker
 *
 * @author     Daniel Dimitrov <daniel@compojoom.com>
 *              eaxs <support@projectfork.net>
 * @copyright  Copyright (C) 2017 - 2026 Open Source Matters, Inc. All rights reserved.
 *             Copyright (C) 2008 - 2016 compjoom.com All rights reserved.
 *
 * @license    GNU General Public Licence version 2 or later; see LICENCE.txt
 */

// Adapted for JoomChecker on 2026-12-16. See docs/jed.md.
namespace Octoleo\JoomChecker\Jed\Upstream\Rule;

use Octoleo\JoomChecker\Jed\Upstream\Report\Report;
use Joomla\Registry\Registry;
use Octoleo\JoomChecker\Jed\Inventory;


/**
 * AbstractRule is the base class for all JEDChecker rules.
 *
 * @since  3.0.0
 */
abstract class AbstractRule
{
    protected const DATA_DIR = __DIR__ . '/../../../../resources/jed/data/';
    protected Inventory $inventory;

    /**
     * Rule ordering.
     *
     * @var integer Rule sort order
     * @since 3.0.0
     */
    public static int $ordering = 10000;
    /**
     * Rule ID.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $id = '';
    /**
     * Rule title.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $title = '';
    /**
     * Description of the rule.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $description = '';
    /**
     * Base directory of the JEDChecker installation.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $basedir;

    /**
     * Parameters for the rule.
     *
     * @var Registry
     * @since 3.0.0
     */
    protected Registry $params;

    /**
     * Report object for storing rule results.
     *
     * @var Report
     * @since 3.0.0
     */
    protected Report $report;

    /**
     * check
     *
     * Abstract method to be implemented by each rule.
     * This method should perform the actual rule check and store the results in the report.
     * 1. Check the JED file for errors
     * 2. Check the JED file for warnings
     * 3. Check the JED file for notices
     * 4. Check the JED file for compatibility issues
     *
     * @since  3.0.0
     */
    abstract public function check(): void;

    /**
     * getDescription
     *
     * Returns the rule description.
     *
     * @return string
     *
     * @since  3.0.0
     */
    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * getId
     *
     * Returns the rule ID.
     *
     * @return string
     *
     * @since  3.0.0
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * getReport
     *
     * Returns the rule report.
     *
     * @return Report
     *
     * @since  3.0.0
     */
    public function getReport(): Report
    {
        return $this->report;
    }

    /**
     * getTitle
     *
     * Returns the rule title.
     *
     * @return string
     *
     * @since  3.0.0
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Constructor.
     *
     * @param   string         $basedir
     * @param   Registry|null  $params
     *
     * @since   3.0.0
     */
    public function __construct(string $basedir = '', ?Registry $params = null, ?Inventory $inventory = null)
    {
        $this->inventory = $inventory ?? new Inventory($basedir);
        $this->basedir = $basedir;
        $this->report  = new Report();

        if ($params !== null) {
            $this->params = $params;
        } else {
            $this->params = $this->loadParams();
        }
    }

    /**
     * All Framework/PHP expressions quote a literal. Discard impossible tests once
     * per file before the more expensive line, boundary and token checks.
     */
    protected function candidates(array $groups, array $lines, array $withStrings = []): \Generator
    {
        $source = strtolower(implode("\n", $lines));
        $strings = strtolower(implode("\n", $withStrings));
        foreach ($groups as $group) {
            $candidate = clone $group;
            $candidate->tests = [];
            foreach ($group->tests as $test) {
                $haystack = ($test->keepStrings ?? false) ? $strings : $source;
                if (str_contains($haystack, strtolower($test->test))) {
                    $candidate->tests[] = $test;
                }
            }
            if ($candidate->tests) {
                yield $candidate;
            }
        }
    }

    /**
     * loadParams
     *
     * Loads the rule parameters from an INI file.
     *
     * @return Registry
     *
     * @since  3.0.0
     */
    protected function loadParams(): Registry
    {
        $reflect   = new \ReflectionClass($this);
        $shortName = strtolower(preg_replace('/Rule$/', '', $reflect->getShortName()));

        $paramsFile = self::DATA_DIR . $shortName . '.ini';

        if (!is_file($paramsFile)) {
            return new Registry();
        }

        $data = parse_ini_file($paramsFile);
        if ($data === false) {
            throw new \RuntimeException('Invalid JED rule configuration.');
        }

        return new Registry($data);
    }
}
