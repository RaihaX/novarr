{{--
    Status badge in the brand's status triad, driven by App\Enums\NovelState.

    Usage:
        <x-status state="paused" />
        <x-status :state="\App\Enums\NovelState::forNovel($novel)" id="novelStatusBadge" />
        <x-status state="attention">Author's note</x-status>      (custom label)
        <x-status state="downloaded" as="text">1,204</x-status>  (coloured text only)

    Props:
        state  NovelState|string  enum case, value ('queued') or case name ('Queued')
        as     'badge' (default) | 'text' | 'panel'
        label  optional label override (the slot wins over this)
        publication  the state is a series' publication status (Library,
               search, a series' page): titled "Publication status: complete"
               (NovelState::publicationTitle()) unless a title is given
--}}
@props([
    'state',
    'as' => 'badge',
    'label' => null,
    'publication' => false,
])

@php
    $resolved = \App\Enums\NovelState::resolve($state) ?? \App\Enums\NovelState::Paused;
    $classes = match ($as) {
        'text' => $resolved->textClass(),
        'panel' => $resolved->panelClass(),
        default => 'badge ' . $resolved->badgeClass(),
    };
    $text = trim((string) $slot) !== '' ? $slot : ($label ?? $resolved->label());
    $title = $publication ? $resolved->publicationTitle() : null;
@endphp

<span {{ $attributes->merge(array_filter(['class' => $classes, 'data-state' => $resolved->value, 'title' => $title], fn ($v) => $v !== null)) }}>{{ $text }}</span>
