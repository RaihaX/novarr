{{--
    The empty state of every list page ("nothing here yet", "nothing matches"):
    an optional icon, one title line, one muted explanation line, at most ONE
    primary action and one quiet secondary link. Lists painted in the browser
    build the same markup with resources/js/empty-state.js.

    <x-empty title="No highlights yet" icon="highlighter" id="highlightsEmpty"
             :action="['href' => route(…), 'label' => 'Browse the library']"
             :secondary="['href' => route(…), 'label' => 'Show all novels']">
        The explanation line (inline markup is fine).
    </x-empty>

    icon: a <x-icon> name, 'brand' (the mono Novarr mark, the default) or none
    (false). action / secondary: ['href', 'label'] plus optional 'id'. tag: the
    wrapper element ('li' inside a list).
--}}
@props([
    'title',
    'icon' => 'brand',
    'action' => null,
    'secondary' => null,
    'tag' => 'div',
])
<{{ $tag }} {{ $attributes->class('nv-empty') }}>
    @if($icon === 'brand')
        <x-brand-mark variant="mono" :size="28" class="nv-empty-icon" />
    @elseif($icon)
        <x-icon :name="$icon" :size="28" :stroke="1.5" class="nv-empty-icon" />
    @endif
    <p class="nv-empty-title">{{ $title }}</p>
    @if(trim((string) $slot) !== '')
        <p class="nv-empty-body">{{ $slot }}</p>
    @endif
    @if($action || $secondary)
        <div class="nv-empty-actions">
            @if($action)
                <a href="{{ $action['href'] }}" class="btn btn-primary"@isset($action['id']) id="{{ $action['id'] }}"@endisset>{{ $action['label'] }}</a>
            @endif
            @if($secondary)
                <a href="{{ $secondary['href'] }}" class="nv-empty-link"@isset($secondary['id']) id="{{ $secondary['id'] }}"@endisset>{{ $secondary['label'] }}</a>
            @endif
        </div>
    @endif
</{{ $tag }}>
