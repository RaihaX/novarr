{{--
    The top of a form with several server-side validation errors: one line
    that says how many, focused as the page opens (autofocus: Turbo and the
    browser both honour it), with a link to the first field. One error needs
    no summary: its message sits under its field (components/field-error).
    An error for a field the form does not show is listed here instead.

    <x-form-errors :fields="['name' => 'name', 'author' => 'author']" />
    fields: [field => its input's id], in the form's order; bag: the error bag.
--}}
@props(['fields', 'bag' => 'default'])
@php
    $found = \App\Support\FieldErrors::forFields($errors ?? null, array_keys($fields), $bag);
    $others = \App\Support\FieldErrors::others($errors ?? null, array_keys($fields), $bag);
    $count = count($found) + count($others);
@endphp
@if(count($found) > 1 || $others !== [])
    <div {{ $attributes->class('alert alert-danger form-errors-summary') }} role="alert" tabindex="-1" autofocus data-form-errors>
        {{ \App\Support\FieldErrors::summary($count) }}
        @if($found !== [])
            <a href="#{{ $fields[array_key_first($found)] }}" class="alert-link">Go to the first</a>
        @endif
        @foreach($others as $other)
            <br>{{ $other }}
        @endforeach
    </div>
@endif
