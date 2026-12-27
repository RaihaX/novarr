{{-- "Home": what the reader wants on Home (HomeController::updatePreferences()),
     kept with the account. On the Account page, and on Settings while sign-in
     is off (there is no Account page then). Needs $homePrefs
     (HomeController::preferences()); $inSettings picks that page's card look. --}}
@php $inSettings = $inSettings ?? false; @endphp
<section class="card form-panel {{ $inSettings ? 'mt-4 settings-section' : 'acct-card' }}" aria-labelledby="homePrefsTitle" id="home"@if($inSettings) data-settings-section @endif>
    @if($inSettings)
        <div class="panel-head">
            <h2 class="panel-title" id="homePrefsTitle">Home</h2>
        </div>
    @endif
    <div class="card-body">
        @unless($inSettings)
            <h2 class="acct-card-title" id="homePrefsTitle">Home</h2>
        @endunless
        <p class="{{ $inSettings ? 'form-text mt-0 mb-4' : 'acct-text' }}">Show on Home. These follow your account, on the web and in the apps.</p>
        <form method="POST" action="{{ route('home.preferences') }}">
            @csrf
            <div class="form-row form-check form-switch">
                <input type="checkbox" name="category_prompt" id="home_category_prompt" class="form-check-input" value="1" @checked($homePrefs['category_prompt']) aria-describedby="home_category_prompt_help">
                <label for="home_category_prompt" class="form-check-label">Category suggestion</label>
                <div class="form-text" id="home_category_prompt_help">The “Create your first category” card. It goes away by itself once you have a category.</div>
            </div>
            <div class="form-row form-check form-switch">
                <input type="checkbox" name="want_to_read" id="home_want_to_read" class="form-check-input" value="1" @checked($homePrefs['want_to_read'])>
                <label for="home_want_to_read" class="form-check-label">Want to read</label>
            </div>
            <div class="form-row form-check form-switch">
                <input type="checkbox" name="favourites" id="home_favourites" class="form-check-input" value="1" @checked($homePrefs['favourites'])>
                <label for="home_favourites" class="form-check-label">Favourites</label>
            </div>
            <div class="acct-actions">
                <button type="submit" class="btn btn-secondary btn-sm">Save</button>
            </div>
        </form>
    </div>
</section>
