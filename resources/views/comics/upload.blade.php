@extends('layouts.app')

{{-- "Upload a comic" (owner; ComicUploadController::create()): files not bound
     to a series; the importer makes or joins the series by name. --}}

@section('title', 'Upload a comic')
@section('breadcrumb')
    @include('partials.breadcrumb', ['trail' => [['Comics', route('novels.index', ['medium' => 'comic'])], ['Manage', route('comics.manage')], ['Upload']]])
@endsection

@section('content')
<div class="novel-form-column abu-page">
    <div class="page-head">
        <div class="page-head-titles">
            <span class="page-head-kicker">Comics</span>
            <h1 class="page-title mb-0">Upload a comic</h1>
            <p class="page-head-sub mb-0">
                Send comic files you have. They land in the comics inbox and are imported within a minute or two:
                each joins the series of its name (its ComicInfo.xml, else its file name), or starts a new one.
                To add issues to one series, use <em>Upload issues</em> on its page.
            </p>
        </div>
        <div class="page-head-actions">
            <a href="{{ route('comics.manage') }}" class="btn btn-secondary">Manage comics</a>
        </div>
    </div>
    @include('comics._upload', ['novel' => null, 'config' => $config, 'uploads' => $recent])
</div>
@endsection
