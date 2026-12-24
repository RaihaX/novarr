import SwiftUI

/// The manga reader (Android's `MangaReaderScreen`): a chapter's page
/// images, paged left to right or right to left, or as a vertical strip;
/// the series' mode unless this device overrides it. Pages read on black
/// whatever the text reader's theme. Taps follow the text reader's Pages
/// mode (outer thirds turn, the middle toggles the controls), mirrored for
/// right-to-left series; pinch and double-tap zoom.
struct MangaReaderView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.scenePhase) private var scenePhase
    @Environment(\.dismiss) private var dismiss
    @Environment(ScreenStack.self) private var stack: ScreenStack?
    @Environment(\.sidebarShown) private var sidebarShown
    @State private var model: MangaReaderModel
    @State private var chromeHidden = false
    @State private var showChapters = false
    /// The page under the finger while the slider is dragged; the pages follow when it is let go.
    @State private var sliding = PageSlider.Drag()
    /// Within the safe area: the width of the bars.
    @State private var readerWidth: CGFloat = 0
    /// What an iPad's sidebar covers of the reader: pages stay beside it.
    @State private var sidebar = EdgeInsets()
    /// What the bars and the sidebar take at the sides. Pages go under the bars; the end page's buttons don't.
    @State private var sides = EdgeInsets()
    @AppStorage(ReaderKeys.keepScreenOn) private var keepScreenOn = true
    @AppStorage(ReaderKeys.twoPages) private var twoPages = true

    init(route: ReaderRoute) {
        _model = State(initialValue: MangaReaderModel(route: route))
    }

    var body: some View {
        ZStack {
            Color.black.ignoresSafeArea()
            switch model.phase {
            case .loaded:
                if let pages = model.pages { reader(pages) }
            case .failed(let message):
                failure(message)
            case .idle, .loading:
                ProgressView().tint(Color(white: 0.6))
            }
        }
        .onGeometryChange(for: CGFloat.self) { $0.size.width } action: { readerWidth = $0 }
        .onGeometryChange(for: EdgeInsets.self) { [sidebarShown] in
            ComicSpreads.sidebar($0.safeAreaInsets, showing: sidebarShown)
        } action: { sidebar = $0 }
        .onGeometryChange(for: EdgeInsets.self) {
            EdgeInsets(top: 0, leading: $0.safeAreaInsets.leading, bottom: 0, trailing: $0.safeAreaInsets.trailing)
        } action: { sides = $0 }
        .environment(\.colorScheme, .dark)
        .hidesMiniPlayer()
        // Pages read on black: the window (bars, status bar) goes dark with them.
        .onAppear { AppAppearance.applyToWindows(.dark) }
        .onDisappear {
            guard stack?.hasReplaced(model) != true else { return }
            AppAppearance.applyToWindows((UserDefaults.standard.string(forKey: AppAppearance.defaultsKey)
                .flatMap(AppAppearance.init(rawValue:)) ?? .dark).interfaceStyle)
        }
        .navigationTitle(model.pages.map { model.unit.label($0.chapter.label, number: $0.chapter.number) } ?? "")
        .navigationBarTitleDisplayMode(.inline)
        .toolbar(.hidden, for: .tabBar)
        .toolbar(chromeHidden ? .hidden : .visible, for: .navigationBar, .bottomBar)
        .toolbarBackground(Color.black, for: .navigationBar, .bottomBar)
        .toolbarBackground(.visible, for: .navigationBar, .bottomBar)
        .toolbarColorScheme(.dark, for: .navigationBar, .bottomBar)
        .toolbar { toolbar }
        .statusBarHidden(chromeHidden)
        .animation(.easeInOut(duration: 0.2), value: chromeHidden)
        .overlay(alignment: .bottom) {
            VStack(spacing: 0) {
                if let offer = model.latestOffer {
                    LatestPositionBanner(
                        message: offer.message, theme: .black,
                        onGo: { Task { await model.acceptLatestOffer(app: app) } },
                        onStay: { model.declineLatestOffer(app: app) })
                    .transition(.move(edge: .bottom).combined(with: .opacity))
                }
                if !chromeHidden { sliderRow }
            }
        }
        .onChange(of: chromeHidden) { sliding = PageSlider.Drag() }
        .onChange(of: model.chapterId) { sliding = PageSlider.Drag() }
        .onChange(of: sliderInBar) { sliding = PageSlider.Drag() }
        .animation(.easeInOut(duration: 0.25), value: model.latestOffer)
        .sheet(isPresented: $showChapters) {
            ChapterListSheet(
                source: model.chapters, title: model.chapters.bookTitle ?? "", current: model.chapterId,
                refresh: { await model.loadChapterList(app: app) },
                onChoose: { id in Task { await model.jump(toChapter: id, app: app) } }, unit: model.unit)
        }
        .onAppear { stack?.opened(model) }
        .onDisappear { stack?.closed(model) }
        .task { await model.load(app: app) }
        .task { await model.checkLatestPosition(app: app) }
        // Keep the screen awake while reading, as the text reader's setting says.
        .onAppear { UIApplication.shared.isIdleTimerDisabled = keepScreenOn }
        .onChange(of: keepScreenOn) { _, on in UIApplication.shared.isIdleTimerDisabled = on }
        .onDisappear {
            if stack?.hasReplaced(model) != true { UIApplication.shared.isIdleTimerDisabled = false }
            Task { await model.leave(app: app) }
        }
        .onChange(of: scenePhase) { _, phase in
            switch phase {
            case .active:
                UIApplication.shared.isIdleTimerDisabled = keepScreenOn
                Task { await model.becameActive(app: app) }
            case .background:
                UIApplication.shared.isIdleTimerDisabled = false
                model.enteredBackground()
                leaveWithBackgroundTime()
            default:
                leaveWithBackgroundTime()
            }
        }
        // An automatic check that failed or timed out gets one more go.
        .onChange(of: app.isReachable) { _, reachable in
            if reachable { Task { await model.serverReachable(app: app) } }
        }
        .overlay(alignment: .top) {
            if let note = model.note {
                ReaderNoteView(note: note) { model.dismissNote($0) }
                    .transition(.opacity)
            }
        }
        .animation(.easeInOut(duration: 0.2), value: model.note)
    }

    /// Locking the phone or switching apps: the page is queued and sent
    /// with a little background time, as in the text reader.
    private func leaveWithBackgroundTime() {
        app.withBackgroundTime("Send reading position") { [model, app] in
            await model.leave(app: app)
            await app.flushBeforeSuspension()
        }
    }

    @ViewBuilder
    private func reader(_ pages: MangaPages) -> some View {
        Group {
            if pages.pages.isEmpty {
                Text("This \(model.unit.noun)'s pages haven't been downloaded on the server yet.")
                    .font(.ui(.callout))
                    .foregroundStyle(Color(white: 0.7))
                    .multilineTextAlignment(.center)
                    .padding(32)
            } else if model.mode.isPaged {
                GeometryReader { geo in
                    let sideBySide = ComicSpreads.sideBySide(on: twoPages, size: geo.size)
                    PagedManga(pages: pages, model: model, sideBySide: sideBySide, size: geo.size,
                               keysActive: !showChapters, onToggleChrome: { chromeHidden.toggle() },
                               onTurn: { chromeHidden = true }) {
                        endOfChapter(pages)
                            .padding(.leading, max(sides.leading - sidebar.leading, 0))
                            .padding(.trailing, max(sides.trailing - sidebar.trailing, 0))
                    }
                        // Laid out anew, at the same page, when it starts or stops showing two.
                        .id(sideBySide)
                }
                // The page beside this one never shows next to it.
                .clipped()
                .padding(sidebar)
                .ignoresSafeArea()
            } else {
                VerticalManga(pages: pages, model: model, keysActive: !showChapters,
                              onToggleChrome: { chromeHidden.toggle() }, endPage: { endOfChapter(pages) })
            }
        }
        // A new chapter or layout starts from fresh view state.
        .id(Surface(chapterId: pages.chapter.id, mode: model.mode))
        .overlay(alignment: .top) {
            if !chromeHidden, SavedCopy.showsOfflinePill(showingSaved: model.isShowingCache,
                                                         fetchFailed: model.retry.fetchFailed, reachable: app.isReachable) {
                OfflinePill(text: "Offline · saved copy").padding(.top, 6)
            }
        }
        // Only the label: the chapter stays as it is (`retry`).
        .reloadsSavedCopy(model.retry, showingSaved: model.isShowingCache) { model.retry.fetchFailed = false }
    }

    private struct Surface: Hashable {
        var chapterId: Int
        var mode: MangaReadingMode
    }

    private func endOfChapter(_ pages: MangaPages) -> some View {
        VStack(spacing: 16) {
            Text("End of \(model.unit.label(pages.chapter.label, number: pages.chapter.number))")
                .font(.ui(.title3, .semibold))
                .foregroundStyle(Color(white: 0.9))
                .multilineTextAlignment(.center)
            // Right to left: Next on the left, the way the pages go.
            let steps = model.mode.chapterSteps
            HStack(spacing: 12) {
                endButton(steps.left, pages, onLeft: true)
                endButton(steps.right, pages, onLeft: false)
            }
            if let next = pages.next {
                Text(next.label + (next.downloaded == false ? " · not downloaded yet" : ""))
                    .font(.ui(.footnote))
                    .foregroundStyle(Color(white: 0.6))
                    .multilineTextAlignment(.center)
            } else {
                Text("You're all caught up.")
                    .font(.ui(.footnote))
                    .foregroundStyle(Color(white: 0.6))
                CheckForChaptersControl(novelId: model.novelId, compact: true, unit: model.unit)
                    .foregroundStyle(Color(white: 0.6))
                Button("Back to series") { dismiss() }
                    .font(.ui(.footnote, .semibold))
            }
        }
        .frame(maxWidth: 520)
        .padding(24)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
    }

    @ViewBuilder
    private func endButton(_ step: MangaReadingMode.ChapterStep, _ pages: MangaPages, onLeft: Bool) -> some View {
        let symbol = onLeft ? "chevron.left" : "chevron.right"
        switch step {
        case .previous:
            if let prev = pages.prev {
                chapterButton(prev, title: "Previous", systemImage: symbol, prominent: false)
            }
        case .next:
            if let next = pages.next {
                chapterButton(next, title: "Next \(model.unit.noun)", systemImage: symbol, prominent: true)
            }
        }
    }

    private func chapterButton(_ ref: ChapterRef, title: String, systemImage: String, prominent: Bool) -> some View {
        Button {
            Task { await model.go(to: ref, app: app) }
        } label: {
            Label(title, systemImage: systemImage)
                .font(.ui(.callout, .semibold))
                .frame(maxWidth: .infinity)
                .padding(.vertical, 12)
                .foregroundStyle(prominent ? Color.onAccent : Color(white: 0.9))
                .background(prominent ? AnyShapeStyle(Color.brandAccent) : AnyShapeStyle(Color.white.opacity(0.1)),
                            in: RoundedRectangle(cornerRadius: 12, style: .continuous))
        }
        .buttonStyle(.plain)
        .accessibilityHint(ref.label)
    }

    private func failure(_ message: String) -> some View {
        ContentUnavailableView {
            Label("Couldn't open this \(model.unit.noun)", systemImage: "book.closed")
        } description: {
            Text(message)
        } actions: {
            Button("Try again") { Task { await model.load(app: app) } }
                .buttonStyle(.borderedProminent)
        }
        .foregroundStyle(Color(white: 0.9))
    }

    // MARK: Page slider

    /// Beside the page number where there is room (and little height to spare), else in a row of its own.
    private var sliderInBar: Bool { readerWidth >= ComicSpreads.minimumWidth }

    /// Above the bottom bar: the page being dragged to, and the slider when it isn't in the bar.
    @ViewBuilder
    private var sliderRow: some View {
        if let value = sliding.value {
            Text(PageSlider.label(PageSlider.page(value, count: model.pageCount), count: model.pageCount))
                .font(.ui(.headline))
                .monospacedDigit()
                .foregroundStyle(Color(white: 0.9))
                .padding(.horizontal, 16)
                .padding(.vertical, 8)
                .background(Color.black, in: Capsule())
                .overlay(Capsule().strokeBorder(Color(white: 0.6)))
                .padding(.bottom, 12)
                .allowsHitTesting(false)
                // VoiceOver hears it from the slider.
                .accessibilityHidden(true)
        }
        if PageSlider.isOffered(count: model.pageCount), !sliderInBar {
            pageSlider
                .padding(.horizontal, 20)
                .padding(.vertical, 6)
                .frame(maxWidth: .infinity)
                .background(Color.black)
        }
    }

    /// Through the chapter's pages, running the way they are read.
    private var pageSlider: some View {
        let count = model.pageCount
        return Slider(
            value: Binding(get: { sliding.value ?? Double(model.currentPage) }, set: { sliding.move(to: $0) }),
            in: 0...Double(max(count - 1, 1))
        ) { dragging in
            guard !dragging, let value = sliding.release() else { return }
            model.jump(toPage: PageSlider.page(value, count: count))
        }
        .tint(Color(white: 0.85))
        .environment(\.layoutDirection, model.mode.isRightToLeft ? .rightToLeft : .leftToRight)
        .accessibilityElement()
        .accessibilityLabel("Page")
        .accessibilityValue(PageSlider.label(min(model.currentPage, count - 1), count: count))
        .accessibilityAdjustableAction { direction in
            if let page = PageSlider.step(forward: direction == .increment, from: model.shown, count: count) {
                model.jump(toPage: page)
            }
        }
    }

    // MARK: Chrome

    @ToolbarContentBuilder
    private var toolbar: some ToolbarContent {
        // The chapter's title opens the chapter list too (when the book has one).
        if model.chapters.offered, let chapter = model.pages?.chapter {
            let label = model.unit.label(chapter.label, number: chapter.number)
            ToolbarItem(placement: .principal) {
                Button {
                    showChapters = true
                } label: {
                    HStack(spacing: 4) {
                        Text(label)
                            .font(.ui(.headline))
                            .lineLimit(1)
                        Image(systemName: "chevron.down")
                            .font(.ui(.caption2, .semibold))
                            .foregroundStyle(Color(white: 0.6))
                    }
                    .frame(minHeight: 44)
                    .contentShape(Rectangle())
                }
                .buttonStyle(.plain)
                .foregroundStyle(Color(white: 0.9))
                .accessibilityLabel(label)
                .accessibilityHint("Shows the \(model.unit.noun) list")
            }
        }
        // The page reader keeps its view controls up here (the bottom bar is
        // the pages): Chapters sits beside the reading mode.
        if model.chapters.offered {
            ToolbarItem(placement: .topBarTrailing) {
                Button {
                    showChapters = true
                } label: {
                    Label(model.unit.titlePlural, systemImage: "list.bullet")
                }
            }
        }
        // As in the text reader: asks now, for when the prompt didn't come.
        ToolbarItem(placement: .topBarTrailing) {
            Button {
                Task { await model.jumpToLatest(app: app) }
            } label: {
                Label("Jump to latest", systemImage: "arrow.triangle.2.circlepath")
            }
            .disabled(model.isCheckingLatest)
            .accessibilityHint("Goes to where this series was last read, on any device.")
        }
        ToolbarItem(placement: .topBarTrailing) {
            Menu {
                Picker("Reading mode", selection: Binding(get: { model.override }, set: { model.choose($0) })) {
                    ForEach(MangaModeOverride.allCases) { option in
                        if option == .follow {
                            Text(option.title + " · " + model.seriesMode.seriesTitle).tag(option)
                        } else {
                            Text(option.title).tag(option)
                        }
                    }
                }
                if model.mode.isPaged {
                    Divider()
                    Toggle("Two pages side by side in landscape", isOn: $twoPages)
                }
            } label: {
                // The icon shows the way the pages go in the mode in use.
                Label("Reading mode: \(model.override.title)", systemImage: model.mode.symbol)
            }
        }
        ToolbarItemGroup(placement: .bottomBar) {
            // Right to left: Next on the left, the way the pages go.
            let steps = model.mode.chapterSteps
            barButton(steps.left, onLeft: true)
            Spacer()
            if model.pageCount > 0 {
                // One item, so the page number stays centred when it is on its own.
                HStack(spacing: 16) {
                    if sliderInBar, PageSlider.isOffered(count: model.pageCount) {
                        // The arrows and the page number keep their own room.
                        if #available(iOS 27, *) {
                            // Narrower where the bar is: half a foldable iPhone's screen when half open.
                            pageSlider.frame(minWidth: 100, idealWidth: readerWidth - 340, maxWidth: readerWidth - 340)
                        } else {
                            // Before iOS 27 the bar gives a slider that may shrink its least width, and none is half a screen.
                            pageSlider.frame(width: readerWidth - 340)
                        }
                    }
                    pageNumber
                }
            }
            Spacer()
            barButton(steps.right, onLeft: false)
        }
    }

    private var pageNumber: some View {
        VStack(spacing: 1) {
            Text("\(min(model.currentPage, model.pageCount - 1) + 1) / \(model.pageCount)")
                .font(.uiMono(.caption))
            HStack(spacing: 3) {
                Image(systemName: model.mode.symbol)
                Text(model.mode.shortTitle)
            }
            .font(.ui(.caption2))
            .foregroundStyle(Color(white: 0.6))
        }
        // The caption is never cut: the item takes the width it needs.
        .lineLimit(1)
        .fixedSize()
        .foregroundStyle(Color(white: 0.85))
        // With the slider in the bar there is no black row behind it: since iOS 26
        // the bar is see-through there, and a light page hid the number.
        .padding(.horizontal, sliderInBar ? 10 : 0)
        .padding(.vertical, sliderInBar ? 3 : 0)
        .background(Color.black.opacity(sliderInBar ? 0.85 : 0), in: Capsule())
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("Page \(min(model.currentPage, model.pageCount - 1) + 1) of \(model.pageCount), \(model.mode.title)")
    }

    private func barButton(_ step: MangaReadingMode.ChapterStep, onLeft: Bool) -> some View {
        let ref = step == .next ? model.pages?.next : model.pages?.prev
        return Button {
            if let ref { Task { await model.go(to: ref, app: app) } }
        } label: {
            Label(step == .next ? "Next \(model.unit.noun)" : "Previous \(model.unit.noun)",
                  systemImage: onLeft ? "chevron.left" : "chevron.right")
        }
        .disabled(ref == nil)
    }
}

/// Paged reading (ltr / rtl): one page per screen, or two side by side
/// (`ComicSpreads`), then an end page with the chapter links. Right to left
/// lays the pages out mirrored, so a swipe to the right and a tap on the
/// left go forward; the keyboard's right arrow is the next page either way.
private struct PagedManga<End: View>: View {
    @Environment(AppModel.self) private var app
    let pages: MangaPages
    let model: MangaReaderModel
    let sideBySide: Bool
    /// All of the reader, what is under the bars included.
    let size: CGSize
    /// A hardware keyboard turns pages (not while a sheet is over the reader).
    let keysActive: Bool
    var onToggleChrome: () -> Void
    var onTurn: () -> Void
    @ViewBuilder var endPage: () -> End

    /// Which pages are shown together. Changes only for pages still to come.
    @State private var layout: ComicSpreads
    @State private var visible = VisibleSpreads()
    /// The spread settled on, by its first page (0-based; `count` is the end page).
    @State private var page = 0
    /// The scroll view's position, by page id.
    @State private var shown: Int?
    @State private var started = false
    /// The size the strip has settled at (`realign`).
    @State private var laidOutSize = CGSize.zero
    @State private var strip = ScrollViewFinder.Found()
    @State private var realigning: Task<Void, Never>?
    /// The reader in its window, for taps.
    @State private var area = CGRect.zero

    init(pages: MangaPages, model: MangaReaderModel, sideBySide: Bool, size: CGSize, keysActive: Bool,
         onToggleChrome: @escaping () -> Void, onTurn: @escaping () -> Void, @ViewBuilder endPage: @escaping () -> End) {
        self.pages = pages
        self.model = model
        self.sideBySide = sideBySide
        self.size = size
        self.keysActive = keysActive
        self.onToggleChrome = onToggleChrome
        self.onTurn = onTurn
        self.endPage = endPage
        _layout = State(initialValue: model.spreads(sideBySide: sideBySide))
    }

    private var count: Int { pages.pages.count }
    private var rightToLeft: Bool { model.mode.isRightToLeft }

    /// What the strip holds, each by its first page; `count` is the end page.
    private var steps: [Int] { layout.spreads.map(\.first) + [count] }

    /// The pages of a step. The end page is past the last image: it counts as that one.
    private func spread(at step: Int) -> ComicSpreads.Spread {
        step < count ? layout.spreads[layout.index(of: step)] : ComicSpreads.Spread(count - 1, count - 1)
    }

    var body: some View {
        // A paging scroll view rather than a page-style TabView, which jumped
        // a page when the chrome hid (its safe area changed mid-turn).
        let near = nearSteps
        ScrollView(.horizontal) {
            // Not lazy: a lazy stack guesses the width of what it hasn't laid
            // out, and after a rotation stopped between two pages. Only the
            // pages beside the one shown have anything in them.
            HStack(spacing: 0) {
                ForEach(steps, id: \.self) { step in
                    Group {
                        if !near.contains(step) {
                            Color.clear
                        } else if step < count {
                            let spread = spread(at: step)
                            ZoomablePage(onTap: { point, _ in
                                perform(TapZones.action(at: point, in: area, rightToLeft: rightToLeft))
                            }) {
                                images(spread)
                            }
                        } else {
                            endPage()
                                .contentShape(Rectangle())
                                .onTapGesture(coordinateSpace: .global) { location in
                                    perform(TapZones.action(at: location, in: area, rightToLeft: rightToLeft))
                                }
                        }
                    }
                    // Pages keep their own (left-to-right) layout inside a mirrored strip.
                    .environment(\.layoutDirection, .leftToRight)
                    .background { if near.contains(step) { visibility(of: step) } }
                    .frame(width: size.width, height: size.height)
                    .id(step)
                }
            }
            .scrollTargetLayout()
        }
        .scrollTargetBehavior(.paging)
        .scrollPosition(id: $shown)
        .scrollIndicators(.hidden)
        // Right to left: page 2 sits to the left of page 1.
        .environment(\.layoutDirection, rightToLeft ? .rightToLeft : .leftToRight)
        .onGeometryChange(for: CGRect.self) { $0.frame(in: .global) } action: { area = $0 }
        .background(ScrollViewFinder(found: strip))
        .onChange(of: size) { realign() }
        .background(HardwareKeys(active: keysActive) { perform($0.pageAction) })
        .accessibilityAction(named: "Next page") { turn(forward: true) }
        .accessibilityAction(named: "Previous page") { turn(forward: false) }
        .onAppear(perform: start)
        #if DEBUG
        .task { await debugTurns() }
        #endif
        .onChange(of: shown) { _, value in
            // While the reader changes size the strip slides about: no turns.
            guard let value, value != page, size == laidOutSize else { return }
            page = value
            if model.isTracking { onTurn() }
            model.pagesShown(spread(at: value), app: app)
        }
        .onChange(of: model.scrollRequest) { _, request in
            guard let request else { return }
            go(to: request.index)
            if model.isTracking {
                // Also when that page was on screen already.
                model.pagesShown(spread(at: page), app: app)
            } else {
                model.laidOut(spread(at: page), app: app)
                settle()
            }
        }
    }

    /// The step shown (or being turned to) and the ones beside it, loaded
    /// before they are turned to; and those still sliding out of view.
    private var nearSteps: Set<Int> {
        let steps = steps
        var near = visible.steps
        for step in [page, shown ?? page] {
            guard let index = steps.firstIndex(of: step) else { continue }
            near.formUnion(steps[max(index - 1, 0)...min(index + 1, steps.count - 1)])
        }
        return near
    }

    private func visibility(of step: Int) -> some View {
        Color.clear
            .onGeometryChange(for: Bool.self) { proxy in
                let frame = proxy.frame(in: .scrollView(axis: .horizontal))
                return frame.maxX > 1 && frame.minX < frame.width - 1
            } action: { visible.set(step, $0) }
            .onDisappear { visible.set(step, false) }
    }

    /// One page, or two that each get half the reader from the start, so
    /// loading moves nothing, and meet in the middle.
    @ViewBuilder
    private func images(_ spread: ComicSpreads.Spread) -> some View {
        if spread.isAlone {
            image(spread.first)
        } else {
            HStack(spacing: 0) {
                ForEach(Array(spread.leftToRight(rightToLeft: rightToLeft).enumerated()), id: \.element) { side, index in
                    image(index, alignment: side == 0 ? .trailing : .leading)
                        // Read in reading order.
                        .accessibilitySortPriority(index == spread.first ? 1 : 0)
                }
            }
            .accessibilityElement(children: .contain)
            // The series decides the order, not the device's language.
            .environment(\.layoutDirection, .leftToRight)
        }
    }

    private func image(_ index: Int, alignment: Alignment = .center) -> some View {
        PageImage(url: model.source(for: pages.pages[index]), index: index, count: count,
                  alignment: alignment) { imageLoaded(index, size: $0) }
    }

    /// A page the server gave no size for has loaded and is wide: the pages still to come are paired anew.
    private func imageLoaded(_ index: Int, size: CGSize) {
        guard model.imageLoaded(index, size: size) else { return }
        let furthest = max(page, shown ?? page, visible.furthest)
        layout = layout.foundWide(index, shownThrough: spread(at: furthest).last)
    }

    private func start() {
        guard !started else { return }
        started = true
        laidOutSize = size
        go(to: model.keptPage)
        model.laidOut(spread(at: page), app: app)
        settle()
    }

    /// To the spread with page `index`, without a turn.
    private func go(to index: Int) {
        page = layout.spreads[layout.index(of: index)].first
        shown = page
    }

    /// The reader changed size with the same layout (a rotation with one page
    /// at a time, a resized window): the strip stops between two pages, so
    /// it is put back on the one it was on.
    private func realign() {
        realigning?.cancel()
        realigning = Task {
            // Once the strip has its new size.
            try? await Task.sleep(for: .milliseconds(50))
            guard !Task.isCancelled else { return }
            if let view = strip.scrollView, let index = steps.firstIndex(of: page) {
                // From the left: right to left, the first page is at the far end.
                let place = rightToLeft ? steps.count - 1 - index : index
                view.contentOffset.x = CGFloat(place) * size.width - view.adjustedContentInset.left
            }
            try? await Task.sleep(for: .milliseconds(50))
            guard !Task.isCancelled else { return }
            shown = page
            laidOutSize = size
        }
    }

    /// Positions count once the restored page has settled. As in the text
    /// reader the restored page isn't a new position; only the end counts.
    private func settle() {
        guard !model.isTracking else { return }
        Task {
            try? await Task.sleep(for: .milliseconds(600))
            guard model.chapterId == pages.chapter.id else { return }
            model.startTracking(app: app)
        }
    }

    private func turn(forward: Bool) {
        // From the page being turned to: quick key presses each count.
        let steps = steps
        let target = (steps.firstIndex(of: shown ?? page) ?? 0) + (forward ? 1 : -1)
        if steps.indices.contains(target) {
            withAnimation(.easeOut(duration: 0.25)) { shown = steps[target] }
        } else if forward, let next = pages.next, next.downloaded != false {
            // Past the end page: the next chapter, as its button would.
            Task { await model.go(to: next, app: app) }
        }
    }

    private func perform(_ action: TapZones.Action) {
        switch action {
        case .next: turn(forward: true)
        case .previous: turn(forward: false)
        case .toggleChrome: onToggleChrome()
        }
    }

    #if DEBUG
    /// Debug builds only: `-debugMangaTurns <n>` turns n pages forward, one a
    /// second, once the first chapter is shown (through the tap-zone path).
    private func debugTurns() async {
        let turns = UserDefaults.standard.integer(forKey: "debugMangaTurns")
        // Once per launch, on the first chapter shown.
        guard turns > 0, !DebugMangaTurns.done else { return }
        DebugMangaTurns.done = true
        try? await Task.sleep(for: .seconds(1.5))
        for _ in 0..<turns {
            try? await Task.sleep(for: .seconds(1))
            turn(forward: true)
        }
    }
    #endif
}

/// The spreads with any part on screen (two during a turn), by their first
/// page. Not observed: nothing is drawn from it.
@MainActor
private final class VisibleSpreads {
    private(set) var steps: Set<Int> = []
    var furthest: Int { steps.max() ?? 0 }

    func set(_ step: Int, _ isVisible: Bool) {
        if isVisible { steps.insert(step) } else { steps.remove(step) }
    }
}

/// Finds the scroll view it is put behind.
private struct ScrollViewFinder: UIViewRepresentable {
    @MainActor
    final class Found {
        fileprivate weak var view: UIView?
        var scrollView: UIScrollView? { view.flatMap(KeyScroller.scrollView(near:)) }
    }

    let found: Found

    func makeUIView(context: Context) -> UIView {
        let view = UIView()
        view.isUserInteractionEnabled = false
        found.view = view
        return view
    }

    func updateUIView(_ view: UIView, context: Context) {}
}

#if DEBUG
@MainActor private enum DebugMangaTurns {
    static var done = false
}
#endif

/// Vertical (webtoon) reading: pages stacked full width, then the end of
/// the chapter. Pinch (or double-tap) zooms the strip by laying it out
/// wider, so the scroll view pans it in both directions.
private struct VerticalManga<End: View>: View {
    @Environment(AppModel.self) private var app
    let pages: MangaPages
    let model: MangaReaderModel
    /// A hardware keyboard scrolls (not while a sheet is over the reader).
    let keysActive: Bool
    var onToggleChrome: () -> Void
    @ViewBuilder var endPage: () -> End

    @State private var topPage: Int?
    @State private var zoom: CGFloat = 1
    @State private var pinchBase: CGFloat?
    @State private var started = false
    /// The last page's bottom (or the end page after it) is on screen.
    @State private var lastBottomVisible = false
    @State private var endPageVisible = false

    private var count: Int { pages.pages.count }
    private static var space: String { "mangaStrip" }

    /// The page to report: the last one once the end is in view (the read
    /// mark), else the top page.
    private func report() {
        guard started else { return }
        if lastBottomVisible || endPageVisible {
            model.pageShown(count - 1, app: app)
        } else if let topPage, topPage < count {
            model.pageShown(min(topPage, count - 1), app: app)
        }
    }
    private static var maxZoom: CGFloat { 3 }

    var body: some View {
        GeometryReader { geo in
            let width = min(geo.size.width, 900) * zoom
            ScrollView(zoom > 1.01 ? [.vertical, .horizontal] : .vertical) {
                LazyVStack(spacing: 0) {
                    // By place, as `topPage` counts: by page number (from 1) going to a page went to the one before.
                    ForEach(Array(pages.pages.enumerated()), id: \.offset) { index, item in
                        PageImage(url: model.source(for: item), index: index, count: count,
                                  fillWidth: true, aspect: item.aspect)
                            .frame(width: width)
                            .modifier(LastPageBottom(active: index == count - 1, space: Self.space,
                                                     viewportHeight: geo.size.height) { lastBottomVisible = $0 })
                    }
                    endPage()
                        .frame(width: min(geo.size.width, 900), height: max(geo.size.height * 0.7, 320))
                        .frame(width: width)
                        .id(count)
                        // The last page counts as read once the end comes into view.
                        .onAppear { endPageVisible = true }
                        .onDisappear { endPageVisible = false }
                }
                .scrollTargetLayout()
                .frame(minWidth: geo.size.width)
            }
            .scrollPosition(id: $topPage, anchor: .top)
            .coordinateSpace(.named(Self.space))
            .contentMargins(.top, 56, for: .scrollContent)
            .simultaneousGesture(
                MagnifyGesture()
                    .onChanged { value in
                        let base = pinchBase ?? zoom
                        pinchBase = base
                        zoom = min(max(base * value.magnification, 1), Self.maxZoom)
                    }
                    .onEnded { _ in pinchBase = nil }
            )
            .onTapGesture(count: 2) {
                withAnimation(.easeInOut(duration: 0.2)) { zoom = zoom > 1.01 ? 1 : 2 }
            }
            .onTapGesture { onToggleChrome() }
            .background(ScrollKeys(active: keysActive, overlap: 48) { forward in
                // Past the end: the next chapter, as its button would.
                if forward, let next = pages.next, next.downloaded != false {
                    Task { await model.go(to: next, app: app) }
                }
            })
        }
        .accessibilityAction(named: "Zoom in or out") { zoom = zoom > 1.01 ? 1 : 2 }
        .onAppear(perform: start)
        #if DEBUG
        // Debug builds only: `-debugMangaScrollTo <index>` scrolls the strip
        // there two seconds after opening (`count` is the end of the chapter).
        .task {
            let target = UserDefaults.standard.integer(forKey: "debugMangaScrollTo")
            guard target > 0 else { return }
            try? await Task.sleep(for: .seconds(2))
            withAnimation { topPage = min(target, count) }
        }
        #endif
        .onChange(of: topPage) { report() }
        .onChange(of: lastBottomVisible) { report() }
        .onChange(of: endPageVisible) { report() }
        .onChange(of: model.scrollRequest) { _, request in
            guard let request else { return }
            topPage = min(max(request.index, 0), count - 1)
            settle(reporting: started)
        }
    }

    private func start() {
        guard !started else { return }
        let page = min(max(model.keptPage, 0), count - 1)
        topPage = page
        model.laidOut(ComicSpreads.Spread(page, page), app: app)
        settle()
    }

    /// `reporting`: gone to by the reader, perhaps on screen already, so
    /// nothing else would notice.
    private func settle(reporting: Bool = false) {
        Task {
            try? await Task.sleep(for: .milliseconds(600))
            guard model.chapterId == pages.chapter.id else { return }
            started = true
            model.isTracking = true
            // A short chapter (or one restored near its end) shows the end straight away.
            if reporting || lastBottomVisible || endPageVisible { report() }
        }
    }
}

/// Reports whether the last page's bottom edge is on screen in the strip.
private struct LastPageBottom: ViewModifier {
    let active: Bool
    let space: String
    let viewportHeight: CGFloat
    let onChange: (Bool) -> Void

    func body(content: Content) -> some View {
        if active {
            content
                .onGeometryChange(for: Bool.self) { proxy in
                    let bottom = proxy.frame(in: .named(space)).maxY
                    return bottom > 0 && bottom <= viewportHeight + 4
                } action: { onChange($0) }
                .onDisappear { onChange(false) }
        } else {
            content
        }
    }
}
