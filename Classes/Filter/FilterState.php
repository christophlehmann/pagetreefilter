<?php
declare(strict_types=1);

namespace Lemming\PageTreeFilter\Filter;

/**
 * Carries the outcome of the filter from the tree query to the tree item labels
 */
final class FilterState
{
    public bool $erroneous = false;

    /**
     * @var int[]
     */
    public array $pageUids = [];
}
