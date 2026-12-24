import SwiftUI

/// Makes the mini-player's room reach the lists inside a navigation stack.
///
/// The bar sits in a `safeAreaInset` around each tab's `NavigationStack`, so
/// it stays put while screens are pushed. iOS 27 doesn't hand that inset on to
/// the screens inside the stack, and the end of every tab's list stayed under
/// the bar. This view, behind the bar, gives the stack's navigation controller
/// whatever part of the bar's height its screens lack: all of it there,
/// nothing where the system passes it on, so it never counts twice.
///
/// In the sidebar layout the bar lies around the whole split view, for the
/// same reason: inside the detail column it would belong to the section's
/// first screen only. The room goes to the detail column's navigation
/// controller, and `onSpan` hears which part of the bar's width that column
/// has, as the sidebar comes and goes.
struct MiniPlayerRoom: UIViewRepresentable {
    /// What of the bar's width lies outside the detail column, on each side.
    struct Span: Equatable {
        var left: CGFloat = 0
        var right: CGFloat = 0
    }

    /// Only in the sidebar layout.
    var onSpan: ((Span) -> Void)?

    func makeUIView(context: Context) -> RoomView { RoomView() }
    func updateUIView(_ view: RoomView, context: Context) {
        view.onSpan = onSpan
        view.setNeedsLayout()
    }

    static func dismantleUIView(_ view: RoomView, coordinator: ()) { view.takeBack() }

    /// How much to add for a bar whose top is `barTop` (in the stack's own
    /// view, `height` tall), when `safeArea` is kept clear at the bottom already.
    nonisolated static func missing(height: CGFloat, barTop: CGFloat, barHeight: CGFloat, safeArea: CGFloat) -> CGFloat {
        guard barHeight > 0 else { return 0 }
        return min(max(height - barTop - safeArea, 0), barHeight)
    }

    /// The part of a bar `barWidth` wide beside the detail column, which goes
    /// from `minX` to `maxX` as the bar measures. Up to iOS 18 the column
    /// starts where the sidebar ends; from iOS 26 it goes on under the
    /// sidebar, which then is in its safe area.
    nonisolated static func span(barWidth: CGFloat, minX: CGFloat, maxX: CGFloat,
                                 safeLeft: CGFloat, safeRight: CGFloat) -> Span {
        let start = max(minX + safeLeft, 0)
        let end = min(maxX - safeRight, barWidth)
        guard end > start else { return Span() }
        return Span(left: start, right: barWidth - end)
    }

    final class RoomView: UIView {
        private weak var stack: UINavigationController?
        /// What this view added, and the stack's whole inset after that.
        private var added: CGFloat = 0
        private var total: CGFloat = 0
        var onSpan: ((Span) -> Void)?
        private var span: Span?
        /// In the detail column, to hear of its changes.
        private let probe = ColumnProbe()

        override init(frame: CGRect) {
            super.init(frame: frame)
            isUserInteractionEnabled = false
            isAccessibilityElement = false
            probe.onChange = { [weak self] in self?.columnChanged() }
        }

        @available(*, unavailable)
        required init?(coder: NSCoder) { nil }

        override func didMoveToWindow() {
            super.didMoveToWindow()
            if window != nil { setNeedsLayout() }
        }

        override func layoutSubviews() {
            super.layoutSubviews()
            // After this layout pass, when the stack is in place and has its own
            // insets; and once more when an animated change has settled.
            for delay in [0, 0.5] {
                DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in
                    self?.adjust()
                    self?.reportSpan()
                }
            }
        }

        /// The bar's layout is going away (the tab bar takes over): the column
        /// may outlive it.
        func takeBack() {
            onSpan = nil
            probe.onChange = nil
            probe.removeFromSuperview()
            if let stack, added > 0, stack.additionalSafeAreaInsets.bottom == total {
                stack.additionalSafeAreaInsets.bottom = total - added
            }
            stack = nil
            added = 0
            total = 0
        }

        /// The sidebar comes or goes, or the column is another one: the bar
        /// moves along, in the time the system takes for it.
        private func columnChanged() {
            let duration = UIView.inheritedAnimationDuration
            // Not at once: this can be in the middle of SwiftUI's own update.
            DispatchQueue.main.async { [weak self] in
                self?.adjust()
                self?.reportSpan(duration: duration)
            }
        }

        private func reportSpan(duration: TimeInterval = 0) {
            guard let onSpan, window != nil, bounds.width > 0 else { return }
            var new = Span()
            if let column = stack?.viewIfLoaded, column.window != nil {
                if probe.superview !== column {
                    probe.frame = column.bounds
                    column.insertSubview(probe, at: 0)
                }
                let frame = convert(column.bounds, from: column)
                new = MiniPlayerRoom.span(barWidth: bounds.width, minX: frame.minX, maxX: frame.maxX,
                                          safeLeft: column.safeAreaInsets.left, safeRight: column.safeAreaInsets.right)
            }
            guard new != span else { return }
            span = new
            withAnimation(duration > 0 ? .easeInOut(duration: duration) : nil) { onSpan(new) }
        }

        private func adjust() {
            guard window != nil else { return }
            if stack?.viewIfLoaded?.window == nil {
                stack = nearestStack()
                added = 0
                total = 0
            }
            guard let stack else { return }
            // Set by something else since: nothing of it is this view's.
            if stack.additionalSafeAreaInsets.bottom != total { added = 0 }
            // The screen's own view says what reached it (its bars included).
            let top: UIView = stack.topViewController?.viewIfLoaded.flatMap { $0.window == nil ? nil : $0 } ?? stack.view
            let needed = MiniPlayerRoom.missing(height: stack.view.bounds.height, barTop: convert(bounds, to: stack.view).minY,
                                                barHeight: bounds.height, safeArea: top.safeAreaInsets.bottom - added)
            guard abs(needed - added) > 0.5 else { return }
            total = stack.additionalSafeAreaInsets.bottom - added + needed
            added = needed
            stack.additionalSafeAreaInsets.bottom = total
        }

        /// The navigation controller this bar lies around; nil when the bar is
        /// inside one, on one of its screens.
        private func nearestStack() -> UINavigationController? {
            var responder: UIResponder? = self
            while let current = responder {
                if let controller = current as? UIViewController {
                    // Never past the section's own tab, into another one.
                    if controller is UINavigationController || controller is UITabBarController
                        || controller is UISplitViewController { return nil }
                    if let found = Self.stack(in: controller) { return found }
                }
                responder = current.next
            }
            return nil
        }

        private static func stack(in controller: UIViewController) -> UINavigationController? {
            if let stack = controller as? UINavigationController { return stack }
            // The sidebar layout: the detail column's, not the sidebar's own.
            if let split = controller as? UISplitViewController {
                guard let detail = split.viewController(for: .secondary) else { return nil }
                return stack(in: detail)
            }
            for child in controller.children {
                if let found = stack(in: child) { return found }
            }
            return nil
        }
    }

    /// Says when the view it fills changes its size, safe area or window.
    private final class ColumnProbe: UIView {
        var onChange: (() -> Void)?

        init() {
            super.init(frame: .zero)
            isUserInteractionEnabled = false
            isAccessibilityElement = false
            autoresizingMask = [.flexibleWidth, .flexibleHeight]
        }

        @available(*, unavailable)
        required init?(coder: NSCoder) { nil }

        override func layoutSubviews() {
            super.layoutSubviews()
            onChange?()
        }

        override func safeAreaInsetsDidChange() {
            super.safeAreaInsetsDidChange()
            onChange?()
        }

        override func didMoveToWindow() {
            super.didMoveToWindow()
            onChange?()
        }
    }
}
