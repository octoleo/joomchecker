<?php

/**
 * @package    Joomla.JEDChecker
 *
 * @copyright  Copyright (C) 2017 - 2026 Open Source Matters, Inc. All rights reserved.
 *             Copyright (C) 2008 - 2016 compjoom.com All rights reserved.
 *
 * @license    GNU General Public Licence version 2 or later; see LICENCE.txt
 */

// Adapted for JoomChecker on 2026-12-16. See docs/jed.md.
namespace Octoleo\JoomChecker\Jed\Upstream\Rule\Rules;

use Octoleo\JoomChecker\Jed\Text;
use Octoleo\JoomChecker\Jed\Upstream\Helper\CheckerHelper;
use Octoleo\JoomChecker\Jed\Upstream\Rule\AbstractRule;


/**
 * EncodingRule checks if base64 encoding is used in extension files.
 *
 * @since  3.0.0
 */
class EncodingRule extends AbstractRule
{
    /**
     * Rule ordering.
     *
     * @var integer
     * @since 3.0.0
     */
    public static int $ordering = 900;
    /**
     * Rule ID.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $id = 'encoding';
    /**
     * Rule title.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $title = 'COM_JEDCHECKER_RULE_ENCODING';
    /**
     * Description of the rule.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $description = 'COM_JEDCHECKER_RULE_ENCODING_DESC';
    /**
     * Regex for matching encodings.
     *
     * @var string
     * @since 3.0.0
     */
    protected string $encodingsRegex;

    /**
     * check
     *
     * Runs the rule.
     *
     * @since  3.0.0
     */
    public function check(): void
    {
        $encodings = explode(',', $this->params->get('encodings'));

        foreach ($encodings as $i => $encoding) {
            $encodings[$i] = preg_quote(trim($encoding), '/');
        }

        $this->encodingsRegex = '/' . implode('|', $encodings) . '/i';

        $files = $this->inventory->phpFiles();

        foreach ($files as $file) {
            $this->find($file);
        }
    }

    /**
     * find
     *
     * Checks if the file contains any of the specified encodings.
     *
     * @param   string  $file
     *
     * @return boolean
     *
     * @since  1.0
     */
    protected function find(string $file): bool
    {
        $content     = file_get_contents($file);
        $origContent = CheckerHelper::splitLines($content);

        $content = CheckerHelper::cleanPhpCode(
            $content,
            CheckerHelper::CLEAN_HTML | CheckerHelper::CLEAN_COMMENTS
        );
        $content = CheckerHelper::splitLines($content);

        $found = false;

        foreach ($content as $i => $line) {
            if (preg_match($this->encodingsRegex, $line)) {
                $found = true;
                $this->report->addWarning($file, Text::_('COM_JEDCHECKER_ERROR_ENCODING'), $i + 1, $origContent[$i]);
            }
        }

        return $found;
    }
}
