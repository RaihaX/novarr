import SwiftUI

/// What the status line says besides the time: the place in the chapter
/// (the middle) and how far through the whole book (the right, absent while
/// the chapter list is unknown or doesn't hold the chapter). Pure, for tests.
struct ReaderStatusText: Equatable {
    var middle: String?
    var book: String?

    /// Page mode: "12 / 48" as the counter has always shown it, and the book's
    /// share up to the page shown (`BookProgress.pageFraction`). `page` may be
    /// the end page past the text; it counts as the last one.
    static func paged(page: Int, pageCount: Int, span: BookProgress.Span?) -> ReaderStatusText {
        guard pageCount > 0 else { return ReaderStatusText(middle: nil, book: nil) }
        let book = span.map { span in
            let fraction = BookProgress.pageFraction(index: page, pageCount: pageCount, lastChapter: span.last)
            return "\(BookProgress.percent(span, fractionInChapter: fraction))%"
        }
        return ReaderStatusText(middle: "\(min(page, pageCount - 1) + 1) / \(pageCount)", book: book)
    }

    /// Scroll mode: the chapter percentage the rest of the reader shows
    /// (`ReaderModel.shownProgress`), so the two always agree. A chapter with
    /// no text yet has no place in it to show.
    static func scrolled(shownProgress: Int, hasText: Bool, span: BookProgress.Span?) -> ReaderStatusText {
        ReaderStatusText(
            middle: hasText ? "\(shownProgress)%" : nil,
            book: span.map { "\(BookProgress.percent($0, fractionInChapter: Double(shownProgress) / 100))%" })
    }
}

/// The place in the book between the bottom bar's buttons: "Chapter 12 of 323 · 45%",
/// or just "45%" while the chapter count isn't known. In two lines (`stacked`)
/// where the bar has no room for one: a phone held upright, which cut it
/// ("Chapte…"). Pure, for tests.
enum ReaderPositionText {
    /// How the bar of a reader `readerWidth` wide shows it.
    struct Fit: Equatable {
        var stacked: Bool
        var width: CGFloat
    }

    /// `scale`: Dynamic Type's, 1 at the default size. The width is the same
    /// whatever the text says: the bar doesn't give an item that grows (the
    /// chapter count comes in later) its new room. Nil: no room beside the
    /// buttons, which would be pushed out of the bar.
    static func fit(readerWidth: CGFloat, scale: CGFloat) -> Fit? {
        let stacked = readerWidth < 480
        // "Chapter 1234 of 2345 · 100%", or "of 2345 · 100%".
        let wanted: CGFloat = (stacked ? 90 : 168) * scale
        // The bar's four buttons and the gaps between them and at its ends.
        let room = readerWidth - 302
        guard room >= 60 else { return nil }
        return Fit(stacked: stacked, width: min(wanted, room))
    }

    static func lines(number: Int?, count: Int?, percent: Int, stacked: Bool) -> [String] {
        guard let number, let count else { return ["\(percent)%"] }
        return stacked
            ? ["Chapter \(number)", "of \(count) · \(percent)%"]
            : ["Chapter \(number) of \(count) · \(percent)%"]
    }
}

/// The time of day without seconds, in the device's 12/24-hour setting and
/// locale. `TimelineView(.everyMinute)` redraws it on the minute only, and
/// not at all while the reader is off screen.
struct ReaderClock: View {
    var body: some View {
        TimelineView(.everyMinute) { context in
            Text(context.date, format: .dateTime.hour().minute())
        }
    }
}

/// The status line at the foot of the text reader: the clock at the
/// leading edge, `text.middle` centred and `text.book` at the trailing edge.
/// The middle takes its own width first and the two sides share what is
/// left equally, so it stays centred and a narrow screen (or large text)
/// truncates a side rather than wrapping or running into the middle. Not
/// read out by VoiceOver (the time and the place are noise there; the
/// toolbar says where you are) and it never takes a touch, so taps reach
/// the page and the touch surface under it.
struct ReaderStatusRow: View {
    let text: ReaderStatusText
    let theme: ReaderTheme

    var body: some View {
        HStack(spacing: 0) {
            ReaderClock()
                .frame(maxWidth: .infinity, alignment: .leading)
            if let middle = text.middle {
                Text(middle)
                    .fixedSize()
                    .padding(.horizontal, 8)
            }
            Text(text.book ?? "")
                .frame(maxWidth: .infinity, alignment: .trailing)
        }
        .lineLimit(1)
        // Caption (12 pt), a step up from the old counter's caption2 (11 pt): a clock is
        // read at a glance, and Android's line went from 11 to 14 sp for that reason.
        .font(.ui(.caption).monospacedDigit())
        .foregroundStyle(theme.secondaryText.opacity(0.8))
        .allowsHitTesting(false)
        .accessibilityHidden(true)
    }
}
