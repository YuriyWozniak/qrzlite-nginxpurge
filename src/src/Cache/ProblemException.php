<?php

/**
 * @package     QrzLite nginx Cache Purge
 * @copyright   (C) 2026 Yuriy Wozniak
 * @license     GNU General Public License version 2 or later; see LICENSE
 */

namespace QrzLite\Plugin\System\NginxPurge\Cache;

/**
 * Thrown when a cache folder must not be emptied.
 */
final class ProblemException extends \RuntimeException
{
    public function __construct(public readonly Problem $problem)
    {
        parent::__construct($problem->message());
    }
}
