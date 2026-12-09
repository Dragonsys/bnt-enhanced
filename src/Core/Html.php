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
}
