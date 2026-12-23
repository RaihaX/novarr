import SwiftUI

/// The player in Big button mode: one tap target over the whole screen that
/// plays / pauses, with the state in big words, and nothing that seeks or
/// skips. No bar to brush against; leaving takes a long press on the
/// control at the bottom, so a stray tap cannot leave it.
/// Mirrors android ui/audiobooks/PlayerScreen.kt (BigButtonBody).
struct BigButtonView: View {
    let now: NowPlaying
    let listening: ListeningModel

    @Environment(\.scenePhase) private var scenePhase
    @State private var press: BigButton.Press?
    /// When a short tap on the leave control last asked for the hint (nil: not shown).
    @State private var hintAt: Date?

    var body: some View {
        ZStack(alignment: .bottom) {
            target
            leaveControl.padding(.bottom, 24)
        }
        .toolbar(.hidden, for: .navigationBar)
        // Also stops the swipe in from the edge.
        .navigationBarBackButtonHidden()
        // The screen stays on while the mode shows, so the button is there without unlocking.
        .onAppear { UIApplication.shared.isIdleTimerDisabled = true }
        .onDisappear { UIApplication.shared.isIdleTimerDisabled = false }
        .onChange(of: scenePhase) { _, phase in UIApplication.shared.isIdleTimerDisabled = phase == .active }
    }

    // MARK: Play / pause

    private var target: some View {
        ViewThatFits(in: .vertical) {
            words(symbol: 120, details: true)
            words(symbol: 64, details: true)
            words(symbol: 64, details: false)
        }
        .padding(.horizontal, 24)
        .padding(.top, 16)
        .padding(.bottom, Self.leaveRoom)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .contentShape(Rectangle())
        .gesture(
            DragGesture(minimumDistance: 0)
                .onChanged { track($0) }
                .onEnded { value in
                    track(value)
                    if press?.isSwipe == false { toggle() }
                    press = nil
                }
        )
        .accessibilityHidden(true)
        .overlay {
            // VoiceOver's button ends above the leave control, so a finger exploring the screen finds both.
            Color.clear
                .allowsHitTesting(false)
                .accessibilityElement()
                .accessibilityLabel(BigButton.action(playing: now.playing))
                .accessibilityValue([BigButton.state(playing: now.playing, buffering: now.buffering), now.error]
                    .compactMap { $0 }.joined(separator: ". "))
                .accessibilityAddTraits(.isButton)
                .accessibilityAction { toggle() }
                .padding(.bottom, Self.leaveRoom)
        }
    }

    /// Kept free at the bottom for the leave control.
    private static let leaveRoom: CGFloat = 104

    private func track(_ value: DragGesture.Value) {
        // A touch the system called off never ends: the next one starts afresh.
        if press?.start != value.startLocation { press = BigButton.Press(start: value.startLocation) }
        press?.move(to: value.location)
    }

    private func toggle() {
        // Felt without looking: every toggle buzzes.
        UIImpactFeedbackGenerator(style: .heavy).impactOccurred()
        listening.togglePlay()
    }

    private func words(symbol: CGFloat, details: Bool) -> some View {
        let chapter = now.timeline.chapterProgress(now.positionMs)
        return VStack(spacing: 12) {
            if now.buffering {
                ProgressView()
                    .controlSize(.large)
                    .scaleEffect(symbol / 48)
                    .frame(width: symbol, height: symbol)
            } else {
                Image(systemName: now.playing ? "pause.fill" : "play.fill")
                    .font(.system(size: symbol))
                    .foregroundStyle(Color.brandAccent)
                    .frame(height: symbol)
            }
            Text(BigButton.state(playing: now.playing, buffering: now.buffering)).font(.ui(.largeTitle, .semibold))
            Text(BigButton.hint(playing: now.playing)).font(.ui(.headline)).foregroundStyle(.secondary)
            if details {
                Text(now.detail.summary.title).font(.literata(.title2, .semibold)).lineLimit(2).padding(.top, 12)
                if let current = now.timeline.chapterAt(now.positionMs) {
                    Text(current.label).font(.ui(.headline)).lineLimit(2)
                }
                Text(BigButton.clock(elapsedMs: chapter.elapsed, lengthMs: chapter.length))
                    .font(.uiMono(.body))
                    .foregroundStyle(.secondary)
            }
            if let error = now.error {
                Text(error).font(.ui(.subheadline)).foregroundStyle(.red)
            }
        }
        .multilineTextAlignment(.center)
    }

    // MARK: Leaving

    /// Looks like a button, but only a long press leaves: a tap only shows the hint (and does not reach the tap target).
    private var leaveControl: some View {
        let label = BigButton.leaveLabel(hinting: hintAt != nil)
        return Text(label)
            .font(.ui(.subheadline, .semibold))
            .foregroundStyle(Color.brandAccent)
            .padding(.horizontal, 24)
            .padding(.vertical, 14)
            .overlay { Capsule().strokeBorder(Color.secondary.opacity(0.5)) }
            .contentShape(Capsule())
            .onTapGesture {
                // A light tick, unlike the toggle's buzz: something answered, nothing changed.
                UISelectionFeedbackGenerator().selectionChanged()
                hintAt = .now
                AccessibilityNotification.Announcement(BigButton.keepHolding).post()
            }
            .onLongPressGesture(minimumDuration: 0.5, maximumDistance: BigButton.pressDrift) {
                UIImpactFeedbackGenerator(style: .heavy).impactOccurred()
                leave()
            }
            .task(id: hintAt) {
                guard hintAt != nil else { return }
                try? await Task.sleep(for: .seconds(BigButton.hintSeconds))
                if !Task.isCancelled { hintAt = nil }
            }
            .accessibilityAddTraits(.isButton)
            .accessibilityAction(named: BigButton.leaveAction) { leave() }
    }

    private func leave() { listening.prefs.bigButton = false }
}
