<?php

namespace App\Support;

use Illuminate\Support\ViewErrorBag;

/**
 * Server-side validation errors, shown one way on every form: the field
 * gets is-invalid, aria-invalid and aria-describedby pointing at its
 * message (components/field-error.blade.php, directly under it), and a form
 * with several errors a summary line at its top (components/form-errors).
 *
 * In a view: <input id="name" class="form-control @error('name') is-invalid @enderror" @invalid('name', 'name')>
 *            <x-field-error field="name" input="name" />
 */
class FieldErrors
{
    /** The id of a field's message: its input's id + "-error". */
    public static function id(string $input): string
    {
        return $input . '-error';
    }

    /**
     * The input's error attributes: aria-invalid and aria-describedby (its
     * message, after $also, the help text it already points at). Without an
     * error only $also, if any.
     */
    public static function attributes(?ViewErrorBag $errors, string $field, string $input, ?string $also = null, string $bag = 'default'): string
    {
        $ids = array_filter([$also, self::has($errors, $field, $bag) ? self::id($input) : null]);
        $html = $ids === [] ? '' : 'aria-describedby="' . e(implode(' ', $ids)) . '"';

        return self::has($errors, $field, $bag) ? 'aria-invalid="true" ' . $html : $html;
    }

    public static function has(?ViewErrorBag $errors, string $field, string $bag = 'default'): bool
    {
        return self::message($errors, $field, $bag) !== null;
    }

    /** A field's first message (see messages()). */
    public static function message(?ViewErrorBag $errors, string $field, string $bag = 'default'): ?string
    {
        return self::messages($errors, $field, $bag)[0] ?? null;
    }

    /**
     * A field's messages; an array field's (files[]) also its items'
     * ("epub.0"). One file upload can refuse several files, each its line.
     *
     * @return list<string>
     */
    public static function messages(?ViewErrorBag $errors, string $field, string $bag = 'default'): array
    {
        if ($errors === null) {
            return [];
        }
        $messages = $errors->getBag($bag);

        return array_values(array_unique(array_merge(
            $messages->get($field),
            array_merge([], ...array_values($messages->get($field . '.*'))),
        )));
    }

    /**
     * A form's errors, in the form's own field order (several forms can
     * share the default bag on one page): [field => first message].
     *
     * @param  list<string>  $fields
     * @return array<string, string>
     */
    public static function forFields(?ViewErrorBag $errors, array $fields, string $bag = 'default'): array
    {
        if ($errors === null) {
            return [];
        }
        $found = [];
        foreach ($fields as $field) {
            if (($message = self::message($errors, $field, $bag)) !== null) {
                $found[$field] = $message;
            }
        }

        return $found;
    }

    /**
     * Messages for fields the form does not show (none should be: a net, so
     * that no error is lost when a rule names a field the form lacks).
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    public static function others(?ViewErrorBag $errors, array $fields, string $bag = 'default'): array
    {
        if ($errors === null) {
            return [];
        }
        $others = [];
        foreach ($errors->getBag($bag)->messages() as $key => $messages) {
            if (!in_array(explode('.', (string) $key)[0], $fields, true)) {
                array_push($others, ...$messages);
            }
        }

        return array_values(array_unique($others));
    }

    /** "There are 3 problems with this form." */
    public static function summary(int $count): string
    {
        return $count === 1 ? 'There is 1 problem with this form.' : "There are {$count} problems with this form.";
    }
}
