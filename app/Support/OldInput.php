<?php

namespace App\Support;

/**
 * old() for forms that show one value per field. A tampered request can send
 * a field as a list (name[]=...); validation refuses it, but old() would then
 * hand the list back to the form, which cannot print it (500 error). Such a
 * value is replaced by the field's default, so the form still opens with the
 * validation message.
 */
final class OldInput
{
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = old($key, $default);

        return is_array($value) || is_object($value) ? $default : $value;
    }
}
