@extends('layouts.app')

@php
    $medium ??= \App\Novel::MEDIUM_NOVEL;
    $libraryUrl = route('novels.index', ['medium' => $medium]);
@endphp

@section('title', 'Add a series')

@section('content')
<div class="novel-form-column">
    <a href="{{ $libraryUrl }}" class="back-link">
        <x-icon name="chevron-left" :size="14" :stroke="1.5" /> Back to library
    </a>

    <div class="page-head">
        <div class="page-head-titles">
            <span class="page-head-kicker">Manual entry</span>
            <h1 class="page-title mb-0">Add a series</h1>
        </div>
        <div class="page-head-actions">
            <a href="{{ route('novels.discover', ['medium' => $medium]) }}" class="btn btn-secondary">Browse sources</a>
        </div>
    </div>

    {{-- Refused as a duplicate (DuplicateSeries): name and link the existing series. --}}
    @php($duplicate = session('duplicate'))
    @if($duplicate)
        <div class="alert alert-warning" id="duplicateSeries" role="alert">
            <p class="mb-1">
                <a href="{{ $duplicate['url'] }}">“{{ $duplicate['title'] }}”</a> is already in your library{{ $duplicate['source'] ? ' (from ' . $duplicate['source'] . ')' : '' }}.
            </p>
            @if($duplicate['match'] === \App\Services\DuplicateSeries::BY_TITLE)
                <p class="mb-0">If this is a different work with the same title, choose <strong>Add anyway</strong>.</p>
            @else
                <p class="mb-0">It has the same source URL, so it was not added again.</p>
            @endif
        </div>
    @endif

    {{-- novalidate: the server's checks show one way on every form (under each field, a summary for several). --}}
    <form method="POST" action="{{ route('novels.store') }}" enctype="multipart/form-data" novalidate>
        @csrf
        <x-form-errors :fields="['name' => 'name', 'author' => 'author', 'image' => 'image', 'description' => 'description', 'status' => 'status', 'no_of_chapters' => 'no_of_chapters', 'translator_url' => 'translator_url']" />

        <div class="novel-form">
            <div class="novel-form-section">
                <div class="novel-form-section-head">
                    <span class="novel-form-section-title">Identity</span>
                    <span class="novel-form-section-note">How the series appears across the library</span>
                </div>
                <div class="form-grid">
                    <div class="field field-full">
                        <label for="name" class="form-label">Name <span class="field-required">*</span></label>
                        <input type="text" name="name" id="name" class="form-control @error('name') is-invalid @enderror" required value="{{ old('name') }}" @invalid('name', 'name')>
                        <x-field-error field="name" input="name" />
                    </div>
                    <div class="field field-half">
                        <label for="author" class="form-label">Author</label>
                        <input type="text" name="author" id="author" class="form-control @error('author') is-invalid @enderror" value="{{ old('author') }}" @invalid('author', 'author')>
                        <x-field-error field="author" input="author" />
                    </div>
                    <div class="field field-half">
                        <label for="image" class="form-label">Cover image</label>
                        <input type="file" name="image" id="image" class="form-control @error('image') is-invalid @enderror" accept="image/*" @invalid('image', 'image')>
                        <x-field-error field="image" input="image" />
                    </div>
                    <div class="field field-full">
                        <label for="description" class="form-label">Description</label>
                        <textarea name="description" id="description" class="form-control @error('description') is-invalid @enderror" rows="4" @invalid('description', 'description')>{{ old('description') }}</textarea>
                        <x-field-error field="description" input="description" />
                    </div>
                </div>
            </div>

            <div class="novel-form-section">
                <div class="novel-form-section-head">
                    <span class="novel-form-section-title">Tracking</span>
                    <span class="novel-form-section-note">What the scraper should expect</span>
                </div>
                <div class="form-grid">
                    <div class="field field-third">
                        <label for="status" class="form-label">Status</label>
                        <select name="status" id="status" class="form-select @error('status') is-invalid @enderror" @invalid('status', 'status')>
                            <option value="0">Active</option>
                            <option value="1" @selected(old('status') == '1')>Completed</option>
                        </select>
                        <x-field-error field="status" input="status" />
                    </div>
                    <div class="field field-third">
                        <label for="no_of_chapters" class="form-label">Total chapters</label>
                        <input type="number" name="no_of_chapters" id="no_of_chapters" class="form-control @error('no_of_chapters') is-invalid @enderror" value="{{ old('no_of_chapters', 0) }}" min="0" @invalid('no_of_chapters', 'no_of_chapters')>
                        <x-field-error field="no_of_chapters" input="no_of_chapters" />
                    </div>
                    <div class="field field-third">
                        <label class="form-label">Tags</label>
                        @include('partials.tag-picker', ['selectedIds' => array_map('intval', (array) old('tags', []))])
                    </div>
                    <div class="field field-full">
                        <label for="translator_url" class="form-label">Source page</label>
                        <input type="url" name="translator_url" id="translator_url" class="form-control @error('translator_url') is-invalid @enderror" value="{{ old('translator_url') }}" placeholder="https://…" @invalid('translator_url', 'translator_url', 'translatorUrlHelp')>
                        <x-field-error field="translator_url" input="translator_url" />
                        <div class="form-text" id="translatorUrlHelp">Paste the series' page on the site it is read from.</div>
                    </div>
                </div>
            </div>

            <div class="novel-form-actions">
                <button type="submit" class="btn btn-primary">Add series</button>
                @if($duplicate)
                    <a href="{{ $duplicate['url'] }}" class="btn btn-secondary">Open existing</a>
                    @if($duplicate['match'] === \App\Services\DuplicateSeries::BY_TITLE)
                        <button type="submit" name="force" value="1" class="btn btn-secondary" id="addAnyway">Add anyway</button>
                    @endif
                @endif
                <a href="{{ $libraryUrl }}" class="btn btn-secondary">Cancel</a>
            </div>
        </div>
    </form>

    <div class="novel-form-aside">
        <span>Prefer automatic metadata? The <strong>Create Novel</strong> command fetches the title, author and cover from the series' page.</span>
        <a href="{{ route('commands.form', 'create_novel') }}" class="btn btn-secondary">Create Novel command</a>
    </div>
</div>
@endsection
