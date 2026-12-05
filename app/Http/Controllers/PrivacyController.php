<?php

namespace App\Http\Controllers;

/**
 * GET /privacy — what this Novarr server keeps about the people who use it,
 * what the apps keep on the device, what leaves the server, how long it is
 * kept and how to have it removed. Public (no sign-in, also on the public
 * address): the Android app's store listing links here, and a store
 * reviewer has no account. Throttled per address like the app's page.
 *
 * Every Novarr server is run by its owner (the operator), who holds the
 * readers' data, so the page speaks for this server: the operator and the
 * contact come from config (novarr.privacy.*), the sign-in history's
 * retention from novarr.auth_log_days. When the code changes what is
 * stored or sent, change resources/views/privacy.blade.php and LAST_UPDATED.
 */
class PrivacyController extends Controller
{
    /** When the page's text last changed (shown as "Last updated"). */
    public const LAST_UPDATED = '5 December 2026';

    public function show()
    {
        return response()->view('privacy', [
            'operator' => config('novarr.privacy.operator'),
            'contact' => static::contact(config('novarr.privacy.contact')),
            'authLogDays' => max(0, (int) config('novarr.auth_log_days', 180)),
            'lastUpdated' => self::LAST_UPDATED,
        ])->header('Cache-Control', 'no-cache, private');
    }

    /**
     * The configured contact as ['text', 'href']: an email address becomes
     * a mailto: link, an http(s) URL a link; anything else is shown as
     * written, without a link (never guessed). Null when none is set.
     *
     * @return array{text: string, href: ?string}|null
     */
    public static function contact(mixed $value): ?array
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return null;
        }

        $email = preg_replace('/^mailto:/i', '', $value);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            return ['text' => $email, 'href' => 'mailto:' . $email];
        }

        if (preg_match('#^https?://#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false) {
            return ['text' => $value, 'href' => $value];
        }

        return ['text' => $value, 'href' => null];
    }
}
