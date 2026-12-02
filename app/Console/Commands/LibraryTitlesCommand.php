<?php

namespace App\Console\Commands;

use App\Audiobook;
use App\Audiobooks\AudiobookNaming;
use App\Books\BookLibrary;
use App\Books\BookSeries;
use App\Http\Helpers\CacheHelper;
use App\Novel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The library's naming (App\Books\TitleNaming) for what is already here:
 * plain titles, the series and number in their own fields.
 *
 *   library:titles                     list what would change (a dry run: nothing is written)
 *   library:titles --apply             change it
 *   library:titles --kind=audiobooks   only audiobooks (books, all)
 *
 * Audiobooks go through App\Audiobooks\AudiobookNaming (the files' title
 * kept in original_title); books (medium 'book' only: web novels, manga and
 * comics keep their names) through BookLibrary::naming(), as an import
 * names them (the old name joins alternative_titles; the owner's series is
 * never touched). One line per row that changes, then the totals. Running
 * it again changes nothing. Not scheduled: the owner runs it.
 */
class LibraryTitlesCommand extends Command
{
    protected $signature = 'library:titles
        {--apply : Write the changes (without it: a dry run)}
        {--kind=all : audiobooks, books or all}';

    protected $description = 'Name audiobooks and books the library\'s way: plain titles, series and number in their own fields';

    public function handle(AudiobookNaming $naming): int
    {
        $kind = strtolower(trim((string) $this->option('kind')));
        if (!in_array($kind, ['all', 'audiobooks', 'books'], true)) {
            $this->error('--kind is audiobooks, books or all.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $counts = ['audiobooks' => 0, 'books' => 0];

        if ($kind !== 'books') {
            // Not removed ones only (the SoftDeletes scope).
            foreach (Audiobook::query()->orderBy('id')->cursor() as $audiobook) {
                $changes = $naming->plan($audiobook);
                if ($changes === []) {
                    continue;
                }
                $counts['audiobooks']++;
                $this->line($this->describe('audiobook', (int) $audiobook->id, (string) $audiobook->title, $changes, $audiobook->series));
                if ($apply) {
                    $naming->apply($audiobook);
                }
            }
        }

        if ($kind !== 'audiobooks') {
            $books = Novel::books()->orderBy('id')->get(['id', 'name', 'series', 'series_index', 'series_source', 'alternative_titles']);
            foreach ($books as $book) {
                $changes = self::bookChanges($book);
                if ($changes === []) {
                    continue;
                }
                $counts['books']++;
                $this->line($this->describe('book', (int) $book->id, (string) $book->name, $changes + ['title' => $changes['name'] ?? null], $book->series));
                if ($apply) {
                    if (array_key_exists('alternative_titles', $changes)) {
                        $changes['alternative_titles'] = json_encode($changes['alternative_titles'], JSON_UNESCAPED_UNICODE);
                    }
                    // No updated_at: naming is no edit of the book.
                    DB::table('novels')->where('id', $book->id)->update($changes);
                    CacheHelper::clearNovelCache((int) $book->id);
                }
            }
        }

        $total = "{$counts['audiobooks']} " . ($counts['audiobooks'] === 1 ? 'audiobook' : 'audiobooks')
            . " and {$counts['books']} " . ($counts['books'] === 1 ? 'book' : 'books');
        $this->info($apply ? "{$total} renamed." : "{$total} would change. Nothing was written: run with --apply to change them.");

        return self::SUCCESS;
    }

    /**
     * The columns of $book that BookLibrary::naming() changes (name,
     * alternative_titles, series, series_index, series_source); empty when
     * it is already named the library's way.
     *
     * @return array<string, mixed>
     */
    public static function bookChanges(Novel $book): array
    {
        $named = BookLibrary::naming((string) $book->name, $book->series, $book->series_index, $book->series_source,
            array_values(array_filter((array) ($book->alternative_titles ?? []), 'is_string')));
        $changes = [];
        if ($named['name'] !== (string) $book->name) {
            $changes['name'] = $named['name'];
            $changes['alternative_titles'] = $named['alternative_titles'];
        }
        if ($named['series_source'] !== null) {
            if ($named['series'] !== $book->series) {
                $changes['series'] = $named['series'];
            }
            if (BookSeries::index($named['series_index']) !== BookSeries::index($book->series_index)) {
                $changes['series_index'] = BookSeries::index($named['series_index']);
            }
            if ($named['series_source'] !== $book->series_source) {
                $changes['series_source'] = $named['series_source'];
            }
        }

        return $changes;
    }

    /** "audiobook #12: Evershore: Skyward Flight: Novella 3 → Evershore · series Skyward Flight #3". */
    private function describe(string $kind, int $id, string $old, array $changes, ?string $series): string
    {
        $line = "{$kind} #{$id}: {$old}";
        if (($changes['title'] ?? null) !== null) {
            $line .= " \u{2192} {$changes['title']}";
        }
        if (array_key_exists('series', $changes) || array_key_exists('series_index', $changes)) {
            $line .= ' · series ' . BookSeries::label($changes['series'] ?? $series, $changes['series_index'] ?? null);
        }

        return $line;
    }
}
