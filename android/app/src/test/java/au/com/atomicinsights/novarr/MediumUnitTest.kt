package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.MissingIssueRun
import au.com.atomicinsights.novarr.api.ReadingPosition
import au.com.atomicinsights.novarr.domain.ContinueButton
import au.com.atomicinsights.novarr.domain.LatestPosition
import au.com.atomicinsights.novarr.domain.MediumUnit
import au.com.atomicinsights.novarr.domain.MissingIssues
import au.com.atomicinsights.novarr.domain.MissingIssues.Row
import au.com.atomicinsights.novarr.domain.SeriesYear

/** Comics say "issue" where everything else says "chapter", and show their missing issues in the list. */
class MediumUnitTest {
    @Test
    fun aComicHasIssuesEverythingElseChapters() {
        assertEquals(MediumUnit.ISSUE, MediumUnit.of("comic"))
        assertEquals(MediumUnit.ISSUE, MediumUnit.of("Comic"))
        assertEquals(MediumUnit.CHAPTER, MediumUnit.of("manga"))
        assertEquals(MediumUnit.CHAPTER, MediumUnit.of("novel"))
        // Books keep their section titles; where a noun is needed it is "chapter".
        assertEquals(MediumUnit.CHAPTER, MediumUnit.of("book"))
        assertEquals(MediumUnit.CHAPTER, MediumUnit.of(null))
        assertEquals(MediumUnit.CHAPTER, MediumUnit.of(""))
    }

    @Test
    fun wordsForEachUnit() {
        assertEquals("Issues", MediumUnit.ISSUE.capitalisedPlural)
        assertEquals("Chapters", MediumUnit.CHAPTER.capitalisedPlural)
        assertEquals("Issue", MediumUnit.ISSUE.capitalised)
        assertEquals("1 issue", MediumUnit.ISSUE.count(1))
        assertEquals("4 issues", MediumUnit.ISSUE.count(4))
        assertEquals("0 chapters", MediumUnit.CHAPTER.count(0))
    }

    @Test
    fun anUntitledPartIsNamedByItsUnit() {
        assertEquals("Issue 7", MediumUnit.ISSUE.fallbackLabel(7.0))
        assertEquals("Issue 7.5", MediumUnit.ISSUE.fallbackLabel(7.5))
        assertEquals("Issue", MediumUnit.ISSUE.fallbackLabel(null))
        assertEquals("Chapter 12", MediumUnit.CHAPTER.fallbackLabel(12.0))
        assertEquals("Chapter 12.25", MediumUnit.CHAPTER.fallbackLabel(12.25))
        // The server's own label wins.
        assertEquals("#4 – Undertow", MediumUnit.ISSUE.label("#4 – Undertow", 4.0))
        assertEquals("Issue 4", MediumUnit.ISSUE.label("  ", 4.0))
    }

    @Test
    fun continueNamesAComicsIssue() {
        val issues = listOf(item(1, 1.0, read = true), item(2, 4.0, label = ""))
        assertEquals("Continue · Issue 4", ContinueButton.of(false, true, 2, issues, MediumUnit.ISSUE)?.label)
        assertEquals("Continue · Chapter 4", ContinueButton.of(false, true, 2, issues)?.label)
    }

    @Test
    fun theOtherDevicePromptUsesTheUnit() {
        val position = ReadingPosition(chapterId = 9, chapterNumber = "2", deviceName = "Mac", ageSeconds = 30)
        assertEquals("Issue 2 was read on Mac just now. Go there?", LatestPosition.message(position, MediumUnit.ISSUE))
        assertEquals("Chapter 2 was read on Mac just now. Go there?", LatestPosition.message(position))
        assertEquals(
            "Another issue was read on Mac just now. Go there?",
            LatestPosition.message(position.copy(chapterNumber = null), MediumUnit.ISSUE),
        )
    }

    // Missing issues

    @Test
    fun eachRunSitsWhereItsIssuesWouldBe() {
        // Night Ferry holds 1, 2, 4 and 7: 3 and 5–6 are missing.
        val issues = listOf(item(1, 1.0), item(2, 2.0), item(4, 4.0), item(7, 7.0))
        val rows = MissingIssues.place(issues, listOf(MissingIssueRun(3, 3, 1), MissingIssueRun(5, 6, 2)))
        assertEquals(
            listOf(Row.Issue(issues[0]), Row.Issue(issues[1]), Row.Gap(3, 3, 1), Row.Issue(issues[2]), Row.Gap(5, 6, 2), Row.Issue(issues[3])),
            rows,
        )
    }

    @Test
    fun runsBeforeTheFirstAndAfterTheLastIssue() {
        val issues = listOf(item(3, 3.0), item(4, 4.0))
        val rows = MissingIssues.place(issues, listOf(MissingIssueRun(5, 9, 5), MissingIssueRun(1, 2, 2)))
        assertEquals(listOf(Row.Gap(1, 2, 2), Row.Issue(issues[0]), Row.Issue(issues[1]), Row.Gap(5, 9, 5)), rows)
        // No issues at all: the runs alone, in order.
        assertEquals(listOf(Row.Gap(1, 2, 2)), MissingIssues.place(emptyList(), listOf(MissingIssueRun(1, 2, 2))))
    }

    @Test
    fun noRunsIsTheListAsIsAndBadRunsAreSkipped() {
        val issues = listOf(item(1, 1.0), item(2, 2.0))
        assertEquals(issues.map { Row.Issue(it) }, MissingIssues.place(issues, emptyList()))
        assertEquals(issues.map { Row.Issue(it) }, MissingIssues.place(issues, listOf(MissingIssueRun(9, 3, 1))))
    }

    @Test
    fun unnumberedIssuesNeverDecideAPlaceAndAMissingCountIsWorkedOut() {
        val issues = listOf(item(1, 1.0), item(5, null, label = "Annual"), item(6, 6.0))
        val rows = MissingIssues.place(issues, listOf(MissingIssueRun(2, 5, 0)))
        assertEquals(listOf(Row.Issue(issues[0]), Row.Issue(issues[1]), Row.Gap(2, 5, 4), Row.Issue(issues[2])), rows)
    }

    @Test
    fun aGapSaysWhatIsMissing() {
        assertEquals("Issue 7 is not in the library", Row.Gap(7, 7, 1).label)
        assertEquals("Issues 7–9 · 3 not in the library", Row.Gap(7, 9, 3).label)
    }

    // The year beside a comic's name

    @Test
    fun aNameEndingWithItsYearIsNotGivenItAgain() {
        assertNull(SeriesYear.shown("Angel (1999)", 1999))
        assertNull(SeriesYear.shown("Angel 1999", 1999))
        assertNull(SeriesYear.shown("Angel [1999] ", 1999))
        assertEquals("2019", SeriesYear.shown("Night Ferry", 2019))
        // Another year in the name is not this one.
        assertEquals("2004", SeriesYear.shown("Angel (1999)", 2004))
        assertNull(SeriesYear.shown("Night Ferry", null))
        assertNull(SeriesYear.shown("Night Ferry", 0))
    }

    private fun item(id: Int, number: Double?, read: Boolean = false, label: String = "#${number?.toInt()}") =
        ChapterListItem(id = id, chapter = number, label = label, downloaded = true, read = read)
}
