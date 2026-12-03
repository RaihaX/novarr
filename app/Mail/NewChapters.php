<?php

namespace App\Mail;

use App\Http\Helpers\LibraryMedium;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class NewChapters extends Mailable
{
    use Queueable, SerializesModels;

    /** Novel rows rendered in the email; the rest are linked to Activity. */
    public const NOVEL_LIMIT = 25;

    /**
     * Payload: ['since', 'chapters', 'completed', 'attention'] plus, from the
     * daily summary, ['continue', 'stats', 'novels', 'summary_time',
     * 'stalled' (DownloadLanes::stalled() rows; missing = none)]. A flat
     * list of chapter rows (the legacy shape) is still accepted.
     *
     * A reader's summary adds 'reader' => ['name', 'home_url',
     * 'account_url', 'unsubscribe_url']: the views then show no attention,
     * stalled sources, Queued / Needs attention figures, or links to the
     * admin pages (Activity, Settings, Health).
     */
    public $mailData;

    public function __construct($mailData)
    {
        $this->mailData = $mailData;
    }

    public function build()
    {
        $view = $this->viewData();

        return $this->subject($this->summarySubject($view))
            ->view('emails.newchapters')
            ->text('emails.newchapters_text')
            ->with([
                'data' => $this->mailData,
                'v' => $view,
            ]);
    }

    /**
     * One normalised view model for both the HTML and the plain-text part,
     * whichever payload shape came in.
     */
    public function viewData(): array
    {
        $data = is_array($this->mailData) ? $this->mailData : [];
        $legacy = $data !== [] && array_is_list($data);
        $reader = $legacy || !is_array($data['reader'] ?? null) ? null : $data['reader'];

        $chapters = $legacy ? $data : ($data['chapters'] ?? []);
        $completed = $legacy ? [] : ($data['completed'] ?? []);
        // Never in a reader's email, whatever the payload says.
        $attention = $legacy || $reader ? [] : ($data['attention'] ?? []);
        $stalled = $legacy || $reader ? [] : array_values((array) ($data['stalled'] ?? []));
        $novels = $legacy ? null : ($data['novels'] ?? null);

        // Older callers send only flat chapter rows: fold them into one row
        // per novel (no ids, so no links or progress).
        if ($novels === null) {
            $novels = collect($chapters)
                ->groupBy('novel')
                ->map(fn($rows, $name) => [
                    'id' => null,
                    'name' => (string) $name,
                    'url' => null,
                    'source' => null,
                    'count' => $rows->count(),
                    'notes' => 0,
                    'first' => (float) $rows->min(fn($r) => (float) ($r['chapter'] ?? 0)),
                    'last' => (float) $rows->max(fn($r) => (float) ($r['chapter'] ?? 0)),
                    'percent' => null,
                    'read_from' => null,
                    'read_from_url' => null,
                ])
                ->sortByDesc('count')
                ->values()
                ->all();
        }

        $newChapters = array_sum(array_column($novels, 'count')) ?: count($chapters);

        // Novels and manga get their own sections. A row without a medium
        // (older callers, the legacy shape) is a novel.
        $manga = array_values(array_filter($novels, fn($row) => ($row['medium'] ?? 'novel') === 'manga'));
        $novels = array_values(array_filter($novels, fn($row) => ($row['medium'] ?? 'novel') !== 'manga'));

        $stats = ($reader ? ['queued' => null, 'attention' => 0, 'stalled' => 0] : []) + ($data['stats'] ?? []) + [
            'new_chapters' => $newChapters,
            'novels_updated' => count($novels),
            'manga_updated' => count($manga),
            'manga_chapters' => array_sum(array_column($manga, 'count')),
            'completed' => count($completed),
            'queued' => null,
            'attention' => count($attention),
            'stalled' => count($stalled),
        ];

        return [
            'since' => $legacy ? null : ($data['since'] ?? null),
            'continue' => $legacy ? null : ($data['continue'] ?? null),
            'stats' => $stats,
            'novels' => array_slice($novels, 0, self::NOVEL_LIMIT),
            'more_novels' => max(0, count($novels) - self::NOVEL_LIMIT),
            'manga' => array_slice($manga, 0, self::NOVEL_LIMIT),
            'more_manga' => max(0, count($manga) - self::NOVEL_LIMIT),
            'completed' => $completed,
            'attention' => $attention,
            'stalled' => $stalled,
            'summary_time' => $legacy ? setting('summary_time', '08:00') : ($data['summary_time'] ?? setting('summary_time', '08:00')),
            'date' => now()->timezone(config('app.timezone')),
            'reader' => $reader,
            'links' => $reader ? [
                'home' => $reader['home_url'] ?? static::readerUrl('home'),
                'account' => $reader['account_url'] ?? static::readerUrl('account'),
                'unsubscribe' => $reader['unsubscribe_url'] ?? null,
            ] : [
                'home' => route('home'),
                'activity' => route('activity.index'),
                'settings' => route('settings.index'),
                'health' => route('health.index') . '#attentionPanel',
            ],
        ];
    }

    /**
     * A link in a reader's email: on the public address when one is set up
     * (readers are away from the home network), else the normal route().
     */
    public static function readerUrl(string $name, mixed $parameters = []): string
    {
        $base = \App\Support\PublicAddress::url();

        return $base !== null ? $base . route($name, $parameters, false) : route($name, $parameters);
    }

    /** "Chapters 2,990 to 3,207" / "Chapter 12" ("Issues 3 to 5" on a comic) — whole numbers without decimals. */
    public static function chapterRange(array $novel): string
    {
        $fmt = fn(float $n) => fmod($n, 1.0) === 0.0
            ? number_format($n)
            : rtrim(rtrim(number_format($n, 2), '0'), '.');
        $medium = $novel['series_medium'] ?? null;

        return $novel['first'] == $novel['last']
            ? ucfirst(LibraryMedium::unit($medium)) . ' ' . $fmt($novel['first'])
            : ucfirst(LibraryMedium::unit($medium, 2)) . ' ' . $fmt($novel['first']) . ' to ' . $fmt($novel['last']);
    }

    /** "Chapter 3,208" style label for a single chapter number. */
    public static function chapterNumber(float $n): string
    {
        return fmod($n, 1.0) === 0.0 ? number_format($n) : rtrim(rtrim(number_format($n, 2), '0'), '.');
    }

    /**
     * "Novarr · 382 new chapters in 12 novels and 4 manga · 1 completed ·
     * 3 need attention · 1 source not downloading", zero parts omitted.
     */
    protected function summarySubject(?array $view = null): string
    {
        $s = ($view ?? $this->viewData())['stats'];
        $plural = fn(int $n, string $one, string $many) => $n === 1 ? $one : $many;

        $parts = [];

        if (($n = (int) $s['new_chapters']) > 0) {
            $novels = (int) $s['novels_updated'];
            $manga = (int) ($s['manga_updated'] ?? 0);
            $in = array_filter([
                $novels > 0 ? number_format($novels) . ' ' . $plural($novels, 'novel', 'novels') : null,
                $manga > 0 ? number_format($manga) . ' manga' : null, // same in the plural
            ]);
            $parts[] = number_format($n) . ' new ' . $plural($n, 'chapter', 'chapters')
                . ($in ? ' in ' . implode(' and ', $in) : '');
        }

        if (($n = (int) $s['completed']) > 0) {
            $parts[] = $n . ' completed';
        }

        if (($n = (int) $s['attention']) > 0) {
            $parts[] = $n . ' ' . $plural($n, 'needs', 'need') . ' attention';
        }

        if (($n = (int) ($s['stalled'] ?? 0)) > 0) {
            $parts[] = $n . ' ' . $plural($n, 'source', 'sources') . ' not downloading';
        }

        return 'Novarr · ' . ($parts ? implode(' · ', $parts) : 'Nothing new');
    }
}
