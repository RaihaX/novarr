import SwiftUI
import WidgetKit

@main
struct NovarrWidgets: WidgetBundle {
    var body: some Widget { ContinueWidget() }
}

/// "Continue": what is being read or listened to, from the snapshot the app
/// left (`ContinueSnapshotStore`). It never uses the network; the app reloads
/// it when something changed.
struct ContinueWidget: Widget {
    var body: some WidgetConfiguration {
        StaticConfiguration(kind: ContinueSnapshotStore.widgetKind, provider: ContinueProvider()) { entry in
            ContinueWidgetView(entry: entry)
        }
        .configurationDisplayName(ContinueText.widgetName)
        .description(ContinueText.widgetDescription)
        .supportedFamilies([.systemSmall, .systemMedium, .accessoryRectangular])
    }
}

struct ContinueEntry: TimelineEntry {
    var date = Date()
    var snapshot: ContinueSnapshot?
    var cover: UIImage?
}

struct ContinueProvider: TimelineProvider {
    private static let sample = ContinueSnapshot(kind: .reading, title: "Your book", subtitle: "Chapter 12", fraction: 0.4, owner: "")

    func placeholder(in context: Context) -> ContinueEntry { ContinueEntry(snapshot: Self.sample) }

    func getSnapshot(in context: Context, completion: @escaping (ContinueEntry) -> Void) {
        let entry = Self.current()
        // The gallery, before anything was read: what it looks like in use.
        completion(context.isPreview && entry.snapshot == nil ? ContinueEntry(snapshot: Self.sample) : entry)
    }

    func getTimeline(in context: Context, completion: @escaping (Timeline<ContinueEntry>) -> Void) {
        completion(Timeline(entries: [Self.current()], policy: .never))
    }

    private static func current() -> ContinueEntry {
        let store = ContinueSnapshotStore.shared
        guard let snapshot = store.read() else { return ContinueEntry() }
        return ContinueEntry(snapshot: snapshot, cover: store.coverData(snapshot).flatMap(UIImage.init(data:)))
    }
}

struct ContinueWidgetView: View {
    @Environment(\.widgetFamily) private var family
    let entry: ContinueEntry

    var body: some View {
        content
            // No link: a tap just opens the app.
            .widgetURL(entry.snapshot?.link?.url)
            .containerBackground(for: .widget) { Color.ground }
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(entry.snapshot?.spoken ?? ContinueText.spokenNothing)
    }

    @ViewBuilder
    private var content: some View {
        switch (family, entry.snapshot) {
        case (.accessoryRectangular, let snapshot):
            VStack(alignment: .leading, spacing: 1) {
                Label(snapshot?.title ?? "Novarr", systemImage: snapshot?.symbol ?? "book")
                    .font(.headline)
                    .widgetAccentable()
                Text(snapshot?.subtitle ?? ContinueText.nothing)
                    .font(.subheadline)
                    .foregroundStyle(.secondary)
            }
            .lineLimit(1)
            .frame(maxWidth: .infinity, alignment: .leading)
        case (_, nil):
            VStack(alignment: .leading, spacing: 4) {
                Mark().frame(width: 26)
                Spacer(minLength: 0)
                Text("Novarr").font(.headline)
                Text(ContinueText.nothing).font(.footnote).foregroundStyle(.secondary)
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
        case (.systemMedium, let snapshot?):
            HStack(spacing: 14) {
                Cover(image: entry.cover)
                VStack(alignment: .leading, spacing: 4) {
                    Label(snapshot.heading, systemImage: snapshot.symbol)
                        .font(.caption.weight(.semibold))
                        .foregroundStyle(Color.brand)
                        .widgetAccentable()
                        .lineLimit(1)
                    Spacer(minLength: 0)
                    Text(snapshot.title).font(.headline).lineLimit(2)
                    Text(snapshot.subtitle).font(.footnote).foregroundStyle(.secondary).lineLimit(2)
                    Spacer(minLength: 0)
                    ProgressBar(fraction: snapshot.fraction)
                }
                .frame(maxWidth: .infinity, alignment: .leading)
            }
        case (_, let snapshot?):
            VStack(alignment: .leading, spacing: 3) {
                Cover(image: entry.cover).frame(maxHeight: .infinity)
                Text(snapshot.heading)
                    .font(.caption2.weight(.semibold))
                    .foregroundStyle(Color.brand)
                    .widgetAccentable()
                    .lineLimit(1)
                    .minimumScaleFactor(0.8)
                Text(snapshot.title).font(.footnote.weight(.semibold)).lineLimit(2)
                Text(snapshot.subtitle).font(.caption2).foregroundStyle(.secondary).lineLimit(1).minimumScaleFactor(0.8)
                ProgressBar(fraction: snapshot.fraction).padding(.top, 2)
            }
        }
    }
}

private struct Cover: View {
    let image: UIImage?

    var body: some View {
        Color.clear
            .aspectRatio(2 / 3, contentMode: .fit)
            .overlay {
                if let image {
                    Image(uiImage: image).resizable().scaledToFill()
                } else {
                    ZStack {
                        Color.brand.opacity(0.18)
                        Mark().frame(width: 20)
                    }
                }
            }
            .clipShape(RoundedRectangle(cornerRadius: 6, style: .continuous))
            .accessibilityHidden(true)
    }
}

private struct ProgressBar: View {
    let fraction: Double

    var body: some View {
        GeometryReader { geo in
            ZStack(alignment: .leading) {
                Capsule().fill(Color.primary.opacity(0.12))
                Capsule().fill(Color.signal).frame(width: geo.size.width * min(max(fraction, 0), 1))
            }
        }
        .frame(height: 4)
        .accessibilityHidden(true)
    }
}

/// The four-bar brand mark (the app's `BrandMark`).
private struct Mark: View {
    var body: some View {
        GeometryReader { geo in
            let unit = geo.size.width / 22
            VStack(alignment: .leading, spacing: 2.5 * unit) {
                ForEach(Array([22.0, 22, 15, 8].enumerated()), id: \.offset) { index, length in
                    Rectangle().fill(index == 3 ? Color.signal : Color.brand)
                        .frame(width: length * unit, height: 4 * unit)
                }
            }
        }
        .aspectRatio(22 / 23.5, contentMode: .fit)
        .accessibilityHidden(true)
    }
}

private extension ContinueSnapshot {
    var symbol: String { kind == .listening ? "headphones" : "book" }
}

/// The app's brand colours (its asset catalogue stays with the app).
private extension Color {
    static let ground = pair(light: 0xFFFFFF, dark: 0x0F1216)
    static let brand = pair(light: 0x4A58E8, dark: 0x8EA2FF)
    static let signal = pair(light: 0xC98A00, dark: 0xF0B429)

    private static func pair(light: UInt32, dark: UInt32) -> Color {
        Color(uiColor: UIColor { traits in
            let hex = traits.userInterfaceStyle == .dark ? dark : light
            return UIColor(red: CGFloat(hex >> 16 & 0xFF) / 255, green: CGFloat(hex >> 8 & 0xFF) / 255,
                           blue: CGFloat(hex & 0xFF) / 255, alpha: 1)
        })
    }
}
