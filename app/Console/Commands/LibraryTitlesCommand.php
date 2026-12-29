<?php

namespace App\Console\Commands;

use App\Audiobook;
use App\Audiobooks\AudiobookNaming;
use App\Books\BookLibrary;
use App\Books\BookSeries;
use App\Books\TitleNaming;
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
 *
 * A rename never makes two works by one author look the same
 * (TitleNaming::collides(), books among books, audiobooks among
 * audiobooks): "Desire: A LitRPG Adventure (Volume 1)" and "(Volume 2)"
 * would both be "Desire: A LitRPG Adventure", so both are kept as they
 * are, each on its own "kept:" line and counted on the last line.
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
        $kept = 0;

        if ($kind !== 'books') {
            // Not removed ones only (the SoftDeletes scope).
            $audiobooks = Audiobook::query()->orderBy('id')->get();
            $plans = [];
            foreach ($audiobooks as $audiobook) {
                $plans[$audiobook->id] = $naming->plan($audiobook, false);
            }
            $clashes = self::clashes($audiobooks->map(fn(Audiobook $a) => [
                'id' => (int) $a->id, 'title' => (string) $a->title, 'author' => $a->author, 'new' => $plans[$a->id]['title'] ?? null,
            ])->all());
            foreach ($audiobooks as $audiobook) {
                $changes = $plans[$audiobook->id];
                if ($changes === []) {
                    continue;
                }
                if (isset($clashes[$audiobook->id])) {
                    $kept++;
                    $this->line($this->keptLine('audiobook', $audiobook->id, (string) $audiobook->title, $changes['title'], $clashes[$audiobook->id], 'audiobooks', $audiobook->author));
                    continue;
                }
                $counts['audiobooks']++;
                $this->line($this->describe('audiobook', (int) $audiobook->id, (string) $audiobook->title, $changes, $audiobook->series, $audiobook->series_index));
                if ($apply) {
                    $audiobook->forceFill($changes)->save();
                }
            }
        }

        if ($kind !== 'audiobooks') {
            $books = Novel::books()->orderBy('id')->get(['id', 'name', 'author', 'series', 'series_index', 'series_source', 'alternative_titles']);
            $plans = [];
            foreach ($books as $book) {
                $plans[$book->id] = self::bookChanges($book);
            }
            $clashes = self::clashes($books->map(fn(Novel $b) => [
                'id' => (int) $b->id, 'title' => (string) $b->name, 'author' => $b->author, 'new' => $plans[$b->id]['name'] ?? null,
            ])->all());
            foreach ($books as $book) {
                $changes = $plans[$book->id];
                if ($changes === []) {
                    continue;
                }
                if (isset($clashes[$book->id])) {
                    $kept++;
                    $this->line($this->keptLine('book', $book->id, (string) $book->name, $changes['name'], $clashes[$book->id], 'books', $book->author));
                    continue;
                }
                $counts['books']++;
                $this->line($this->describe('book', (int) $book->id, (string) $book->name, $changes + ['title' => $changes['name'] ?? null], $book->series, $book->series_index));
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
        $line = $apply ? "{$total} renamed." : "{$total} would change. Nothing was written: run with --apply to change them.";
        if ($kept > 0) {
            $line .= " {$kept} kept as " . ($kept === 1 ? 'it is' : 'they are') . ': the new title would not be unique.';
        }
        $this->info($line);

        return self::SUCCESS;
    }

    /**
     * The works whose rename would make two works by one author look the
     * same (TitleNaming::collides()): the new title is another work's
     * current title, or the new title another work gets in this run. All
     * the works of such a group keep their titles. Works with no new title
     * are only compared by their current one.
     *
     * @param  list<array{id: int, title: string, author: ?string, new: ?string}>  $works
     * @return array<int, int> id of a work kept => how many works would have its new title
     */
    public static function clashes(array $works): array
    {
        // Every work by the title it would end up with (the new one, else its own), and by its current one.
        $byKey = [];
        foreach ($works as $work) {
            foreach (array_unique([TitleNaming::titleKey($work['title']), TitleNaming::titleKey((string) ($work['new'] ?? $work['title']))]) as $key) {
                $byKey[$key][] = $work;
            }
        }
        $clashes = [];
        foreach ($works as $work) {
            if ($work['new'] === null) {
                continue;
            }
            $same = 1;
            foreach ($byKey[TitleNaming::titleKey($work['new'])] ?? [] as $other) {
                if ($other['id'] === $work['id']) {
                    continue;
                }
                $theirs = array_filter([$other['title'], $other['new']]);
                foreach ($theirs as $title) {
                    if (TitleNaming::collides($work['new'], $work['author'], $title, $other['author'])) {
                        $same++;
                        break;
                    }
                }
            }
            if ($same > 1) {
                $clashes[$work['id']] = $same;
            }
        }

        return $clashes;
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

    /**
     * "audiobook #12: Evershore: Skyward Flight: Novella 3 → Evershore · series Skyward Flight #3"
     * (a series the run sets), or "… → Butcher & Blackbird · series The Ruinous Love Trilogy #1
     * (unchanged)" (the series the work already has, so a line can be judged by itself).
     */
    private function describe(string $kind, int $id, string $old, array $changes, ?string $series, $index): string
    {
        $line = "{$kind} #{$id}: {$old}";
        if (($changes['title'] ?? null) !== null) {
            $line .= " \u{2192} {$changes['title']}";
        }
        if (array_key_exists('series', $changes) || array_key_exists('series_index', $changes)) {
            $line .= ' · series ' . BookSeries::label($changes['series'] ?? $series, $changes['series_index'] ?? $index);
        } elseif (trim((string) $series) !== '') {
            $line .= ' · series ' . BookSeries::label($series, $index) . ' (unchanged)';
        }

        return $line;
    }

    /** 'book #979: Desire: A LitRPG Adventure (Volume 1) kept: "Desire: A LitRPG Adventure" would be the title of 2 books by Cameron Milan'. */
    private function keptLine(string $kind, int $id, string $old, string $new, int $same, string $plural, ?string $author): string
    {
        $by = trim((string) $author) !== '' ? "by {$author}" : 'with no author';

        return "{$kind} #{$id}: {$old} kept: \"{$new}\" would be the title of {$same} {$plural} {$by}";
    }
}
