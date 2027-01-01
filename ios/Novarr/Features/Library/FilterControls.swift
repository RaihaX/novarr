import SwiftUI

// The Filters control, its chips and its sheet: the Library's and the Listen tab's.

/// "Filters", or "Filters · 2" with choices in effect: opens the sheet.
struct FiltersButton: View {
    let count: Int
    let action: () -> Void

    var body: some View {
        Button(action: action) {
            Chip(selected: count > 0) {
                Image(systemName: "line.3.horizontal.decrease")
                Text(LibraryFilter.filtersLabel(activeCount: count))
            }
            .fixedSize()
        }
        .buttonStyle(.plain)
        .accessibilityLabel(count > 0 ? "Filters, \(count) on" : "Filters")
    }
}

/// The choices in effect as one row of chips; a tap removes one.
struct ActiveFilterChips<Choice: Identifiable>: View {
    let choices: [Choice]
    let title: (Choice) -> String
    let clear: (Choice) -> Void

    var body: some View {
        ScrollView(.horizontal, showsIndicators: false) {
            HStack(spacing: 8) {
                ForEach(choices) { choice in
                    Button { clear(choice) } label: {
                        Chip(selected: true) {
                            Text(title(choice))
                            Image(systemName: "xmark").font(.caption2.weight(.semibold))
                        }
                    }
                    .buttonStyle(.plain)
                    .accessibilityLabel("Remove filter: \(title(choice))")
                }
            }
            .padding(.vertical, 2)
        }
        .scrollClipDisabled()
    }
}

/// The sheet around the filters' sections, with "Clear all" and "Done".
struct FiltersSheet<Sections: View>: View {
    @Environment(\.dismiss) private var dismiss
    /// How many choices are in effect.
    let count: Int
    let clearAll: () -> Void
    @ViewBuilder let sections: Sections

    var body: some View {
        NavigationStack {
            Form { sections }
                .navigationTitle("Filters")
                .navigationBarTitleDisplayMode(.inline)
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Clear all", action: clearAll).disabled(count == 0)
                    }
                    ToolbarItem(placement: .confirmationAction) {
                        Button("Done") { dismiss() }
                    }
                }
        }
        .presentationDetents([.medium, .large])
    }
}

/// An option with how many it leaves (nil: not known yet).
struct FilterCountRow: View {
    let title: String
    let count: Int?

    var body: some View {
        HStack {
            Text(title)
            Spacer()
            if let count { Text("\(count)").foregroundStyle(.secondary).monospacedDigit() }
        }
    }
}

/// A filter with one choice out of a few, all in view.
struct FilterSection<Option: Hashable & Identifiable>: View {
    let title: String
    let options: [Option]
    @Binding var selection: Option
    let label: (Option) -> String
    let count: (Option) -> Int?

    var body: some View {
        Section(title) {
            Picker(title, selection: $selection) {
                ForEach(options) { option in
                    FilterCountRow(title: label(option), count: count(option)).tag(option)
                }
            }
            .pickerStyle(.inline)
            .labelsHidden()
        }
    }
}

/// The Genre filter: any number of them, as a series must have all that are
/// chosen. The longest list, so the sheet shows it last.
struct FilterGenresSection: View {
    let genres: [String]
    let chosen: [String]
    /// How many are left with that genre chosen too.
    let count: (String) -> Int
    let toggle: (String) -> Void

    var body: some View {
        Section {
            ForEach(genres, id: \.self) { genre in
                FilterCheckRow(title: genre, count: count(genre), on: chosen.contains(genre)) { toggle(genre) }
            }
        } header: {
            Text("Genre")
        } footer: {
            Text("Choose more than one to see only what has them all.")
        }
    }
}

/// A filter with one choice among names there can be hundreds of (publishers,
/// narrators): a row with the choice that opens the list, instead of a row for each.
struct FilterNamesRow: View {
    let title: String
    let names: [String]
    /// Nil: "All".
    let chosen: String?
    let count: (String) -> Int
    let choose: (String?) -> Void

    var body: some View {
        Section {
            NavigationLink {
                FilterNamesPage(title: title, names: names, chosen: chosen, count: count, choose: choose)
            } label: {
                LabeledContent(title) { Text(chosen ?? "All").lineLimit(1) }
            }
        }
    }
}

private struct FilterNamesPage: View {
    @Environment(\.dismiss) private var dismiss
    let title: String
    let names: [String]
    let chosen: String?
    let count: (String) -> Int
    let choose: (String?) -> Void
    @State private var search = ""

    /// A list this long gets a search field.
    private static let searchFrom = 20

    var body: some View {
        let list = List {
            let query = search.trimmingCharacters(in: .whitespacesAndNewlines)
            if query.isEmpty { row(nil) }
            ForEach(names.filter { query.isEmpty || LibraryFilter.matches($0, query) }, id: \.self) { row($0) }
        }
        .navigationTitle(title)
        .navigationBarTitleDisplayMode(.inline)
        if names.count >= Self.searchFrom {
            list.searchable(text: $search, placement: .navigationBarDrawer(displayMode: .always), prompt: "Find")
        } else {
            list
        }
    }

    private func row(_ name: String?) -> some View {
        FilterCheckRow(title: name ?? "All", count: name.map(count),
                       on: name.map(FilterOptions.key) == chosen.map(FilterOptions.key)) {
            choose(name)
            dismiss()
        }
    }
}

/// An option with its count, ticked while chosen.
private struct FilterCheckRow: View {
    let title: String
    let count: Int?
    let on: Bool
    let action: () -> Void

    var body: some View {
        Button(action: action) {
            HStack {
                FilterCountRow(title: title, count: count)
                if on {
                    Image(systemName: "checkmark")
                        .fontWeight(.semibold)
                        .foregroundStyle(Color.brandAccent)
                        .accessibilityHidden(true)
                }
            }
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityAddTraits(on ? .isSelected : [])
    }
}
