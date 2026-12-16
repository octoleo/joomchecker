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
namespace Octoleo\JoomChecker\Jed\Upstream\Report;

use Joomla\Filesystem\Path;


/**
 * Report collects JEDChecker rule results and returns structured data.
 *
 * @since  3.0.0
 */
class Report
{
    public const LEVEL_ERROR   = 'error';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_COMPAT  = 'compatibility';
    public const LEVEL_NOTICE  = 'notice';
    public const LEVEL_INFO    = 'info';
    public const LEVEL_PASSED  = 'passed';

    /**
     * Report data.
     *
     * @var array
     * @since 3.0.0
     */
    protected array $data;

    /**
     * Folder the issue locations are made relative to (see setBasedir()); unset = absolute.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $basedir;

    /**
     * Default subtype for issues.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $defaultSubtype = '';

    private const LEVELS = [
        self::LEVEL_ERROR, self::LEVEL_WARNING, self::LEVEL_COMPAT,
        self::LEVEL_NOTICE, self::LEVEL_INFO, self::LEVEL_PASSED,
    ];

    /**
     * addCompat
     *
     * Adds a compatibility issue to the report.
     *
     * @param   string       $location
     * @param   string|null  $text
     * @param   int|null     $line
     * @param   string|null  $code
     *
     * @since  3.0.0
     */
    public function addCompat(string $location, ?string $text = null, ?int $line = null, ?string $code = null): void
    {
        $this->addIssue(self::LEVEL_COMPAT, $this->defaultSubtype, $location, $text, $line, $code);
    }

    /**
     * addError
     *
     * Adds an error issue to the report.
     *
     * @param   string       $location
     * @param   string|null  $text
     * @param   int|null     $line
     * @param   string|null  $code
     *
     * @since  3.0.0
     */
    public function addError(string $location, ?string $text = null, ?int $line = null, ?string $code = null): void
    {
        $this->addIssue(self::LEVEL_ERROR, $this->defaultSubtype, $location, $text, $line, $code);
    }

    /**
     * addIssue
     *
     * Adds an issue to the report.
     *
     * @param   string       $type
     * @param   string       $subtype
     * @param   string       $location
     * @param   string|null  $text
     * @param   int|null     $line
     * @param   string|null  $code
     *
     * @since  3.0.0
     */
    public function addIssue(
        string $type,
        string $subtype,
        string $location,
        ?string $text = null,
        ?int $line = null,
        ?string $code = null
    ): void {
        $item = new ReportItem($type, $subtype, $location, $text, $line, $code);
        $this->addItem($item, $type);
    }

    /**
     * addItem
     *
     * Adds an item to the report.
     *
     * @param   ReportItem  $item
     * @param   string      $type
     *
     * @since  3.0.0
     */
    protected function addItem(ReportItem $item, string $type): void
    {
        if (! empty($this->basedir) && $item->location !== '') {
            $cleaned = Path::clean($item->location);

            // Only locations inside the base folder change (a location that is not a path stays as
            // it is); relative ones do not start with a separator: "com_foo.zip/foo.xml".
            $rest = substr($cleaned, \strlen($this->basedir));

            if (str_starts_with($cleaned, $this->basedir) && ($rest === '' || $rest[0] === '/' || $rest[0] === '\\')) {
                $relative       = ltrim($rest, '/\\');
                $item->location = $relative === '' ? '/' : $relative;
            }
        }

        $this->data[$type][] = $item;
        $this->data['count']->total++;
        $this->data['count']->$type++;
    }

    /**
     * addInfo
     *
     * Adds an informational issue to the report.
     *
     * @param   string       $location
     * @param   string|null  $text
     * @param   int|null     $line
     * @param   string|null  $code
     *
     * @since  3.0.0
     */
    public function addInfo(string $location, ?string $text = null, ?int $line = null, ?string $code = null): void
    {
        $this->addIssue(self::LEVEL_INFO, $this->defaultSubtype, $location, $text, $line, $code);
    }

    /**
     * addNotice
     *
     * Adds a notice issue to the report.
     *
     * @param   string       $location
     * @param   string|null  $text
     * @param   int|null     $line
     * @param   string|null  $code
     *
     * @since  3.0.0
     */
    public function addNotice(string $location, ?string $text = null, ?int $line = null, ?string $code = null): void
    {
        $this->addIssue(self::LEVEL_NOTICE, $this->defaultSubtype, $location, $text, $line, $code);
    }

    /**
     * addPassed
     *
     * Adds a passed issue to the report.
     *
     * @param   string       $location
     * @param   string|null  $text
     * @param   int|null     $line
     * @param   string|null  $code
     *
     * @since  3.0.0
     */
    public function addPassed(string $location, ?string $text = null, ?int $line = null, ?string $code = null): void
    {
        $this->addIssue(self::LEVEL_PASSED, $this->defaultSubtype, $location, $text, $line, $code);
    }

    /**
     * addWarning
     *
     * Adds a warning issue to the report.
     *
     * @param   string       $location
     * @param   string|null  $text
     * @param   int|null     $line
     * @param   string|null  $code
     *
     * @since  3.0.0
     */
    public function addWarning(string $location, ?string $text = null, ?int $line = null, ?string $code = null): void
    {
        $this->addIssue(self::LEVEL_WARNING, $this->defaultSubtype, $location, $text, $line, $code);
    }

    /**
     * getData
     *
     * Returns the report data in a structured format.
     *
     * @return array|array[]
     *
     * @since  3.0.0
     */
    public function getData(): array
    {
        $result = [
                'count'  => (array)$this->data['count'],
                'issues' => [],
        ];

        foreach (self::LEVELS as $type) {
            if ($this->data['count']->{$type} > 0) {
                foreach ($this->data[$type] as $item) {
                    $result['issues'][] = [
                            'type'     => $item->type,
                            'subtype'  => $item->subtype,
                            'location' => $item->location,
                            'text'     => $item->text,
                            'line'     => $item->line,
                            'code'     => $item->code,
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * Make the locations of the issues added from now on relative to this folder (typically the
     * folder the package was unpacked into, so that locations start at the package's name).
     *
     * @param   string  $basedir  Folder
     *
     * @return  void
     *
     * @since   3.4.0
     */
    public function setBasedir(string $basedir): void
    {
        $this->basedir = rtrim(Path::clean($basedir), '/\\');
    }

    /**
     * setDefaultSubtype
     *
     * Sets the default subtype for issues.
     *
     * @param   string  $subtype
     *
     * @since  3.0.0
     */
    public function setDefaultSubtype(string $subtype): void
    {
        $this->defaultSubtype = $subtype;
    }

    /**
     * Constructor.
     *
     * @param $properties
     *
     * @since 3.0.0
     */
    public function __construct($properties = null)
    {
        if (empty($this->data)) {
            $this->reset();
        }
    }

    /**
     * reset
     *
     * Resets the report to its initial state.
     *
     * @since  3.0.0
     */
    public function reset(): void
    {
        $this->data                 = [];
        $this->data['count']        = new \stdClass();
        $this->data['count']->total = 0;

        foreach (self::LEVELS as $key) {
            $this->data[$key]          = [];
            $this->data['count']->$key = 0;
        }
    }
}
