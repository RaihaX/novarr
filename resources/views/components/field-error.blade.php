{{--
    A field's server-side validation error, directly under the field, in the
    form's error style; its input points at it with @invalid (App\Support\FieldErrors).
    Several messages for one field (an upload that refused two files) are a line each.

    <x-field-error field="name" input="name" />            (bag: 'default')
    <x-field-error field="password" input="new_password" bag="password" />
--}}
@props(['field', 'input' => null, 'bag' => 'default'])
@php $fieldMessages = \App\Support\FieldErrors::messages($errors ?? null, $field, $bag); @endphp
@if($fieldMessages !== [])
    <div {{ $attributes->class('invalid-feedback d-block') }} id="{{ \App\Support\FieldErrors::id($input ?? $field) }}">
        @foreach($fieldMessages as $fieldMessage)
            @if(!$loop->first)<br>@endif{{ $fieldMessage }}
        @endforeach
        {{ $slot }}
    </div>
@endif
