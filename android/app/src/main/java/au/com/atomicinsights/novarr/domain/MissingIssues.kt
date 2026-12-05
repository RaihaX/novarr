package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.MissingIssueRun

/**
 * A comic's missing issues in its issue list: each run the server reports
 * (`missing_issues`, e.g. 3 and 5–6 of a series holding 1, 2, 4 and 7) is
 * one quiet row where those issues would be.
 */
object MissingIssues {
    /** A row of the issue list: an issue, or a run of missing ones. */
    sealed interface Row {
        data class Issue(val item: ChapterListItem) : Row
        data class Gap(val from: Int, val to: Int, val count: Int) : Row {
            /** "Issue 7 is not in the library", "Issues 7–9 · 3 not in the library". */
            val label: String
                get() = if (count == 1 || from == to) "Issue $from is not in the library" else "Issues $from–$to · $count not in the library"
        }
    }

    /**
     * [issues] (in the server's order, ascending) with each run of
     * [missing] placed before the first issue numbered above it; a run past
     * the last issue comes last. Issues without a number never decide a
     * place. Runs that make no sense (to below from) are skipped, and a
     * count the server left out is worked out from the range.
     */
    fun place(issues: List<ChapterListItem>, missing: List<MissingIssueRun>): List<Row> {
        val runs = missing.filter { it.to >= it.from }.sortedBy { it.from }
        if (runs.isEmpty()) return issues.map { Row.Issue(it) }
        val rows = ArrayList<Row>(issues.size + runs.size)
        var next = 0
        for (issue in issues) {
            val number = issue.chapter
            while (number != null && next < runs.size && runs[next].to < number) {
                rows += gap(runs[next++])
            }
            rows += Row.Issue(issue)
        }
        while (next < runs.size) rows += gap(runs[next++])
        return rows
    }

    private fun gap(run: MissingIssueRun) =
        Row.Gap(run.from, run.to, run.count.takeIf { it > 0 } ?: (run.to - run.from + 1))
}
