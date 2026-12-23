import SwiftUI
import UIKit

/// The keys of a hardware keyboard that the readers and the player answer to.
enum HardwareKey: CaseIterable {
    case left, right, up, down, space, shiftSpace, pageUp, pageDown

    /// The ones that turn pages in a paged reader.
    static let paging: [HardwareKey] = [.left, .right, .space, .shiftSpace, .pageUp, .pageDown]
    /// The ones that scroll a reader that isn't paged.
    static let scrolling: [HardwareKey] = [.up, .down, .space, .shiftSpace, .pageUp, .pageDown]

    /// What it does in a paged reader. The arrows follow the tap zones: right
    /// to left (manga), the left one goes forward. Space and the page keys go
    /// by reading order whichever way the pages run.
    func pageAction(rightToLeft: Bool = false) -> TapZones.Action {
        switch self {
        case .left: rightToLeft ? .next : .previous
        case .right: rightToLeft ? .previous : .next
        case .down, .space, .pageDown: .next
        case .up, .shiftSpace, .pageUp: .previous
        }
    }

    enum PlayerAction: Equatable { case togglePlay, skipBack, skipForward }

    /// What it does in the audiobook player; nil: nothing.
    var playerAction: PlayerAction? {
        switch self {
        case .space: .togglePlay
        case .left: .skipBack
        case .right: .skipForward
        case .up, .down, .shiftSpace, .pageUp, .pageDown: nil
        }
    }

    fileprivate var input: (String, UIKeyModifierFlags) {
        switch self {
        case .left: (UIKeyCommand.inputLeftArrow, [])
        case .right: (UIKeyCommand.inputRightArrow, [])
        case .up: (UIKeyCommand.inputUpArrow, [])
        case .down: (UIKeyCommand.inputDownArrow, [])
        case .space: (" ", [])
        case .shiftSpace: (" ", .shift)
        case .pageUp: (UIKeyCommand.inputPageUp, [])
        case .pageDown: (UIKeyCommand.inputPageDown, [])
        }
    }
}

/// Takes `keys` while it is on screen and `active` (no sheet over the
/// screen). An invisible view that is the first responder: a text field that
/// is being typed in is the first responder instead, so the keys are its own.
/// They come before the system's own use of them (scrolling, moving the focus).
struct HardwareKeys: UIViewRepresentable {
    var keys: [HardwareKey] = HardwareKey.paging
    let active: Bool
    let onKey: (HardwareKey) -> Void

    func makeUIView(context: Context) -> HardwareKeysView { HardwareKeysView(keys: keys) }

    func updateUIView(_ view: HardwareKeysView, context: Context) {
        view.onKey = onKey
        view.active = active
    }

    func sizeThatFits(_ proposal: ProposedViewSize, uiView: HardwareKeysView, context: Context) -> CGSize? { .zero }
}

/// `HardwareKeys` for a reader that scrolls: a screenful at a time, put
/// behind the scroll view it moves (Android's `PageKeyMap.scrollStep`).
struct ScrollKeys: UIViewRepresentable {
    let active: Bool
    /// How much of what was on screen stays there.
    let overlap: CGFloat
    /// Changes when the reader is tapped: text that was selected had the keys until then.
    var taps = 0
    /// Any of the keys was pressed.
    var onPress: () -> Void = {}
    /// A key pressed with nothing further to scroll to that way.
    let onEnd: (_ forward: Bool) -> Void

    func makeCoordinator() -> KeyScroller { KeyScroller() }

    func makeUIView(context: Context) -> HardwareKeysView { HardwareKeysView(keys: HardwareKey.scrolling) }

    func updateUIView(_ view: HardwareKeysView, context: Context) {
        let scroller = context.coordinator
        view.onKey = { [weak view, overlap, onPress, onEnd] key in
            onPress()
            guard let scrollView = view.flatMap(KeyScroller.scrollView(near:)) else { return }
            let forward = key.pageAction() == .next
            if !scroller.scroll(scrollView, forward: forward, overlap: overlap) { onEnd(forward) }
        }
        view.active = active
        if scroller.taps != taps {
            scroller.taps = taps
            view.claimSoon()
        }
    }

    func sizeThatFits(_ proposal: ProposedViewSize, uiView: HardwareKeysView, context: Context) -> CGSize? { .zero }
}

/// Scrolls a scroll view by about a screenful for each key press.
@MainActor
final class KeyScroller {
    fileprivate var taps = 0
    /// Where the last press is still scrolling to: quick presses each count.
    private var target: (y: CGFloat, until: Date)?

    /// A screen less `overlap`, so the last lines stay in view; never less than half of it.
    nonisolated static func step(viewport: CGFloat, overlap: CGFloat) -> CGFloat {
        max(viewport - max(overlap, 0), viewport / 2, 1)
    }

    /// False when it is at that end already.
    func scroll(_ view: UIScrollView, forward: Bool, overlap: CGFloat) -> Bool {
        let top = -view.adjustedContentInset.top
        let bottom = max(view.contentSize.height + view.adjustedContentInset.bottom - view.bounds.height, top)
        let now = view.contentOffset.y
        guard forward ? now < bottom - 1 : now > top + 1 else { return false }
        // Clear of the bars: what is under them isn't being read.
        let visible = view.bounds.height - view.safeAreaInsets.top - view.safeAreaInsets.bottom
        let step = Self.step(viewport: visible, overlap: overlap)
        var from = now
        if let target, target.until > Date(), !view.isTracking { from = target.y }
        let y = min(max(from + (forward ? step : -step), top), bottom)
        target = (y, Date().addingTimeInterval(0.35))
        view.setContentOffset(CGPoint(x: view.contentOffset.x, y: y), animated: true)
        return true
    }

    /// The scroll view beside `view` (not a text view, which is one too).
    static func scrollView(near view: UIView) -> UIScrollView? {
        var above = view.superview
        while let container = above {
            var level = container.subviews
            while !level.isEmpty {
                if let found = level.lazy.compactMap({ $0 as? UIScrollView }).first(where: { !($0 is UITextView) }) { return found }
                level = level.flatMap(\.subviews)
            }
            above = container.superview
        }
        return nil
    }
}

/// Tells when a scroll view is scrolled by hand (a finger or a trackpad),
/// never when the app scrolls it. Put behind the scroll view's content.
struct HandScrolling: UIViewRepresentable {
    /// The scrolling started.
    let onBegin: () -> Void
    /// It has come to rest.
    let onRest: () -> Void

    func makeUIView(context: Context) -> HandScrollingView { HandScrollingView() }

    func updateUIView(_ view: HandScrollingView, context: Context) {
        view.onBegin = onBegin
        view.onRest = onRest
    }

    func sizeThatFits(_ proposal: ProposedViewSize, uiView: HandScrollingView, context: Context) -> CGSize? { .zero }
}

final class HandScrollingView: UIView {
    var onBegin: (() -> Void)?
    var onRest: (() -> Void)?
    private weak var scrollView: UIScrollView?
    private var resting: Task<Void, Never>?

    init() {
        super.init(frame: .zero)
        isUserInteractionEnabled = false
        isAccessibilityElement = false
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

    override func didMoveToWindow() {
        super.didMoveToWindow()
        var above = window == nil ? nil : superview
        while let view = above, !(view is UIScrollView) { above = view.superview }
        let found = above as? UIScrollView
        guard found !== scrollView else { return }
        scrollView?.panGestureRecognizer.removeTarget(self, action: #selector(panned(_:)))
        scrollView = found
        found?.panGestureRecognizer.addTarget(self, action: #selector(panned(_:)))
    }

    @objc func panned(_ pan: UIPanGestureRecognizer) {
        switch pan.state {
        case .began:
            resting?.cancel()
            onBegin?()
        case .ended, .cancelled:
            resting?.cancel()
            resting = Task { [weak self] in
                repeat {
                    try? await Task.sleep(for: .milliseconds(100))
                    guard !Task.isCancelled else { return }
                } while self?.scrollView?.isDecelerating == true
                self?.onRest?()
            }
        default:
            break
        }
    }
}

final class HardwareKeysView: UIView {
    var onKey: ((HardwareKey) -> Void)?
    var active = false {
        didSet {
            guard active != oldValue else { return }
            if active { claimSoon() } else { resignFirstResponder() }
        }
    }

    private let keys: [HardwareKey]
    private var commands: [UIKeyCommand] = []

    init(keys: [HardwareKey]) {
        self.keys = keys
        super.init(frame: .zero)
        isAccessibilityElement = false
        commands = keys.map { key in
            let (input, modifiers) = key.input
            let command = UIKeyCommand(input: input, modifierFlags: modifiers, action: #selector(pressed(_:)))
            command.wantsPriorityOverSystemBehavior = true
            // One page (or skip) per press.
            if #available(iOS 26.0, *) { command.repeatBehavior = .nonRepeatable }
            return command
        }
        // Whatever took the keys may be done with them.
        let center = NotificationCenter.default
        for name in [UIApplication.didBecomeActiveNotification, UIWindow.didBecomeKeyNotification,
                     UITextField.textDidEndEditingNotification, UITextView.textDidEndEditingNotification] {
            center.addObserver(self, selector: #selector(claimSoon), name: name, object: nil)
        }
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

    override var canBecomeFirstResponder: Bool { active }
    override var keyCommands: [UIKeyCommand]? { active ? commands : nil }

    override func didMoveToWindow() {
        super.didMoveToWindow()
        if window != nil { claimSoon() }
    }

    /// Now, and once a sheet that is closing has gone.
    @objc func claimSoon() {
        for delay in [0, 0.7] {
            DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in self?.claim() }
        }
    }

    private func claim() {
        guard active, let window, !isFirstResponder, !Self.isTyping(in: window) else { return }
        becomeFirstResponder()
    }

    /// Text is being typed, or is selected, in `view` or below it.
    static func isTyping(in view: UIView) -> Bool {
        if view.isFirstResponder {
            // Text that is only read keeps the keys for as long as some of it is selected.
            if let text = view as? UITextView, !text.isEditable { return text.selectedRange.length > 0 }
            return view is UITextInput
        }
        return view.subviews.contains(where: isTyping)
    }

    @objc private func pressed(_ command: UIKeyCommand) {
        guard active, let key = keys.first(where: { $0.input == (command.input ?? "", command.modifierFlags) }) else { return }
        onKey?(key)
    }
}
