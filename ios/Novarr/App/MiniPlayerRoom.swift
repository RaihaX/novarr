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
/// In the iPad's sidebar layout the bar is part of the section's first screen
/// (the split view's column is the navigation controller), which has the
/// inset already: nothing is added.
struct MiniPlayerRoom: UIViewRepresentable {
    func makeUIView(context: Context) -> RoomView { RoomView() }
    func updateUIView(_ view: RoomView, context: Context) { view.setNeedsLayout() }

    /// How much to add for a bar whose top is `barTop` (in the stack's own
    /// view, `height` tall), when `safeArea` is kept clear at the bottom already.
    nonisolated static func missing(height: CGFloat, barTop: CGFloat, barHeight: CGFloat, safeArea: CGFloat) -> CGFloat {
        guard barHeight > 0 else { return 0 }
        return min(max(height - barTop - safeArea, 0), barHeight)
    }

    final class RoomView: UIView {
        private weak var stack: UINavigationController?
        /// What this view added, and the stack's whole inset after that.
        private var added: CGFloat = 0
        private var total: CGFloat = 0

        override init(frame: CGRect) {
            super.init(frame: frame)
            isUserInteractionEnabled = false
            isAccessibilityElement = false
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
                DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in self?.adjust() }
            }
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
            for child in controller.children {
                if let found = stack(in: child) { return found }
            }
            return nil
        }
    }
}
