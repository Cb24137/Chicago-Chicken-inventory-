<?php

namespace App\Support;

// A search box value made safe to use in a LIKE query.
//
// - Anything that is not text (for example ?search[]=x) counts as no search,
//   instead of failing with "Array to string conversion".
// - Surrounding spaces are removed and the term is limited to MAX_LENGTH
//   characters.
// - % and _ are searched for literally. In LIKE they would otherwise match
//   any text or any single character, so "%" would list every record.
final class SearchTerm
{
    public const MAX_LENGTH = 100;

    public static function from(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, self::MAX_LENGTH) : '';
    }

    // "50%_off" -> "%50\%\_off%": the term anywhere in the column, literally
    public static function contains(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }
}
