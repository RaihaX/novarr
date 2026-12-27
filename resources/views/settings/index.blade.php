@extends('layouts.app')

@section('title', 'Settings')

{{-- "Settings saved." shows in the layout's flash area (once). --}}
@section('content')
<h1 class="page-title mb-4">Settings</h1>

@php
    // The page's sections, in order: the form's groups, its source lists, then
    // the cards below it that act on their own. One form, one Save: the
    // navigation only jumps (resources/js/settings.js marks the one in view).
    $formGroups = collect($fields)->groupBy('group');
    // Each Test sits in the section it tests, under that section's fields.
    $sectionTests = [
        'Email & Kindle' => ['id' => 'testEmail', 'route' => 'settings.test_email', 'label' => 'Send test email', 'sends' => null,
            'note' => 'Sends to the saved summary email, so save a new address first.'],
        'Scraping' => ['id' => 'testFlare', 'route' => 'settings.test_flaresolverr', 'label' => 'Test FlareSolverr', 'sends' => 'flaresolverr_url',
            'note' => 'Uses the FlareSolverr URL above, saved or not.'],
        'Notifications' => ['id' => 'testNotify', 'route' => 'settings.test_notification', 'label' => 'Test notification', 'sends' => 'notification_webhook_url',
            'note' => 'Uses the webhook above, saved or not.'],
    ];
    $sections = [];
    foreach ($formGroups->keys() as $groupName) {
        $sections['settings-' . \Illuminate\Support\Str::slug($groupName)] = $groupName;
    }
    $sections['discover-sources'] = 'Sources when adding';
    if ($homePrefs) {
        $sections['home'] = 'Home';
    }
    if (\App\Support\AndroidApp::available()) {
        $sections['appsCard'] = 'Apps';
    }
    $sections['tailscaleCard'] = 'Tailscale';
@endphp

{{-- Phones and tablets: the sections as a sideways strip under the title. --}}
<nav class="nv-tabs settings-strip" aria-label="Settings sections" data-settings-nav data-scroll-strip>
    @foreach($sections as $sectionId => $sectionName)
        <a class="nv-tab" href="#{{ $sectionId }}">{{ $sectionName }}</a>
    @endforeach
</nav>

<div class="row justify-content-center settings-layout">
    {{-- Desktop: the same list, sticky at the side of the form. --}}
    <div class="col-lg-3 settings-side">
        <nav class="settings-side-nav" aria-label="Settings sections" data-settings-nav>
            <ul>
                @foreach($sections as $sectionId => $sectionName)
                    <li><a href="#{{ $sectionId }}">{{ $sectionName }}</a></li>
                @endforeach
            </ul>
        </nav>
    </div>
    <div class="col-lg-9 col-xl-8">
        {{-- Accounts live on their own page (Settings → Users). --}}
        <a href="{{ route('settings.users') }}" class="card settings-link-card mb-4" id="usersLink">
            <div class="card-body d-flex align-items-center gap-3">
                <x-icon name="users" :size="18" />
                <span class="flex-grow-1">
                    <strong>Users and sign-in</strong>
                    <span class="d-block form-text mt-0">Reader accounts, passwords, and whether Novarr asks people to sign in{{ \App\Support\AuthMode::required() ? ' (on)' : ' (off)' }}.</span>
                </span>
                <x-icon name="chevron-right" :size="16" />
            </div>
        </a>
        <div class="card form-panel">
            <div class="card-body">
                {{-- novalidate: the server's checks show one way on every form (under each field, a summary for several). --}}
                <form method="POST" action="{{ route('settings.update') }}" id="settingsForm" novalidate>
                    @csrf
                    <x-form-errors class="mb-4" :fields="collect($fields)->pluck('key')->mapWithKeys(fn ($k) => [$k => $k])->all()" />

                    @foreach($formGroups as $groupName => $groupFields)
                        <fieldset class="form-fieldset settings-section" id="settings-{{ \Illuminate\Support\Str::slug($groupName) }}" data-settings-section>
                            <legend><h2 class="settings-section-title">{{ $groupName }}</h2></legend>

                            @foreach($groupFields as $field)
                                @php $key = $field['key']; @endphp
                                @if($field['type'] === 'checkbox')
                                    <div class="form-row form-check form-switch">
                                        <input type="checkbox" name="{{ $key }}" id="{{ $key }}" class="form-check-input @error($key) is-invalid @enderror" value="1" @checked(old($key, $field['value']) === '1' || old($key, $field['value']) === 1) @invalid($key, $key)>
                                        <label for="{{ $key }}" class="form-check-label">{{ $field['label'] }}</label>
                                        <x-field-error :field="$key" />
                                        <div class="form-text">{{ $field['help'] }}</div>
                                        <div class="form-text setting-effective" data-setting="{{ $key }}">
                                            In effect: <strong>{{ (string) $field['value'] === '1' ? 'On' : 'Off' }}</strong>
                                            ({{ $field['overridden'] ? 'saved' : 'default' }}) · Default: {{ (string) $field['default'] === '1' ? 'On' : 'Off' }}
                                        </div>
                                    </div>
                                @else
                                    <div class="form-row">
                                        <label for="{{ $key }}" class="form-label">{{ $field['label'] }}</label>
                                        @if(!empty($field['secret']))
                                            <div class="input-group">
                                                <input type="password" name="{{ $key }}" id="{{ $key }}"
                                                       class="form-control @error($key) is-invalid @enderror"
                                                       value="{{ old($key, $field['value']) }}"
                                                       autocomplete="off"
                                                       @if(!empty($field['default'])) placeholder="{{ $field['default'] }}" @endif @invalid($key, $key)>
                                                <button type="button" class="btn btn-secondary toggle-secret" data-target="{{ $key }}" aria-label="Show or hide value">Show</button>
                                            </div>
                                            <x-field-error :field="$key" />
                                        @else
                                            <input type="{{ $field['type'] }}" name="{{ $key }}" id="{{ $key }}"
                                                   class="form-control @error($key) is-invalid @enderror"
                                                   value="{{ old($key, $field['value']) }}"
                                                   @isset($field['min']) min="{{ $field['min'] }}" @endisset
                                                   @isset($field['max']) max="{{ $field['max'] }}" @endisset
                                                   @isset($field['step']) step="{{ $field['step'] }}" @endisset
                                                   @if(!empty($field['default'])) placeholder="{{ $field['default'] }}" @endif @invalid($key, $key)>
                                            <x-field-error :field="$key" />
                                        @endif
                                        <div class="form-text">{{ $field['help'] }}</div>
                                        @if(empty($field['secret']))
                                            <div class="form-text setting-effective" data-setting="{{ $key }}">
                                                In effect: <strong>{{ filled($field['value']) ? $field['value'] : '—' }}</strong>
                                                ({{ $field['overridden'] ? 'saved' : 'default' }}) · Default: {{ filled($field['default']) ? $field['default'] : 'none' }}
                                            </div>
                                        @endif
                                    </div>
                                @endif
                            @endforeach

                            {{-- The section's Test (resources/js/settings.js): secondary, Save is the one primary. Not a field: the save bar ignores it. --}}
                            @if($test = $sectionTests[$groupName] ?? null)
                                <div class="form-row settings-test">
                                    <button type="button" id="{{ $test['id'] }}" class="btn btn-secondary" data-settings-test="{{ route($test['route']) }}"@if($test['sends']) data-sends="{{ $test['sends'] }}"@endif aria-describedby="{{ $test['id'] }}Help">{{ $test['label'] }}</button>
                                    <div class="form-text" id="{{ $test['id'] }}Help">{{ $test['note'] }}</div>
                                </div>
                            @endif
                        </fieldset>
                    @endforeach

                    {{-- Sources when adding: unticked = hidden from Discover (Add novel / Add manga). --}}
                    @php
                        // After a failed save, show what was posted rather than what is stored.
                        $postedOffered = old('discover_offered');
                        $postedShown = (array) old('discover_shown', []);
                    @endphp
                    <fieldset class="form-fieldset settings-section" id="discover-sources" data-settings-section>
                        <legend><h2 class="settings-section-title">Sources when adding</h2></legend>
                        <div class="form-text mb-3">Untick a source to leave it out of Add novel / Add manga. Series you already have from it keep downloading.</div>

                        @foreach($discoverGroups as $medium => $group)
                            @php
                                $filterable = count($group['rows']) > 8;
                                $groupNoun = \Illuminate\Support\Str::singular(strtolower($group['title']));
                            @endphp
                            <div class="form-row discover-source-group" data-ds-group="{{ $medium }}">
                                <span class="form-label d-block">{{ $group['title'] }}</span>
                                @if($filterable)
                                    <div class="d-flex flex-wrap gap-2 mb-2">
                                        {{-- They tick and untick every box: a change the save bar counts. --}}
                                        <button type="button" class="btn btn-secondary btn-sm" data-ds-all="1" aria-label="Select all {{ $groupNoun }} sources">Select all</button>
                                        <button type="button" class="btn btn-secondary btn-sm" data-ds-all="0" aria-label="Clear all {{ $groupNoun }} sources">Clear all</button>
                                        <input type="search" class="form-control form-control-sm settings-source-filter" data-ds-filter placeholder="Filter {{ strtolower($group['title']) }} sources…" aria-label="Filter {{ strtolower($group['title']) }} sources">
                                    </div>
                                @endif
                                @forelse($group['rows'] as $row)
                                    @php $id = 'ds-' . $medium . '-' . $loop->index; @endphp
                                    <div class="form-check discover-source-row" data-ds-text="{{ mb_strtolower($row['label'] . ' ' . ($row['host'] ?? '')) }}">
                                        <input type="hidden" name="discover_offered[]" value="{{ $row['key'] }}">
                                        <input type="checkbox" class="form-check-input" name="discover_shown[]" id="{{ $id }}" value="{{ $row['key'] }}"
                                               @checked(is_array($postedOffered) ? in_array($row['key'], $postedShown, true) : $row['shown'])>
                                        <label class="form-check-label" for="{{ $id }}">{{ $row['label'] }}@if($row['host']) <span class="text-muted small">{{ $row['host'] }}</span>@endif</label>
                                    </div>
                                @empty
                                    <div class="form-text">No {{ strtolower($group['title']) }} sources are set up.</div>
                                @endforelse
                                @if($medium === \App\Novel::MEDIUM_MANGA && $suwayomiMissing)
                                    <div class="form-text" id="discoverSuwayomiMissing">The Suwayomi sources could not be loaded right now.</div>
                                @endif
                            </div>
                        @endforeach
                    </fieldset>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">Save settings</button>
                        <a href="{{ route('mail_preview.index') }}" class="btn btn-secondary" id="mailPreviews">Preview emails</a>
                    </div>
                </form>
            </div>
        </div>

        <p class="page-note">
            Saved values override the matching <code>.env</code> entries. Leave a field blank to fall back to the <code>.env</code> default.
        </p>

        {{-- What is on Home: on the Account page instead while sign-in is on. --}}
        @if($homePrefs)
            @include('partials.home-preferences-card', ['inSettings' => true])
        @endif

        {{-- Apps: the Android APK, once one is published (App\Support\AndroidApp). --}}
        @if(\App\Support\AndroidApp::available())
        <div class="card mt-4 form-panel settings-section" id="appsCard" data-settings-section>
            <div class="panel-head">
                <h2 class="panel-title">Apps</h2>
            </div>
            <div class="card-body">
                <p class="mb-2">Readers on Android can install the app from this server. Share this link:</p>
                <p class="mb-0"><a href="{{ \App\Support\AndroidApp::url(request()) }}" data-turbo="false" download>{{ \App\Support\AndroidApp::linkText() }}</a></p>
            </div>
        </div>
        @endif

        {{-- Tailscale: acts on its own (resources/js/settings.js), outside the form. --}}
        {{-- The risk depends on whether Novarr asks people to sign in. --}}
        @php
            $funnelSignIn = \App\Support\AuthMode::required();
            $funnelHelp = $funnelSignIn
                ? "Puts Novarr's sign-in page on the public internet for anyone who has the address. Only people with an account can get in. You'll be asked to confirm."
                : "Exposes Novarr to anyone on the internet who has the address. Novarr has no login, so they can read, add and delete everything. You'll be asked to confirm.";
            $funnelConfirm = $funnelSignIn
                ? "Funnel puts Novarr's sign-in page on the public internet for anyone who has the address. Only people with an account can get in. Turn it off when you no longer need it."
                : 'Funnel publishes Novarr on the public internet. Novarr has no login, so anyone with the address can read, add and delete novels and run commands. Only turn this on briefly, and turn it off when you are done.';
        @endphp
        <div class="card mt-4 form-panel settings-section" id="tailscaleCard" data-settings-section
             data-status-url="{{ route('settings.tailscale_status') }}"
             data-serve-url="{{ route('settings.tailscale_serve') }}"
             data-funnel-url="{{ route('settings.tailscale_funnel') }}"
             data-funnel-confirm="{{ $funnelConfirm }}">
            <div class="panel-head">
                <h2 class="panel-title">Tailscale</h2>
                <span id="tsBadge" class="badge badge-paused">Checking…</span>
            </div>
            <div class="card-body">
                {{-- Shown while loading --}}
                <div id="tsLoading" class="text-muted">
                    <span class="spinner-border spinner-border-sm me-1"></span> Checking Tailscale status…
                </div>

                {{-- Shown when Tailscale isn't reachable --}}
                <div id="tsUnavailable" class="d-none">
                    <p class="mb-2">Tailscale isn't connected to this instance.</p>
                    <p id="tsReason" class="mono-muted mb-3"></p>
                    <p class="text-muted mb-0" style="font-size: 13px;">
                        To put Novarr on your tailnet (and get automatic HTTPS for the PWA), run the bundled
                        Tailscale stack: <code>docker compose -f docker-compose.tailscale.yml up -d</code> with a
                        <code>TS_AUTHKEY</code> set. See the README → Tailscale.
                    </p>
                </div>

                {{-- Shown when connected --}}
                <div id="tsConnected" class="d-none">
                    <dl class="kv-grid mb-4">
                        <dt>Machine</dt><dd id="tsHostname">—</dd>
                        <dt>Tailnet address</dt><dd id="tsUrl">—</dd>
                        <dt>IP</dt><dd id="tsIp">—</dd>
                    </dl>

                    <div class="form-check form-switch mb-3">
                        <input type="checkbox" class="form-check-input" id="tsServe">
                        <label class="form-check-label" for="tsServe">Serve over HTTPS</label>
                        <div class="form-text">Private to your tailnet — and it satisfies the PWA's HTTPS requirement. The choice persists across restarts.</div>
                    </div>
                    {{-- Danger treatment: Funnel puts Novarr on the public internet --}}
                    <div class="form-check form-switch funnel-switch">
                        <input type="checkbox" class="form-check-input" id="tsFunnel" aria-describedby="tsFunnelHelp">
                        <label class="form-check-label" for="tsFunnel">Funnel <span class="badge badge-failed ms-1">Public</span></label>
                        <div class="form-text funnel-switch-help" id="tsFunnelHelp">{{ $funnelHelp }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Shown while the form differs from what the page loaded with (resources/js/settings.js);
     the Save button at the end of the form works without it. --}}
<div class="settings-savebar" id="settingsSaveBar" role="region" aria-label="Unsaved changes" hidden>
    <span class="settings-savebar-text">You have unsaved changes</span>
    <span class="settings-savebar-actions">
        <button type="submit" form="settingsForm" class="btn btn-primary btn-sm">Save settings</button>
        <button type="button" class="btn btn-ghost btn-sm" data-settings-discard>Discard</button>
    </span>
</div>
@endsection
