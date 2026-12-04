@extends('layouts.app')

@section('title', 'Users')

@section('breadcrumb')
    <li aria-current="page">Users</li>
@endsection

@php
    use App\Http\Controllers\UserInviteController;
    $inviteBag = $errors->getBag('invite');
    $addBag = $errors->getBag('add');
    $result = session(UserInviteController::FLASH);
    $duplicateId = session(UserInviteController::FLASH_DUPLICATE);
    $tz = config('app.timezone');
    $publicUrl = \App\Support\PublicAddress::url();
@endphp

@section('content')
<div class="acct-shell users-page">
    <header class="acct-head">
        <h1 class="page-title">Users</h1>
        <p class="acct-text"><a href="{{ route('settings.users.history') }}" id="historyLink">Sign-in history</a>: sign-ins, failed attempts and changes to accounts.</p>
    </header>

    {{-- ================= Invite made / resent: the link, once ================= --}}
    @if($result)
        <section class="invite-result {{ $result['sent'] ? 'is-sent' : 'is-unsent' }}" role="status" id="inviteResult" aria-labelledby="inviteResultTitle">
            <h2 class="invite-result-title" id="inviteResultTitle">
                @if($result['sent'])
                    Invite sent to {{ $result['email'] }}
                @else
                    {{ $result['verb'] }} {{ $result['name'] }}, but the email was not sent
                @endif
            </h2>
            <p class="invite-result-text">
                @if($result['sent'])
                    {{ $result['name'] }} can open the link in the email to choose a sign-in name and password. You can also send them this link another way:
                @else
                    {{ $result['error'] }} Send {{ $result['name'] }} this link yourself (a message or chat works):
                @endif
            </p>
            <div class="invite-link-row">
                <input type="text" class="form-control invite-link" id="inviteLink" value="{{ $result['link'] }}" readonly aria-label="Invite link for {{ $result['name'] }}" data-select-on-focus>
                <button type="button" class="btn btn-primary" data-copy-target="#inviteLink" data-copied-text="Copied" hidden>Copy link</button>
            </div>
            <p class="invite-result-note">The link works for {{ \App\UserInvite::TTL_DAYS }} days. It is shown only now; to get a new one later, use Resend.</p>
        </section>
    @endif

    <div class="acct-grid acct-grid-wide-main">
        {{-- ============ Main: sign-in, accounts, pending invites ============ --}}
        <div class="acct-col">
            <section class="card form-panel acct-card" aria-labelledby="signinTitle" id="signin">
                <div class="card-body">
                    <h2 class="acct-card-title" id="signinTitle">Require sign-in</h2>
                    <p class="acct-text">
                        Sign-in is <strong id="signinState">{{ $authOn ? 'on' : 'off' }}</strong>.
                        @if($authOn)
                            Everyone signs in with their own name and password and keeps their own reading progress, highlights and stats. Readers can read, but cannot add, edit or delete series or change settings.
                        @else
                            Anyone who can reach Novarr uses it as you (the owner), with no sign-in. You can add accounts now and turn sign-in on when they are ready.
                        @endif
                    </p>
                    <p class="form-text" id="publicAddress">
                        @if($publicUrl)
                            Public address: <strong>{{ $publicUrl }}</strong>. It has no admin features (manage Novarr from your home network or Tailscale)@if($authOn).@else and shows nothing until sign-in is on.@endif
                        @else
                            Public address: none configured (<code>NOVARR_PUBLIC_HOSTS</code>).
                        @endif
                    </p>
                    @unless($authOn)
                        <p class="form-text">When it is on: everyone must sign in on the web; the iOS and Android apps must sign in again, and each Kindle must be linked again with a code (Account → Link a device). On the public address a sign-in code (second step) follows the password.</p>
                    @endunless

                    @if($authForced !== null)
                        <div class="alert alert-secondary mb-0 acct-actions" id="signinLocked">
                            @if($authRefused)
                                The server sets <code>NOVARR_AUTH=on</code>, but sign-in stays off until the owner account below has a password.
                            @else
                                Locked {{ $authForced ? 'on' : 'off' }} by <code>NOVARR_AUTH={{ $authForced ? 'on' : 'off' }}</code> on the server. Change it there.
                            @endif
                        </div>
                    @elseif(!$authOn && $cannotTurnOn)
                        <div class="alert alert-secondary mb-0 acct-actions" id="signinLocked">{{ $cannotTurnOn }} Use “Set password” on your account below.</div>
                    @else
                        <form method="POST" action="{{ route('settings.users.auth') }}" data-turbo="false" class="acct-actions">
                            @csrf
                            <input type="hidden" name="required" value="{{ $authOn ? '0' : '1' }}">
                            <button type="submit" class="btn {{ $authOn ? 'btn-secondary' : 'btn-primary' }}" id="signinToggle">
                                {{ $authOn ? 'Turn sign-in off' : 'Turn sign-in on' }}
                            </button>
                            @unless($authOn)
                                <span class="form-text m-0">You stay signed in on this browser.</span>
                            @endunless
                        </form>
                    @endif
                </div>
            </section>

            <section class="card form-panel acct-card" aria-labelledby="usersTitle" id="accounts">
                <div class="card-body">
                    <h2 class="acct-card-title" id="usersTitle">Accounts <span class="acct-count">{{ $users->count() }}</span></h2>
                    <ul class="users-list">
                        @foreach($users as $u)
                            @php
                                $isOwner = (int) $u->id === (int) $ownerId;
                                $editBag = $errors->getBag('edit' . $u->id);
                                $passBag = $errors->getBag('password' . $u->id);
                            @endphp
                            <li class="users-row {{ $u->isDisabled() ? 'is-disabled' : '' }}" id="user-{{ $u->id }}">
                                <div class="users-row-main">
                                    <span class="users-name">
                                        {{ $u->name }}
                                        <span class="badge {{ $u->isAdmin() ? 'badge-accent' : 'badge-muted' }}">{{ $isOwner ? 'Owner' : ($u->isAdmin() ? 'Admin' : 'Reader') }}</span>
                                    </span>
                                    <span class="users-meta">
                                        <span class="users-username">{{ $u->username }}</span>
                                        @if($u->email)
                                            · <span class="users-email">{{ $u->email }}</span>
                                        @endif
                                    </span>
                                    <span class="users-meta">
                                        {{ $u->last_seen_at ? 'Seen ' . $u->last_seen_at->diffForHumans() : 'Never seen' }}
                                        @if(($tokenCounts[$u->id] ?? 0) > 0)
                                            · {{ $tokenCounts[$u->id] }} {{ Str::plural('device', (int) $tokenCounts[$u->id]) }}
                                        @endif
                                        @if(($browserCounts[$u->id] ?? 0) > 0)
                                            · <span class="users-browsers">{{ $browserCounts[$u->id] }} {{ Str::plural('browser', (int) $browserCounts[$u->id]) }}</span>
                                        @endif
                                        @if($u->isDisabled())
                                            · <strong class="users-off">Turned off</strong>
                                        @endif
                                        @if($u->password_set_at === null)
                                            · <strong class="users-off">No password yet</strong>
                                        @endif
                                    </span>
                                    @php
                                        $steps = array_values(array_filter([
                                            ($n = (int) ($passkeyCounts[$u->id] ?? 0)) > 0 ? $n . ' ' . Str::plural('passkey', $n) : null,
                                            $u->totp_enabled_at !== null ? 'authenticator app' : null,
                                            \App\Services\SecondStep::emailAddress($u) !== null && ($u->email_codes_off_at === null || ($n === 0 && $u->totp_enabled_at === null)) ? 'emailed codes' : null,
                                            ($r = (int) ($recoveryCounts[$u->id] ?? 0)) > 0 ? $r . ' recovery ' . Str::plural('code', $r) . ' left' : null,
                                        ]));
                                    @endphp
                                    <span class="users-meta users-steps" id="user-steps-{{ $u->id }}">
                                        Second step: {{ $steps === [] ? 'none set up (cannot sign in on the public address)' : implode(', ', $steps) }}
                                    </span>
                                    <span class="users-meta">
                                        <a href="{{ route('readers.show', $u->id) }}" class="users-activity-link" id="user-activity-{{ $u->id }}">Reading activity</a>
                                    </span>
                                </div>

                                <div class="users-actions">
                                    <details class="users-detail" @if($editBag->any()) open @endif>
                                        <summary class="btn btn-secondary btn-sm">Edit</summary>
                                        <form method="POST" action="{{ route('settings.users.update', $u->id) }}" class="users-form" novalidate>
                                            @csrf
                                            @method('PUT')
                                            <x-form-errors :fields="['name' => 'name-' . $u->id, 'username' => 'username-' . $u->id, 'email' => 'email-' . $u->id]" :bag="'edit' . $u->id" />
                                            <div class="form-row">
                                                <label class="form-label" for="name-{{ $u->id }}">Display name</label>
                                                <input type="text" name="name" id="name-{{ $u->id }}" class="form-control @if($editBag->has('name')) is-invalid @endif" value="{{ $editBag->any() ? old('name', $u->name) : $u->name }}" maxlength="80" required @invalid('name', 'name-' . $u->id, null, 'edit' . $u->id)>
                                                <x-field-error field="name" :input="'name-' . $u->id" :bag="'edit' . $u->id" />
                                            </div>
                                            <div class="form-row">
                                                <label class="form-label" for="username-{{ $u->id }}">Sign-in name</label>
                                                <input type="text" name="username" id="username-{{ $u->id }}" class="form-control @if($editBag->has('username')) is-invalid @endif" value="{{ $editBag->any() ? old('username', $u->username) : $u->username }}" maxlength="60" autocapitalize="none" spellcheck="false" required @invalid('username', 'username-' . $u->id, null, 'edit' . $u->id)>
                                                <x-field-error field="username" :input="'username-' . $u->id" :bag="'edit' . $u->id" />
                                            </div>
                                            <div class="form-row">
                                                <label class="form-label" for="email-{{ $u->id }}">Email</label>
                                                <input type="email" name="email" id="email-{{ $u->id }}" class="form-control @if($editBag->has('email')) is-invalid @endif" value="{{ $editBag->any() ? old('email', $u->email) : $u->email }}" maxlength="255" autocapitalize="none" spellcheck="false" @invalid('email', 'email-' . $u->id, null, 'edit' . $u->id)>
                                                <x-field-error field="email" :input="'email-' . $u->id" :bag="'edit' . $u->id" />
                                                <div class="form-text">Optional. They can sign in with it, and sign-in codes are emailed there.</div>
                                            </div>
                                            <div class="acct-actions">
                                                <button type="submit" class="btn btn-primary btn-sm">Save</button>
                                            </div>
                                        </form>
                                    </details>

                                    <details class="users-detail" @if($passBag->any()) open @endif>
                                        <summary class="btn btn-secondary btn-sm">{{ $u->password_set_at === null ? 'Set password' : ($isOwner ? 'Change password' : 'Reset password') }}</summary>
                                        <form method="POST" action="{{ route('settings.users.password', $u->id) }}" class="users-form" novalidate>
                                            @csrf
                                            <input type="text" name="username" value="{{ $u->username }}" autocomplete="username" hidden readonly>
                                            <div class="form-row">
                                                <label class="form-label" for="password-{{ $u->id }}">New password</label>
                                                <input type="password" name="password" id="password-{{ $u->id }}" class="form-control @if($passBag->has('password')) is-invalid @endif" autocomplete="new-password" minlength="12" required @invalid('password', 'password-' . $u->id, null, 'password' . $u->id)>
                                                <x-field-error field="password" :input="'password-' . $u->id" :bag="'password' . $u->id" />
                                                <div class="form-text">At least 12 characters, and not their name or email.{{ $isOwner ? '' : ' Tell ' . $u->name . ' the new password; they can change it on their Account page.' }}</div>
                                            </div>
                                            <div class="acct-actions">
                                                <button type="submit" class="btn btn-primary btn-sm">Save password</button>
                                            </div>
                                        </form>
                                    </details>

                                    @if(($passkeyCounts[$u->id] ?? 0) > 0 || $u->totp_enabled_at !== null || ($recoveryCounts[$u->id] ?? 0) > 0)
                                        <form method="POST" action="{{ route('settings.users.second_step.reset', $u->id) }}" class="d-inline"
                                              data-confirm="Reset {{ $u->name }}'s second step? Their passkeys, authenticator app and recovery codes are removed, emailed codes are turned back on, and they are signed out everywhere." data-confirm-title="Reset second step?" data-confirm-text="Reset">
                                            @csrf
                                            <button type="submit" class="btn btn-secondary btn-sm" id="reset-steps-{{ $u->id }}">Reset second step</button>
                                        </form>
                                    @endif
                                    @unless($isOwner)
                                        <form method="POST" action="{{ route('settings.users.disable', $u->id) }}" class="d-inline"
                                              @unless($u->isDisabled()) data-confirm="Turn off {{ $u->name }}? They are signed out everywhere and cannot sign in until you turn them on again. Their reading history is kept." data-confirm-title="Turn off account?" data-confirm-text="Turn off" @endunless>
                                            @csrf
                                            <button type="submit" class="btn btn-secondary btn-sm">{{ $u->isDisabled() ? 'Turn on' : 'Turn off' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('settings.users.destroy', $u->id) }}" class="d-inline"
                                              data-confirm="Delete {{ $u->name }}? Their reading progress, highlights and stats are deleted too. This cannot be undone." data-confirm-title="Delete account?" data-confirm-text="Delete">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                        </form>
                                    @endunless
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>

            <section class="card form-panel acct-card" aria-labelledby="invitesTitle" id="invites">
                <div class="card-body">
                    <h2 class="acct-card-title" id="invitesTitle">Pending invites <span class="acct-count">{{ $invites->count() }}</span></h2>
                    @if($invites->isEmpty())
                        <div class="acct-empty">
                            <x-icon name="users" :size="18" />
                            <p>No invites waiting. Invites you send show here until they are accepted.</p>
                        </div>
                    @else
                        <ul class="users-list">
                            @foreach($invites as $invite)
                                <li class="users-row {{ $invite->isExpired() ? 'is-disabled' : '' }} {{ (int) $duplicateId === (int) $invite->id ? 'is-highlighted' : '' }}" id="invite-{{ $invite->id }}">
                                    <div class="users-row-main">
                                        <span class="users-name">{{ $invite->name }}</span>
                                        <span class="users-meta"><span class="users-email">{{ $invite->email }}</span></span>
                                        <span class="users-meta">
                                            Sent {{ $invite->sentAt()?->timezone($tz)->format('j M Y') }}
                                            ·
                                            @if($invite->isExpired())
                                                <strong class="users-off">Expired {{ $invite->expires_at->diffForHumans() }}</strong>
                                            @else
                                                expires {{ $invite->expires_at->timezone($tz)->format('j M Y') }}
                                            @endif
                                        </span>
                                    </div>
                                    <div class="users-actions">
                                        <form method="POST" action="{{ route('settings.users.invites.resend', $invite->id) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn {{ (int) $duplicateId === (int) $invite->id ? 'btn-primary' : 'btn-secondary' }} btn-sm" aria-label="Resend the invite to {{ $invite->name }} (makes a new link)">Resend</button>
                                        </form>
                                        <form method="POST" action="{{ route('settings.users.invites.destroy', $invite->id) }}" class="d-inline"
                                              data-confirm="Cancel the invite for {{ $invite->name }}? The link stops working." data-confirm-title="Cancel invite?" data-confirm-text="Cancel invite">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="Cancel the invite for {{ $invite->name }}">Cancel</button>
                                        </form>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        </div>

        {{-- ============ Aside: invite a reader ============ --}}
        <div class="acct-col">
            <section class="card form-panel acct-card" aria-labelledby="inviteTitle" id="invite">
                <div class="card-body">
                    <h2 class="acct-card-title" id="inviteTitle">Invite a reader</h2>
                    <p class="acct-text">They get an email with a link, then choose their own sign-in name and password. Readers can read everything and keep their own progress, highlights and stats; they cannot change series or settings.</p>
                    <form method="POST" action="{{ route('settings.users.invites.store') }}" novalidate>
                        @csrf
                        <x-form-errors :fields="['name' => 'invite-name', 'email' => 'invite-email']" bag="invite" />
                        <div class="form-row">
                            <label class="form-label" for="invite-name">Name</label>
                            <input type="text" name="name" id="invite-name" class="form-control @if($inviteBag->has('name')) is-invalid @endif" value="{{ $inviteBag->any() ? old('name') : '' }}" maxlength="80" autocomplete="off" required @invalid('name', 'invite-name', null, 'invite')>
                            <x-field-error field="name" input="invite-name" bag="invite" />
                        </div>
                        <div class="form-row">
                            <label class="form-label" for="invite-email">Email</label>
                            <input type="email" name="email" id="invite-email" class="form-control @if($inviteBag->has('email')) is-invalid @endif" value="{{ $inviteBag->any() ? old('email') : '' }}" maxlength="255" autocomplete="off" autocapitalize="none" spellcheck="false" required @invalid('email', 'invite-email', null, 'invite')>
                            <x-field-error field="email" input="invite-email" bag="invite">
                                @if($duplicateId) <a href="#invite-{{ $duplicateId }}">Go to the invite</a>@endif
                            </x-field-error>
                        </div>
                        <div class="acct-actions">
                            <button type="submit" class="btn btn-primary">Send invite</button>
                        </div>
                        @if($publicUrl)
                            <p class="form-text acct-footnote" id="inviteOriginNote">Links use {{ $publicUrl }}.</p>
                        @else
                            <p class="form-text acct-footnote" id="inviteOriginNote">The link uses this address ({{ request()->getSchemeAndHttpHost() }}), so send invites while browsing Novarr at the address your readers will use.</p>
                        @endif
                    </form>

                    {{-- The old way, kept but secondary: the admin types a first password. --}}
                    <details class="acct-disclosure" id="add" @if($addBag->any()) open @endif>
                        <summary>Add without an invite</summary>
                        <p class="form-text">Make the account yourself and tell them the password.</p>
                        <form method="POST" action="{{ route('settings.users.store') }}" novalidate>
                            @csrf
                            <x-form-errors :fields="['name' => 'add-name', 'username' => 'add-username', 'email' => 'add-email', 'password' => 'add-password']" bag="add" />
                            <div class="form-row">
                                <label class="form-label" for="add-name">Display name</label>
                                <input type="text" name="name" id="add-name" class="form-control @if($addBag->has('name')) is-invalid @endif" value="{{ $addBag->any() ? old('name') : '' }}" maxlength="80" required @invalid('name', 'add-name', null, 'add')>
                                <x-field-error field="name" input="add-name" bag="add" />
                            </div>
                            <div class="form-row">
                                <label class="form-label" for="add-username">Sign-in name</label>
                                <input type="text" name="username" id="add-username" class="form-control @if($addBag->has('username')) is-invalid @endif" value="{{ $addBag->any() ? old('username') : '' }}" maxlength="60" autocapitalize="none" spellcheck="false" autocomplete="off" required @invalid('username', 'add-username', null, 'add')>
                                <x-field-error field="username" input="add-username" bag="add" />
                                <div class="form-text">What they type to sign in, e.g. “sam”. Not case-sensitive.</div>
                            </div>
                            <div class="form-row">
                                <label class="form-label" for="add-email">Email <span class="form-text">(optional)</span></label>
                                <input type="email" name="email" id="add-email" class="form-control @if($addBag->has('email')) is-invalid @endif" value="{{ $addBag->any() ? old('email') : '' }}" maxlength="255" autocapitalize="none" spellcheck="false" autocomplete="off" @invalid('email', 'add-email', null, 'add')>
                                <x-field-error field="email" input="add-email" bag="add" />
                                <div class="form-text">Needed for sign-in codes on the public address.</div>
                            </div>
                            <div class="form-row">
                                <label class="form-label" for="add-password">First password</label>
                                <input type="password" name="password" id="add-password" class="form-control @if($addBag->has('password')) is-invalid @endif" autocomplete="new-password" minlength="12" required @invalid('password', 'add-password', null, 'add')>
                                <x-field-error field="password" input="add-password" bag="add" />
                                <div class="form-text">At least 12 characters, and not their name. They can change it on their Account page.</div>
                            </div>
                            <div class="acct-actions">
                                <button type="submit" class="btn btn-primary">Add reader</button>
                            </div>
                        </form>
                    </details>
                </div>
            </section>

            <p class="acct-aside-note" id="androidStatus">
                @if(\App\Support\AndroidApp::available())
                    <x-icon name="download" :size="14" />
                    Android app{{ ($v = \App\Support\AndroidApp::version()) ? ' (version ' . $v . ')' : '' }} is available to readers: invite emails link to it.
                @else
                    No Android app to offer readers. To offer one, put the APK at <code>{{ \App\Support\AndroidApp::path() }}</code>.
                @endif
            </p>
        </div>
    </div>
</div>
@endsection

{{-- form[data-confirm] (turn off, delete, cancel invite) asks first: the
     app-wide handler in resources/js/confirm.js (initConfirmForms). --}}
