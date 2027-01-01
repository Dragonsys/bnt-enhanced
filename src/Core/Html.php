<?php

declare(strict_types=1);

namespace BNT\Core;

/** Small helpers for the view templates. */
final class Html
{
    private static int $fieldSeq = 0;

    /**
     * A page-unique id for a form field, so a <label for> can point at a field that a loop repeats.
     * Example: <label for="<?= $fieldId = Html::fieldId('amount') ?>">Amount</label> <input id="<?= $fieldId ?>" ...>
     */
    public static function fieldId(string $base): string
    {
        return 'f-' . preg_replace('/[^a-z0-9-]+/', '-', strtolower($base)) . '-' . ++self::$fieldSeq;
    }

    /**
     * The script tag for click-to-sort tables (issue #283), for the foot of a view that has a table with class="sortable".
     * It is written once per page, however many tables ask for it.
     */
    public static function sortableScript(): string
    {
        static $written = false;
        if ($written) {
            return '';
        }
        $written = true;
        return '<script src="' . \BNT\Services\PageStyle::asset('/assets/js/sortable.js') . '" defer></script>';
    }
}
