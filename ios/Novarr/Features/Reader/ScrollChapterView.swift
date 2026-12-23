import SwiftUI
import UIKit

/// Scroll reading: the chapter as one column of selectable paragraphs. The
/// selection menu offers "Highlight" next to Copy; a tap on the middle third
/// toggles the chrome (the outer thirds do nothing here).
///
/// Its scroll state lives here, and the reader gives it the chapter's id as
/// its identity, so a new chapter starts from fresh state: it opens at its
/// saved position, or at the header when there is none.
struct ScrollChapterView<Header: View, Footer: View, Missing: View>: View {
    @Environment(AppModel.self) private var app
    let content: ChapterContent
    let model: ReaderModel
    let typography: ReaderTypography
    let theme: ReaderTheme
    let columnWidth: CGFloat
    let margin: CGFloat
    /// "Clock and progress": a strip at the foot, below the text.
    let statusLine: Bool
    /// A hardware keyboard scrolls (not while a sheet is over the reader).
    var keysActive = true
    var onToggleChrome: () -> Void
    var onHighlight: (String) -> Void
    @ViewBuilder var header: () -> Header
    @ViewBuilder var footer: () -> Footer
    @ViewBuilder var missing: () -> Missing

    @State private var topParagraph: Int?
    @State private var footerVisible = false
    /// Paragraphs (from the 95% mark on) whose bottom is on screen.
    @State private var bottomsVisible: Set<Int> = []
    @State private var width: CGFloat = 0
    @State private var viewportHeight: CGFloat = 0
    @State private var taps = 0

    private static var space: String { "readerScroll" }

    /// The end of the chapter is in view: its footer, or the bottom of 95%
    /// of its paragraphs (`ReadMark`).
    private var endInView: Bool {
        if footerVisible { return true }
        guard content.downloaded else { return false }
        return ReadMark.textEndReached(lastFullyVisible: bottomsVisible.max() ?? -1,
                                       paragraphCount: content.paragraphs.count)
    }

    var body: some View {
        VStack(spacing: 0) {
            scroller
                .background(ScrollKeys(active: keysActive, overlap: keyOverlap, taps: taps, onPress: keyPressed,
                                       onEnd: keyPastEnd))
            if statusLine { statusStrip }
        }
    }

    /// A line and a half stays on screen when a key scrolls (as on Android).
    private var keyOverlap: CGFloat {
        max(48, (typography.bodyFont.lineHeight + typography.lineSpacing) * 1.5)
    }

    /// Scrolled with the keyboard: by hand, too.
    private func keyPressed() {
        model.movedByHand()
        Task {
            // Once the screenful has gone by.
            try? await Task.sleep(for: .milliseconds(500))
            cameToRest()
        }
    }

    /// The end may have been on screen since a look-up opened: it counts if it
    /// still is where the reader's own scrolling stopped.
    private func cameToRest() {
        guard model.chapterId == content.id, endInView else { return }
        model.endVisible(true, app: app)
    }

    /// A key pressed at the end (or start) of the chapter: the next (previous) one, as in Pages.
    private func keyPastEnd(forward: Bool) {
        if forward {
            if let next = content.next, next.downloaded != false { Task { await model.go(to: next, app: app) } }
        } else if let prev = content.prev {
            Task { await model.openAtEnd(prev, app: app) }
        }
    }

    /// The status line on the reader's background, under the scrolling text
    /// (never over it), lined up with the text column as the list is. A tap
    /// on it shows or hides the controls, as a tap anywhere else here does.
    private var statusStrip: some View {
        ScrollStatusStrip(model: model, chapterId: content.id,
                          hasText: content.downloaded && !content.paragraphs.isEmpty, theme: theme)
            .frame(maxWidth: columnWidth)
            .padding(.horizontal, margin)
            .padding(.top, 4)
            .padding(.bottom, 10)
            .frame(maxWidth: .infinity)
            .background(theme.background)
            .contentShape(Rectangle())
            .onTapGesture { onToggleChrome() }
    }

    private var scroller: some View {
        let spoken = app.readAloud.paragraph(in: content.id)
        return ScrollViewReader { proxy in
            ScrollView {
                LazyVStack(alignment: .leading, spacing: typography.paragraphGap) {
                    header().id(Anchor.header)
                    if content.downloaded && !content.paragraphs.isEmpty {
                        ForEach(content.paragraphs.indices, id: \.self) { index in
                            ParagraphTextView(
                                text: content.paragraphs[index], typography: typography,
                                textColor: theme.uiText, tint: theme.highlightTint,
                                highlights: model.highlightRanges[index] ?? [],
                                onHighlight: onHighlight)
                            .frame(maxWidth: .infinity, alignment: .leading)
                            .background(index == spoken ? Color(theme.spokenTint) : .clear,
                                        in: RoundedRectangle(cornerRadius: 3))
                            .modifier(BottomOnScreen(
                                active: index >= ReadMark.firstFinishingParagraph(paragraphCount: content.paragraphs.count),
                                space: Self.space, viewportHeight: viewportHeight) { visible in
                                    if visible { bottomsVisible.insert(index) } else { bottomsVisible.remove(index) }
                                })
                            .id(index)
                        }
                    } else {
                        missing().id(Anchor.missing)
                    }
                    footer()
                        .id(Anchor.footer)
                        .onAppear { footerVisible = true }
                        .onDisappear { footerVisible = false }
                }
                .scrollTargetLayout()
                .background(HandScrolling(onBegin: { model.movedByHand() }, onRest: cameToRest))
                .frame(maxWidth: columnWidth, alignment: .leading)
                .padding(.horizontal, margin)
                .padding(.top, 12)
                .padding(.bottom, 40)
                .frame(maxWidth: .infinity)
            }
            .scrollPosition(id: $topParagraph, anchor: .top)
            .coordinateSpace(.named(Self.space))
            .onChange(of: endInView) { _, visible in model.endVisible(visible, app: app) }
            .onChange(of: topParagraph) { _, index in
                // VoiceOver scrolls without a gesture the scroll view knows of.
                if model.isTracking, UIAccessibility.isVoiceOverRunning, !app.readAloud.isReading(model) { model.movedByHand() }
                if let index, index >= 0 { model.scrolled(toParagraph: index, app: app) }
            }
            .onChange(of: model.scrollRequest) { _, request in
                guard let request else { return }
                withAnimation { proxy.scrollTo(request.index, anchor: .top) }
            }
            .background(ReadAloudFollower(model: app.readAloud, chapterId: content.id, key: spokenSpot) { spot in
                await show(spot, proxy)
            })
            .onGeometryChange(for: CGSize.self) { $0.size } action: {
                width = $0.width
                viewportHeight = $0.height
            }
            // Scrolling has no page turns: a tap ANYWHERE shows / hides the chrome
            // (it used to be the middle third only, so taps on the sides did
            // nothing). Buttons in the footer keep their own taps.
            .onTapGesture {
                onToggleChrome()
                taps += 1
            }
            .accessibilityAction(named: "Show or hide controls") { onToggleChrome() }
            .task {
                // Let the lazy stack lay out before jumping to the saved spot
                // (or, after a mode switch, the same text as before).
                if let index = model.restoreParagraph {
                    try? await Task.sleep(for: .milliseconds(80))
                    proxy.scrollTo(index, anchor: .top)
                    // Rows far down are placed by estimate the first time;
                    // once they're measured a second jump lands exactly.
                    try? await Task.sleep(for: .milliseconds(60))
                    proxy.scrollTo(index, anchor: .top)
                }
                if !model.isTracking {
                    try? await Task.sleep(for: .milliseconds(600))
                    model.isTracking = true
                }
                // Short chapters show the end straight away.
                if endInView { model.endVisible(true, app: app) }
                #if DEBUG
                await debugScroll(proxy)
                #endif
            }
        }
    }

    /// Where the voice is, as far as the scroll position cares.
    private struct SpokenSpot: Equatable, Sendable {
        var paragraph: Int
        /// In a paragraph taller than the screen: how far down it.
        var fraction: Double?
    }

    private func spokenSpot(_ place: ReadAloudModel.Place) -> SpokenSpot? {
        guard viewportHeight > 0, content.paragraphs.indices.contains(place.paragraph) else { return nil }
        let text = content.paragraphs[place.paragraph]
        let column = max(min(width - margin * 2, columnWidth), 40)
        let height = typography.height(of: text, width: column)
        return SpokenSpot(paragraph: place.paragraph,
                          fraction: ReadAloud.scrollFraction(offset: place.offset, length: text.utf16.count,
                                                             height: height, viewport: viewportHeight))
    }

    /// Brings the paragraph being read to the middle of the screen, or the
    /// lines being read of one that doesn't fit on it.
    private func show(_ spot: SpokenSpot, _ proxy: ScrollViewProxy) async {
        // Not over the restored position (`task` above).
        while !model.isTracking {
            try? await Task.sleep(for: .milliseconds(100))
            guard !Task.isCancelled else { return }
        }
        let anchor = spot.fraction.map { UnitPoint(x: 0.5, y: $0) } ?? .center
        withAnimation { proxy.scrollTo(spot.paragraph, anchor: anchor) }
        // Further down the same paragraph: it is measured already.
        guard (spot.fraction ?? 0) == 0 else { return }
        // One far away is placed by estimate the first time (as for the restored position).
        try? await Task.sleep(for: .milliseconds(450))
        guard !Task.isCancelled else { return }
        proxy.scrollTo(spot.paragraph, anchor: anchor)
    }

    #if DEBUG
    /// Debug builds only: exercises progress, mark-read and chapter changes
    /// without UI automation (`-debugScrollTest YES`, `-debugNextChapter YES`).
    private func debugScroll(_ proxy: ScrollViewProxy) async {
        let defaults = UserDefaults.standard
        if defaults.bool(forKey: "debugScrollTest") {
            try? await Task.sleep(for: .seconds(1))
            topParagraph = model.paragraphCount / 2
            try? await Task.sleep(for: .seconds(5))
            withAnimation { proxy.scrollTo(Anchor.footer, anchor: .bottom) }
        }
        // Scrolls far down an odd-numbered chapter, then opens the next one
        // (which has no saved position, so it must open at its header).
        if defaults.bool(forKey: "debugNextChapter"), content.id % 2 == 1, let next = content.next {
            try? await Task.sleep(for: .seconds(1))
            topParagraph = model.paragraphCount - 3
            try? await Task.sleep(for: .seconds(1))
            let model = model, app = app
            Task { await model.go(to: next, app: app) }
        }
    }
    #endif
}

/// Reports whether a row's bottom edge is on screen (inside the scroll
/// view's viewport), for the rows that can finish a chapter.
private struct BottomOnScreen: ViewModifier {
    let active: Bool
    let space: String
    let viewportHeight: CGFloat
    let onChange: (Bool) -> Void

    func body(content: Content) -> some View {
        if active {
            content
                .onGeometryChange(for: Bool.self) { proxy in
                    let bottom = proxy.frame(in: .named(space)).maxY
                    return bottom > 0 && bottom <= viewportHeight + 2
                } action: { onChange($0) }
                .onDisappear { onChange(false) }
        } else {
            content
        }
    }
}

/// Scroll ids of the non-paragraph rows (paragraphs use their index).
private enum Anchor {
    static let header = -1
    static let footer = -2
    static let missing = -3
}

/// One paragraph as a selectable, non-scrolling TextKit 1 text view (the
/// same text system the paged layout measures with). Its edit menu adds
/// "Highlight" to the system actions.
struct ParagraphTextView: UIViewRepresentable {
    let text: String
    let typography: ReaderTypography
    let textColor: UIColor
    let tint: UIColor
    let highlights: [NSRange]
    var onHighlight: (String) -> Void

    func makeCoordinator() -> Coordinator { Coordinator() }

    func makeUIView(context: Context) -> UITextView {
        // TextKit 1 with a layout manager that draws the highlights.
        let storage = NSTextStorage()
        let manager = HighlightingLayoutManager()
        let container = NSTextContainer(size: CGSize(width: 0, height: CGFloat.greatestFiniteMagnitude))
        container.widthTracksTextView = true
        manager.addTextContainer(container)
        storage.addLayoutManager(manager)
        let view = UITextView(frame: .zero, textContainer: container)
        view.isEditable = false
        view.isSelectable = true
        view.isScrollEnabled = false
        view.backgroundColor = .clear
        view.textContainerInset = .zero
        view.textContainer.lineFragmentPadding = 0
        view.dataDetectorTypes = []
        view.delegate = context.coordinator
        view.setContentCompressionResistancePriority(.defaultLow, for: .horizontal)
        view.setContentHuggingPriority(.defaultLow, for: .horizontal)
        return view
    }

    func updateUIView(_ view: UITextView, context: Context) {
        context.coordinator.onHighlight = onHighlight
        // Only when something shown changed: resetting the text would drop a selection.
        let key = Coordinator.Key(text: text, typography: typography, textColor: textColor,
                                  tint: tint, highlights: highlights)
        guard context.coordinator.shown != key else { return }
        let textChanged = context.coordinator.shown.map {
            $0.text != text || $0.typography != typography || $0.textColor != textColor
        } ?? true
        context.coordinator.shown = key
        if let manager = view.layoutManager as? HighlightingLayoutManager {
            manager.highlights = highlights
            manager.tint = tint
            manager.lineHeight = typography.bodyFont.lineHeight
        }
        if textChanged {
            view.attributedText = typography.attributed(text, color: textColor)
        } else {
            view.layoutManager.invalidateDisplay(forCharacterRange: NSRange(location: 0, length: view.textStorage.length))
            view.setNeedsDisplay()
        }
    }

    func sizeThatFits(_ proposal: ProposedViewSize, uiView: UITextView, context: Context) -> CGSize? {
        guard let width = proposal.width, width.isFinite, width > 0 else { return nil }
        let size = uiView.sizeThatFits(CGSize(width: width, height: .greatestFiniteMagnitude))
        return CGSize(width: width, height: ceil(size.height))
    }

    @MainActor
    final class Coordinator: NSObject, UITextViewDelegate {
        struct Key: Equatable {
            var text: String
            var typography: ReaderTypography
            var textColor: UIColor
            var tint: UIColor
            var highlights: [NSRange]
        }

        var shown: Key?
        var onHighlight: ((String) -> Void)?

        func textView(_ textView: UITextView, editMenuForTextIn range: NSRange,
                      suggestedActions: [UIMenuElement]) -> UIMenu? {
            let highlight = UIAction(title: "Highlight", image: UIImage(systemName: "highlighter")) { [weak self, weak textView] _ in
                guard let textView, let self else { return }
                let text = (textView.text as NSString).substring(with: range)
                textView.selectedRange = NSRange(location: 0, length: 0)
                self.onHighlight?(text)
            }
            // Right after the first group (Copy and friends).
            var children = suggestedActions
            children.insert(highlight, at: min(1, children.count))
            return UIMenu(children: children)
        }
    }
}

/// The scrolled reader's status row as its own view: it is the only thing
/// that reads the chapter percentage (`shownProgress` changes with every
/// paragraph scrolled past), so scrolling redraws this row and not the
/// chapter's text.
private struct ScrollStatusStrip: View {
    let model: ReaderModel
    let chapterId: Int
    let hasText: Bool
    let theme: ReaderTheme

    var body: some View {
        ReaderStatusRow(
            text: .scrolled(shownProgress: model.shownProgress, hasText: hasText,
                            span: model.bookSpan(for: chapterId)),
            theme: theme)
    }
}
