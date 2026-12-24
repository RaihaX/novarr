{{-- What a book the library lacks offers, on a series' page and an author's:
     the owner's Add (straight on the wanted list; resources/js/series-want.js
     adds it without a page load) with Search beside it, or what its open
     request says ($wanted: true wanted, false an upload waiting for review,
     null none); everyone else's Request, the Requests page's search.
     $title, $author, $coverUrl, $requestQuery, $wanted, $canAdd (the owner,
     while requests are on). --}}
@if($canAdd && $wanted !== null)
    <span class="series-entry-wanted" data-wanted>{{ \App\Services\Requests\OwnerAdd::label($wanted) }}</span>
@elseif($canAdd)
    <div class="series-entry-actions">
        <form method="POST" action="{{ route('series.want') }}" class="series-want" data-want>
            @csrf
            <input type="hidden" name="title" value="{{ $title }}">
            <input type="hidden" name="author" value="{{ $author }}">
            @if($coverUrl)<input type="hidden" name="cover_url" value="{{ $coverUrl }}">@endif
            <button type="submit" class="btn btn-primary btn-sm" data-want-add>Add<span class="visually-hidden">: {{ $title }} to the wanted list</span></button>
        </form>
        <a href="{{ route('requests.index', ['medium' => 'book', 'q' => $requestQuery]) }}" class="btn btn-secondary btn-sm series-request" data-request>Search<span class="visually-hidden">: {{ $title }}</span></a>
    </div>
@else
    <a href="{{ route('requests.index', ['medium' => 'book', 'q' => $requestQuery]) }}" class="btn btn-secondary btn-sm series-request" data-request>Request<span class="visually-hidden">: {{ $title }}</span></a>
@endif
