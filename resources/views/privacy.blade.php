@extends('layouts.app')

@section('title', 'Privacy')

{{-- /privacy (App\Http\Controllers\PrivacyController): what this server
     keeps about the people who use it. Public, also on the public address:
     the Android app's store listing links here. Every statement must stay
     true to the code — change it (and PrivacyController::LAST_UPDATED)
     when what is stored or sent changes. --}}
@php
    $who = $operator ?: 'the person who runs this Novarr server';
@endphp

@section('content')
<div class="auth-page">
    <div class="card auth-card privacy-card">
        <div class="card-body">
            <div class="auth-brand" aria-hidden="true">
                <x-brand-mark :size="40" />
            </div>
            <h1 class="auth-title" id="privacyTitle">Privacy</h1>
            <p class="auth-lead">What this Novarr server keeps about you, and what you can do about it.</p>

            <div class="privacy-text">
                <section id="who" aria-labelledby="privacyWho">
                    <h2 id="privacyWho">Who this is about</h2>
                    <p>This page is about this Novarr server and the apps that connect to it. The server is run by <strong id="privacyOperator">{{ $who }}</strong> (here called "the operator"). The operator holds the data described below and decides who has an account.</p>
                    <p>Novarr is software that people run on their own computers. The makers of Novarr do not run this server and do not receive anything about you from it or from the apps.</p>
                </section>

                <section id="stored" aria-labelledby="privacyStored">
                    <h2 id="privacyStored">What is stored</h2>
                    <h3>Your account</h3>
                    <ul>
                        <li>Your display name, your sign-in name and, if the operator added one, your email address.</li>
                        <li>Your password, stored only as a scrambled hash. Nobody can read it back.</li>
                        <li>Extra sign-in steps you set up: passkeys (only the public part), an authenticator app's secret (encrypted), and one-time recovery codes (stored as hashes).</li>
                        <li>Settings you choose: the address books are sent to with "Send to my Kindle / email", and whether you get the daily summary and app update emails.</li>
                    </ul>
                    <h3>Sign-in records</h3>
                    <ul>
                        <li>Each sign-in and sign-out, failed attempt and account change, with the date, the internet address it came from and the browser or app used.</li>
                        <li>For each browser you are signed in on: its address, its browser name and when it was last used.</li>
                    </ul>
                    <h3>Your devices</h3>
                    <ul>
                        <li>For each app or e-reader you sign in or link: its name (for example the phone's model or "Kindle"), a random id the app makes, and when it was last used. The sign-in key it uses is stored only as a hash.</li>
                        <li>To spot a sign-in from a new device, a scrambled form of a random id kept in your browser or app (never the id itself).</li>
                        <li>Catalogue passwords you make for e-reader apps (stored as hashes).</li>
                    </ul>
                    <h3>Reading and listening</h3>
                    <ul>
                        <li>Which chapters you have read and when, where you stopped in each book, and the device, app or browser and internet address each was read from.</li>
                        <li>Where you are in each audiobook, your audiobook bookmarks, and how long you listened each hour.</li>
                        <li>The figures on your Stats page are worked out from these.</li>
                        <li>The operator can see what each reader reads and listens to, and from which device, on the server's Readers pages.</li>
                    </ul>
                    <h3>What you add</h3>
                    <ul>
                        <li>Highlights and the notes on them. They are not shown on the operator's Readers pages.</li>
                        <li>Your reading lists, including Want to read and Favourites.</li>
                        <li>Requests for books, with any note or link you add, and the replies about them. A reader who joins your request ("Me too") can see your display name on it.</li>
                        <li>Books and audiobooks you upload, or send to the server's books email address. The operator sees who uploaded each one.</li>
                    </ul>
                    <h3>Cookies</h3>
                    <p>The website uses cookies only to keep you signed in, to protect its forms, and to recognise your browser (for the sign-in records and for "continue where you left off" across devices). There are no advertising or tracking cookies.</p>
                    <h3>Server logs</h3>
                    <p>The server's own logs can contain your email address (when an email to you is sent or fails) and other technical details. How long those logs are kept depends on how the operator set up the server.</p>
                </section>

                <section id="device" aria-labelledby="privacyDevice">
                    <h2 id="privacyDevice">What the apps keep on your phone or e-reader</h2>
                    <ul>
                        <li>The Android and iPhone apps keep their sign-in key encrypted on the device (the Android Keystore, the iPhone Keychain), along with your settings, a copy of what you open, and the books and audiobooks you download to read offline. Reading progress made offline waits on the device until it can be sent.</li>
                        <li>The Android app keeps its data out of Android's cloud backup.</li>
                        <li>The Android app asks for permission to show notifications (for example when new chapters are out). The version downloaded from this server can also update itself: Android asks you once to allow it to install apps.</li>
                        <li>The Kindle / KOReader plugin keeps its link key in KOReader's settings on the e-reader, along with what it downloads.</li>
                        <li>In a web browser, the website can keep copies of pages and chapters so they open offline.</li>
                        <li>Removing the app from your phone removes what it keeps there.</li>
                    </ul>
                </section>

                <section id="sent" aria-labelledby="privacySent">
                    <h2 id="privacySent">What is sent elsewhere</h2>
                    <ul>
                        <li><strong>Book catalogues.</strong> To find books, covers and details, the server looks them up in outside catalogues, such as Audible, Audnexus, Hardcover, Google Books, Open Library, Apple Books, Comic Vine and the sites the books come from. These lookups carry only book titles, authors, the words you type when searching for a book to request, and the catalogues' own ids. They never carry your name, email address or anything else about your account. A book link you paste into a request is opened by the server.</li>
                        <li><strong>Emails.</strong> Emails to you (sign-in codes, a new sign-in alert, replies about your requests and uploads, the daily summary, app update news, books you send to your Kindle or email) go out through the mail service the operator chose.</li>
                        <li><strong>Notifications to the operator.</strong> If the operator has set up a notification service (such as Discord or ntfy), the server posts short messages there, for example your display name and a book's title when you request or upload one.</li>
                        <li><strong>Password check.</strong> When you choose a new password, the server checks that it has not appeared in a known data leak (Have I Been Pwned). Only the first 5 characters of a hash of the password are sent, never the password.</li>
                        <li><strong>Internet access.</strong> If the server is reachable from the internet, the operator may route it through a service such as Cloudflare. Its sign-in page may then show Cloudflare's human check (Turnstile), which receives your internet address.</li>
                        <li>Nothing about you is sold or shared for advertising. The website and the apps contain no advertising and no analytics or tracking.</li>
                    </ul>
                </section>

                <section id="kept" aria-labelledby="privacyKept">
                    <h2 id="privacyKept">How long it is kept</h2>
                    <ul>
                        <li>Your account and what is stored with it are kept as long as your account exists.</li>
                        @if($authLogDays > 0)
                            <li id="privacyAuthLogDays">Sign-in records are kept for {{ $authLogDays }} {{ $authLogDays === 1 ? 'day' : 'days' }}. The internet addresses stored with your reading are cleared after the same {{ $authLogDays }} {{ $authLogDays === 1 ? 'day' : 'days' }}.</li>
                        @else
                            <li id="privacyAuthLogDays">This server keeps sign-in records, and the internet addresses stored with your reading, until the operator removes them.</li>
                        @endif
                        <li>Signed-in browsers that have not been used for a while are forgotten, and unused "remember me" sign-ins expire after 30 days.</li>
                        <li>By default the server makes a backup every night and keeps backups for about four months (one a day for a week, one a week for a month, then one a month for three months). Something deleted stays in older backups until they are removed. The operator may also keep other copies.</li>
                    </ul>
                </section>

                <section id="choices" aria-labelledby="privacyChoices">
                    <h2 id="privacyChoices">Your choices</h2>
                    <ul>
                        <li>On your Account page you can change your display name and password, see your recent sign-ins, sign out other browsers, remove apps and devices, and turn the daily summary and app update emails off. To change your email address, ask the operator.</li>
                        <li>The daily summary and app update emails each have a link to stop them.</li>
                    </ul>
                    <h3 id="delete">Deleting your account</h3>
                    <p>Ask {{ $who }} to delete your account. Deleting it removes:</p>
                    <ul>
                        <li>your account, its password and sign-in steps, and every signed-in browser, app and linked device;</li>
                        <li>what you have read, your places in books and audiobooks, your listening time, highlights, audiobook bookmarks and reading lists;</li>
                        <li>your requests (and the replies about them), and your audiobook uploads with their files.</li>
                    </ul>
                    <p>Some things stay:</p>
                    <ul>
                        <li>Books and audiobooks you uploaded that the operator added to the library stay in the library.</li>
                        <li>A book file you uploaded that was still waiting for the operator can stay on the server until the operator removes it.</li>
                        <li>Sign-in records stay until they age out as described above, with a record that the account was deleted (its name and sign-in name).</li>
                        <li>Backups and logs keep what they hold until they are removed.</li>
                    </ul>
                    <p>The operator can also turn an account off instead. That signs it out everywhere and stops it signing in, but keeps everything stored with it.</p>
                </section>

                <section id="children" aria-labelledby="privacyChildren">
                    <h2 id="privacyChildren">Children</h2>
                    <p>Novarr is not made for children. Nobody can sign up: accounts are only made by the operator, by invitation.</p>
                </section>

                <section id="contact" aria-labelledby="privacyContact">
                    <h2 id="privacyContact">Contact</h2>
                    @if($contact)
                        <p>For questions about your data, or to have it deleted, contact {{ $who }}:
                            @if($contact['href'])
                                <a href="{{ $contact['href'] }}" id="privacyContactLink" @unless(str_starts_with($contact['href'], 'mailto:')) rel="noopener" @endunless>{{ $contact['text'] }}</a>.
                            @else
                                <span id="privacyContactText">{{ $contact['text'] }}</span>.
                            @endif
                        </p>
                    @else
                        <p id="privacyContactFallback">For questions about your data, or to have it deleted, ask {{ $who }}. If you do not know how to reach them, ask the person who invited you.</p>
                    @endif
                </section>

                <p class="privacy-updated" id="privacyUpdated">Last updated: {{ $lastUpdated }}</p>
            </div>
        </div>
    </div>
</div>
@endsection
