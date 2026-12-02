<?php

namespace App\Console\Commands;

use App\Audiobook;
use App\Audiobooks\AudiobookLanguage;
use App\Audiobooks\ForeignAudiobooks;
use Illuminate\Console\Command;

/**
 * The language of the audiobooks already here (App\Audiobooks\
 * AudiobookLanguage::detect(), from what is stored: names, chapter titles,
 * description; the files' tags are read at import only).
 *
 *   audiobooks:languages           list the ones it would mark as another
 *                                  language than the library's (a dry run)
 *   audiobooks:languages --apply   store every language found, and for a
 *                                  foreign one do what an import does
 *                                  (ForeignAudiobooks::consequences(): its
 *                                  grab noted and blocklisted, the book's
 *                                  audiobook and its requests wanted again;
 *                                  a reader's request stays pending)
 *
 * Only audiobooks without a language; never the owner's choice. One line
 * per foreign one ("#10 Starsight (ungekürzt): German, from its name"),
 * then the totals. Running it again changes nothing. Not scheduled.
 */
class AudiobookLanguagesCommand extends Command
{
    protected $signature = 'audiobooks:languages
        {--apply : Store the languages and re-open the wants (without it: a dry run)}';

    protected $description = 'Find the language of every audiobook that has none; another language than the library\'s is marked and wanted again';

    public function handle(ForeignAudiobooks $foreign): int
    {
        $apply = (bool) $this->option('apply');
        $counts = ['foreign' => 0, 'library' => 0, 'unknown' => 0];

        $audiobooks = Audiobook::query()->whereNull('language')
            ->where(fn($q) => $q->whereNull('language_source')->orWhere('language_source', '!=', AudiobookLanguage::SOURCE_MANUAL))
            ->orderBy('id')->get();
        foreach ($audiobooks as $audiobook) {
            $found = AudiobookLanguage::detect(AudiobookLanguage::factsFor($audiobook));
            if ($found === null) {
                $counts['unknown']++;

                continue;
            }
            $isForeign = AudiobookLanguage::foreignCode($found['language']) !== null;
            $counts[$isForeign ? 'foreign' : 'library']++;
            if ($isForeign) {
                $this->line("#{$audiobook->id} {$audiobook->title}: " . AudiobookLanguage::name($found['language']) . ', ' . self::reason($found['source']));
            }
            if ($apply) {
                $audiobook->forceFill(['language' => $found['language'], 'language_source' => $found['source']])->save();
                if ($isForeign) {
                    $foreign->consequences($audiobook);
                }
            }
        }

        $total = "{$counts['foreign']} " . ($counts['foreign'] === 1 ? 'audiobook' : 'audiobooks') . ' in another language than the library\'s'
            . ", {$counts['library']} in its language, {$counts['unknown']} unknown";
        $this->info($apply
            ? "{$total}. Stored; the wants of the other-language ones are open again."
            : "{$total}. Nothing was written: run with --apply to store them.");

        return self::SUCCESS;
    }

    private static function reason(string $source): string
    {
        return match ($source) {
            AudiobookLanguage::SOURCE_NAME => 'from its name',
            AudiobookLanguage::SOURCE_TAGS => 'from its files\' tags',
            AudiobookLanguage::SOURCE_TEXT => 'from its chapter titles and description',
            AudiobookLanguage::SOURCE_AUDIBLE => 'from Audible',
            default => 'from ' . $source,
        };
    }
}
