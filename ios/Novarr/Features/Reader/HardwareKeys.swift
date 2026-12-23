import SwiftUI
import UIKit

/// The keys of a hardware keyboard that the readers and the player answer to.
enum HardwareKey: CaseIterable {
    case left, right, space, shiftSpace, pageUp, pageDown

    /// What it does in a paged reader. The arrows follow the tap zones: right
    /// to left (manga), the left one goes forward. Space and the page keys go
    /// by reading order whichever way the pages run.
    func pageAction(rightToLeft: Bool = false) -> TapZones.Action {
        switch self {
        case .left: rightToLeft ? .next : .previous
        case .right: rightToLeft ? .previous : .next
        case .space, .pageDown: .next
        case .shiftSpace, .pageUp: .previous
        }
    }

    enum PlayerAction: Equatable { case togglePlay, skipBack, skipForward }

    /// What it does in the audiobook player; nil: nothing.
    var playerAction: PlayerAction? {
        switch self {
        case .space: .togglePlay
        case .left: .skipBack
        case .right: .skipForward
        case .shiftSpace, .pageUp, .pageDown: nil
        }
    }

    fileprivate var input: (String, UIKeyModifierFlags) {
        switch self {
        case .left: (UIKeyCommand.inputLeftArrow, [])
        case .right: (UIKeyCommand.inputRightArrow, [])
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
    var keys: [HardwareKey] = HardwareKey.allCases
    let active: Bool
    let onKey: (HardwareKey) -> Void

    func makeUIView(context: Context) -> HardwareKeysView { HardwareKeysView(keys: keys) }

    func updateUIView(_ view: HardwareKeysView, context: Context) {
        view.onKey = onKey
        view.active = active
    }

    func sizeThatFits(_ proposal: ProposedViewSize, uiView: HardwareKeysView, context: Context) -> CGSize? { .zero }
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
    @objc private func claimSoon() {
        for delay in [0, 0.7] {
            DispatchQueue.main.asyncAfter(deadline: .now() + delay) { [weak self] in self?.claim() }
        }
    }

    private func claim() {
        guard active, let window, !isFirstResponder, !Self.isTyping(in: window) else { return }
        becomeFirstResponder()
    }

    /// Text is being typed in `view` or below it.
    static func isTyping(in view: UIView) -> Bool {
        if view.isFirstResponder { return view is UITextInput }
        return view.subviews.contains(where: isTyping)
    }

    @objc private func pressed(_ command: UIKeyCommand) {
        guard active, let key = keys.first(where: { $0.input == (command.input ?? "", command.modifierFlags) }) else { return }
        onKey?(key)
    }
}
