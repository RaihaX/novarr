<?php

namespace Tests\Feature;

use App\DownloadGrab;
use App\Downloads\DownloadProfile;
use App\Downloads\ReleaseRanking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which audiobook releases are grabbed with nobody looking
 * (App\Downloads\DownloadProfile::refusal() over ReleaseRanking::score()):
 * the wrong grabs of the production batch of 2026-12-29 (another book of
 * the series, one part of the recording), and names that must still pass.
 */
class AudiobookReleaseMatchTest extends TestCase
{
    use RefreshDatabase;

    private const LONGER = 'perhaps another book (a longer title)';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
        ]);
    }

    private static function wanted(string $title, string $author, ?float $index = null, ?string $series = null): array
    {
        return ['kind' => DownloadGrab::KIND_AUDIOBOOK, 'title' => $title, 'author' => $author, 'series_index' => $index, 'series' => $series];
    }

    private static function refusal(string $release, array $wanted): ?string
    {
        $result = ReleaseRanking::score(['guid' => 'g', 'title' => $release, 'size' => 700 * 1048576, 'protocol' => 'usenet', 'indexer' => 'NZBgeek', 'age_days' => 10], $wanted);

        return DownloadProfile::refusal($result, DownloadGrab::KIND_AUDIOBOOK, $wanted, []);
    }

    /** @return array<string, array{0: string, 1: array, 2: string}> */
    public static function held(): array
    {
        $dune = self::wanted('Dune', 'Frank Herbert', 1.0, 'Dune');
        $rising = self::wanted('Red Rising', 'Pierce Brown', 1.0, 'Red Rising Saga');
        $wing = self::wanted('Fourth Wing', 'Rebecca Yarros', 1.0, 'The Empyrean');

        return [
            // Grabbed in production.
            'The Road to Dune' => ['Frank Herbert - The Road to Dune  (NMR 76 kbps) "Brain Herbert - The Road To Dune - 002 Of 190 Forward.mp3" 003/191 yEnc', $dune, self::LONGER],
            'Red Rising 06' => ['(1/4) - Pierce Brown - Red Rising 06 - Light Bringer (2023) - "Light Bringer.m4b" - 846.94 MB - yEnc', $rising, 'says book 6 (this is book 1)'],
            'Fourth Wing part 2' => ['Rebecca Yarros-The Empyrean-Fourth Wing Part 2-Extended [GraphicAudio][m4b]', $wing, 'only part 2'],
            'Light Bringer part 1' => ['Pierce.Brown-Light.Bringer.Part.1.[Graphic.Audio]', self::wanted('Light Bringer', 'Pierce Brown', 6.0), 'only part 1'],
            'Dune Messiah disc 1' => ['Frank Herbert - Dune Messiah Disc 01 MP3', self::wanted('Dune Messiah', 'Frank Herbert', 2.0), 'only disc 1'],
            'Goblet of Fire disc 1' => ['J.K. Rowling - Harry Potter and the Goblet of Fire disc 1 2001 MP3', self::wanted('Harry Potter and the Goblet of Fire', 'J.K. Rowling', 4.0), 'only disc 1'],
            // Their like.
            'a word after the title' => ['Frank Herbert - Dune Messiah (Unabridged) M4B', $dune, self::LONGER],
            'a longer title, dotted' => ['Frank.Herbert.Children.of.Dune.MP3', $dune, self::LONGER],
            'a longer title, hyphens only' => ['Frank-Herbert-The-Road-to-Dune-MP3', $dune, self::LONGER],
            'the number between dashes' => ['Pierce Brown - Red Rising - 06 - Light Bringer M4B', $rising, 'says book 6 (this is book 1)'],
            'the wanted number unknown' => ['Pierce Brown - Red Rising 06 - Light Bringer M4B', self::wanted('Red Rising', 'Pierce Brown'), 'says book 6 of a series'],
            'the whole series' => ['Pierce Brown - Red Rising Saga M4B', $rising, self::LONGER],
            'a part of a number' => ['Rebecca Yarros - Fourth Wing (Part 1 of 2) M4B', $wing, 'only part 1'],
            'a part in words' => ['Rebecca Yarros - Fourth Wing Part Two M4B', $wing, 'only part 2'],
            'a part and a track' => ['Rebecca Yarros - Fourth Wing CD1 - 05 MP3', $wing, 'only CD 1'],
            'parts without the first' => ['Rebecca Yarros - Fourth Wing Part 2-3 M4B', $wing, 'only part 2'],
        ];
    }

    #[DataProvider('held')]
    public function test_another_book_or_one_part_waits_for_the_owner(string $release, array $wanted, string $why): void
    {
        $this->assertSame($why, self::refusal($release, $wanted));
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function grabbed(): array
    {
        $dune = self::wanted('Dune', 'Frank Herbert', 1.0, 'Dune');
        $rising = self::wanted('Red Rising', 'Pierce Brown', 1.0, 'Red Rising Saga');
        $wing = self::wanted('Fourth Wing', 'Rebecca Yarros', 1.0, 'The Empyrean');

        return [
            // Every part.
            'Part.1-2' => ['A.Court.of.Mist.and.Fury.Part.1-2.by.Sarah.J.Maas', self::wanted('A Court of Mist and Fury', 'Sarah J. Maas', 2.0)],
            'Part 1-3' => ['A Court of Wings and Ruin: Part 1-3 by Sarah J Maas', self::wanted('A Court of Wings and Ruin', 'Sarah J. Maas', 3.0)],
            'Parts 1 & 2' => ['Rebecca Yarros - Fourth Wing Parts 1 & 2 M4B', $wing],
            'Part 1 + Part 2' => ['Rebecca Yarros - Fourth Wing (Part 1 + Part 2) M4B', $wing],
            'disc 1 of 1' => ['Rebecca Yarros - Fourth Wing Disc 1 of 1 MP3', $wing],
            'a wanted title with a part' => ['William Shakespeare - Henry IV, Part 1 M4B', self::wanted('Henry IV, Part 1', 'William Shakespeare')],
            // The title alone, between what releases put around it.
            'author - title' => ['Frank Herbert - Dune (Unabridged) M4B', $dune],
            'dotted' => ['Frank.Herbert.Dune.2007.Unabridged.MP3', $dune],
            'title by author' => ['Dune by Frank Herbert read by Scott Brick M4B', $dune],
            'a bit rate' => ['Frank Herbert - Dune 64 kbps MP3', $dune],
            'the wanted number' => ['Pierce Brown - Red Rising 01 - Red Rising M4B', $rising],
            'the series, then the book' => ['Pierce Brown - Red Rising Saga 01 - Red Rising M4B', $rising],
            'the series before it, no separators' => ['Brandon.Sanderson.Mistborn.The.Final.Empire.M4B', self::wanted('The Final Empire', 'Brandon Sanderson', 1.0, 'Mistborn')],
            'a file of the post' => ['Frank Herbert - Dune (64 kbps) "Frank Herbert - Dune - 03.mp3" 003/191 yEnc', $dune],
            'the series by hyphen' => ['Rebecca Yarros-The Empyrean-Fourth Wing [m4b]', $wing],
            'a hyphen in the title' => ['Cixin Liu - The Three-Body Problem M4B', self::wanted('The Three-Body Problem', 'Cixin Liu', 1.0)],
            'the later book itself' => ['(1/4) - Pierce Brown - Red Rising 06 - Light Bringer (2023) - "Light Bringer.m4b" - 846.94 MB - yEnc', self::wanted('Light Bringer', 'Pierce Brown', 6.0, 'Red Rising Saga')],
        ];
    }

    #[DataProvider('grabbed')]
    public function test_the_whole_book_is_still_grabbed_alone(string $release, array $wanted): void
    {
        $this->assertNull(self::refusal($release, $wanted));
    }

    public function test_an_ebook_is_judged_as_before(): void
    {
        $wanted = ['kind' => DownloadGrab::KIND_EBOOK] + self::wanted('Dune', 'Frank Herbert', 1.0);
        $this->assertSame([], ReleaseRanking::score(['title' => 'Frank Herbert - Dune Part 1 epub', 'size' => 1048576], $wanted)['warnings']);
    }
}
