<?php

namespace Tests\Unit;

use App\Audiobooks\AudiobookLanguage;
use App\Downloads\ReleaseRanking;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An audiobook's language from what is known of it
 * (App\Audiobooks\AudiobookLanguage::detect(), pure): Audible or a foreign
 * tag first, then a marker in a name, then a clear stop-word vote of its
 * text; an English tag last. Unknown (null) counts as the library's.
 */
class AudiobookLanguageTest extends TestCase
{
    /** [title, source name, work title, expected language or null] */
    public static function names(): array
    {
        return [
            // The production case: the umlaut dropped by the release name.
            'the real release' => ['Starsight (ungekürzt)', 'Brandon Sanderson - Claim the Stars 2 - Starsight (ungekrzt)', 'Starsight', 'de'],
            'the release name alone' => ['Starsight', 'Brandon Sanderson - Claim the Stars 2 - Starsight (ungekrzt)', null, 'de'],
            'ungekürzt in the title' => ['Starsight (ungekürzt)', null, null, 'de'],
            'ungekuerzt' => ['Der Weg der Könige', 'Sanderson - Der Weg der Koenige (ungekuerzt)', null, 'de'],
            'Hörspiel' => ['Die drei ??? 1', 'Die drei Fragezeichen 001 Hörspiel', null, 'de'],
            'Lesung' => ['Mistborn', 'Mistborn - Lesung', null, 'de'],
            'gekürzt' => ['Mistborn (gekürzt)', null, null, 'de'],
            'French: lu par' => ['Le Petit Prince', 'Le Petit Prince lu par Gérard Philipe', null, 'fr'],
            'French: version intégrale' => ['Dune', 'Dune (version intégrale)', null, 'fr'],
            'Spanish: narrado por' => ['El nombre del viento', 'El nombre del viento narrado por Jose', null, 'es'],
            'Spanish: íntegra' => ['Dune', 'Dune (íntegra)', null, 'es'],
            'Italian: letto da' => ['Il nome della rosa', 'Il nome della rosa letto da Pino', null, 'it'],
            'Italian: edizione integrale' => ['Dune', 'Dune edizione integrale', null, 'it'],
            'Dutch: onverkort' => ['Dune', 'Dune (onverkort)', null, 'nl'],
            'Dutch: voorgelezen' => ['Dune', 'Dune voorgelezen door Jan', null, 'nl'],
            'GERMAN tag in a release' => ['Skyward', 'Skyward.German.Audiobook.M4B', null, 'de'],
            'English marker' => ['Skyward', 'Skyward (English, Unabridged)', null, 'en'],
            'German beside English: German' => ['Skyward', 'Skyward German English', null, 'de'],
            // English names stay unknown.
            'plain English' => ['Starsight', 'Brandon Sanderson - Skyward 2 - Starsight (Unabridged)', 'Starsight', null],
            'English with a narrator' => ['The Way of Kings', 'The Way of Kings read by Michael Kramer', null, null],
            'a long English title' => ['Evershore', 'Evershore: Skyward Flight: Novella 3', null, null],
            'unabridged' => ['Project Hail Mary (Unabridged)', 'Project.Hail.Mary.2021.Unabridged.M4B', null, null],
            // A marker word that is part of the work's own title is not a marker.
            'The German Girl' => ['The German Girl', 'Armando Lucas Correa - The German Girl (Unabridged)', null, null],
            'the work title guards the release' => ['The Lesung Affair', 'The Lesung Affair', 'The Lesung Affair', null],
            'French Lessons' => ['French Lessons', 'Peter Mayle - French Lessons', 'French Lessons', null],
        ];
    }

    #[DataProvider('names')]
    public function test_a_name_marks_the_language(string $title, ?string $source, ?string $work, ?string $expected): void
    {
        $found = AudiobookLanguage::detect(['title' => $title, 'source_name' => $source, 'work_title' => $work]);
        $this->assertSame($expected, $found['language'] ?? null);
        if ($expected !== null) {
            $this->assertSame(AudiobookLanguage::SOURCE_NAME, $found['source']);
        }
    }

    public function test_the_downloads_ranking_reads_the_same_list(): void
    {
        $words = ReleaseRanking::words('Brandon Sanderson - Claim the Stars 2 - Starsight (ungekrzt)');
        $this->assertSame(['de' => 'ungekrzt'], ReleaseRanking::languageMarkers($words, ReleaseRanking::words('Starsight')));
        $this->assertSame([], ReleaseRanking::languageMarkers(ReleaseRanking::words('The German Girl'), ReleaseRanking::words('The German Girl')));
        $this->assertSame(['fr' => 'lu par'], ReleaseRanking::languageMarkers(ReleaseRanking::words('Dune lu par X'), []));
        $this->assertSame('German', ReleaseRanking::languageName('de'));
    }

    public function test_audible_and_a_foreign_tag_come_first(): void
    {
        $german = ['title' => 'Starsight (ungekürzt)'];
        $this->assertSame(['language' => 'en', 'source' => 'audible'], AudiobookLanguage::detect($german + ['audible' => 'english']));
        $this->assertSame(['language' => 'de', 'source' => 'audible'], AudiobookLanguage::detect(['title' => 'Starsight', 'audible' => 'german']));
        $this->assertSame(['language' => 'fr', 'source' => 'tags'], AudiobookLanguage::detect($german + ['tags' => ['language' => 'fre']]));
        $this->assertSame(['language' => 'de', 'source' => 'tags'], AudiobookLanguage::detect(['title' => 'Starsight', 'tags' => ['language' => 'deu']]));
        $this->assertNull(AudiobookLanguage::detect(['title' => 'Starsight', 'tags' => ['language' => 'und']]), 'und is no language');
    }

    public function test_an_english_tag_counts_only_when_nothing_else_does(): void
    {
        // Tools stamp "eng" on any file: the name's marker wins.
        $this->assertSame(['language' => 'de', 'source' => 'name'], AudiobookLanguage::detect(['title' => 'Starsight (ungekürzt)', 'tags' => ['language' => 'eng']]));
        $this->assertSame(['language' => 'de', 'source' => 'text'], AudiobookLanguage::detect([
            'title' => 'Starsight', 'tags' => ['language' => 'eng'],
            'description' => 'Die Geschichte geht weiter. Spensa ist nicht mehr auf der Erde, und sie wird mit der Flotte auf die Reise gehen, die das Ende ist.',
        ]));
        $this->assertSame(['language' => 'en', 'source' => 'tags'], AudiobookLanguage::detect(['title' => 'Starsight', 'tags' => ['language' => 'eng']]));
    }

    public function test_the_text_votes_only_when_one_language_clearly_wins(): void
    {
        $chapters = fn(string $word, int $n) => array_map(fn($i) => "{$word} {$i}", range(1, $n));
        $this->assertSame(['language' => 'de', 'source' => 'text'], AudiobookLanguage::detect(['title' => 'Starsight', 'chapters' => $chapters('Kapitel', 30)]));
        $this->assertSame(['language' => 'en', 'source' => 'text'], AudiobookLanguage::detect(['title' => 'Starsight', 'chapters' => $chapters('Chapter', 30)]));
        $this->assertSame(['language' => 'fr', 'source' => 'text'], AudiobookLanguage::detect(['title' => 'Dune', 'chapters' => $chapters('Chapitre', 12)]));
        $this->assertNull(AudiobookLanguage::detect(['title' => 'Starsight', 'chapters' => $chapters('Kapitel', 5)]), 'too few words');
        $this->assertNull(AudiobookLanguage::detect(['title' => 'Starsight', 'chapters' => $chapters('Track', 30)]), 'no words of any language');
        $this->assertNull(AudiobookLanguage::detect(['title' => 'Starsight', 'chapters' => array_merge($chapters('Kapitel', 10), $chapters('Chapter', 8))]), 'no clear winner');
        $this->assertNull(AudiobookLanguage::vote([]));
    }

    public function test_codes_from_tags_and_catalogues(): void
    {
        foreach (['de' => 'de', 'ger' => 'de', 'deu' => 'de', 'de-DE' => 'de', 'German' => 'de', 'Deutsch' => 'de', 'english' => 'en', 'nob' => 'no', 'fra' => 'fr'] as $value => $code) {
            $this->assertSame($code, AudiobookLanguage::code($value), $value);
        }
        foreach (['', 'und', 'mul', null] as $none) {
            $this->assertNull(AudiobookLanguage::code($none));
        }
    }

    public function test_foreign_is_known_and_not_the_librarys(): void
    {
        config(['novarr.downloads.language' => 'en']);
        $this->assertSame('en', AudiobookLanguage::wanted());
        $this->assertSame('de', AudiobookLanguage::foreignCode('de'));
        $this->assertNull(AudiobookLanguage::foreignCode('en'));
        $this->assertNull(AudiobookLanguage::foreignCode(null), 'unknown counts as the library\'s');
        config(['novarr.downloads.language' => 'de']);
        $this->assertSame('en', AudiobookLanguage::foreignCode('en'));
        $this->assertNull(AudiobookLanguage::foreignCode('DE'));
        $this->assertSame('German', AudiobookLanguage::name('de'));
        $this->assertNull(AudiobookLanguage::name(null));
    }
}
