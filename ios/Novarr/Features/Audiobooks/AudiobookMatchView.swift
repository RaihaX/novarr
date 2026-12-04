import SwiftUI

/// Owner only: "Match to a book" for an unmatched audiobook (the website's
/// match panel): search the library by title and author, "It’s this one",
/// "Ask for the ebook", or "Keep it on its own". Presented as a sheet by
/// `audiobookMatchSheet(for:onMatched:onClose:)`.
struct AudiobookMatchSheet: View {
    @Environment(AppModel.self) private var app
    @Environment(\.dismiss) private var dismiss
    @State private var model: AudiobookMatchModel
    /// Called with the confirmation once it is matched (or kept on its own), before the sheet closes.
    let onMatched: (String) -> Void
    #if DEBUG
    private let debugSample: Bool
    #endif

    private enum Field { case title, author }
    @FocusState private var focus: Field?

    init(audiobook: AudiobookSummary, debugSample: Bool = false, onMatched: @escaping (String) -> Void) {
        _model = State(initialValue: AudiobookMatchModel(audiobook: audiobook))
        self.onMatched = onMatched
        #if DEBUG
        self.debugSample = debugSample
        #endif
    }

    var body: some View {
        NavigationStack {
            content
                .navigationTitle(AudiobookMatching.screenTitle)
                .navigationBarTitleDisplayMode(.inline)
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Cancel") { dismiss() }
                    }
                }
        }
        .presentationDetents([.large])
        .task {
            model.client = app.client
            model.report = { [app] error in
                if let error { app.noteFailure(error) } else { app.noteSuccess() }
            }
            #if DEBUG
            if debugSample {
                model.showDebugSample()
                return
            }
            #endif
            await model.start()
        }
        .onChange(of: model.outcome) { _, outcome in
            guard outcome != nil, let message = model.outcomeMessage else { return }
            onMatched(message)
            dismiss()
        }
    }

    @ViewBuilder
    private var content: some View {
        switch model.phase {
        case .loading:
            ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
        case .unsupported:
            ContentUnavailableView {
                Label("Update the server", systemImage: "arrow.up.circle")
            } description: {
                Text(AudiobookMatching.unsupported)
            }
        case .failed(let title, let message):
            LoadFailedView(title: title, message: message) { await model.retry() }
        case .loaded:
            form
        }
    }

    private var form: some View {
        @Bindable var model = model
        let online = app.isReachable
        return List {
            Section {
                VStack(alignment: .leading, spacing: 4) {
                    Text(model.audiobook.title)
                        .font(.literata(.headline, .semibold))
                        .accessibilityAddTraits(.isHeader)
                    Text(AudiobookMatching.audiobookLine(model.audiobook))
                        .font(.ui(.subheadline))
                        .foregroundStyle(.secondary)
                }
                .accessibilityElement(children: .combine)
            }

            Section {
                LabeledField(label: "Title", prompt: "Title or series", text: $model.title)
                    .focused($focus, equals: .title)
                    .submitLabel(.search)
                    .onSubmit { search() }
                LabeledField(label: "Author", prompt: "Author", text: $model.author)
                    .focused($focus, equals: .author)
                    .submitLabel(.search)
                    .onSubmit { search() }
                HStack(spacing: 10) {
                    Button("Search") { search() }
                        .buttonStyle(.bordered)
                        .disabled(!model.canSearch || model.searching || !online)
                    if model.searching { ProgressView() }
                }
            }

            if !online {
                Section {
                    OfflinePill(text: "Offline · connect to match").frame(maxWidth: .infinity)
                }
            }
            if let error = model.actionError {
                Section {
                    Text(error).font(.ui(.footnote)).foregroundStyle(.red)
                }
            }

            if let matches = model.matches {
                results(matches, online: online)
                askSection(matches, online: online)
            }

            Section {
                HStack(spacing: 10) {
                    Button(AudiobookMatching.keepOnItsOwn) { Task { await model.keepOnItsOwn() } }
                        .buttonStyle(.borderless)
                        .disabled(model.busy || !online)
                    if model.busyId == AudiobookMatchModel.keepId { ProgressView() }
                }
            } footer: {
                Text(AudiobookMatching.keepFootnote)
            }
        }
        .listStyle(.insetGrouped)
        .scrollDismissesKeyboard(.interactively)
    }

    private func search() {
        guard model.canSearch, !model.searching else { return }
        focus = nil
        Task { await model.search() }
    }

    @ViewBuilder
    private func results(_ matches: BookMatches, online: Bool) -> some View {
        let closest = AudiobookMatching.isClosest(matches)
        if matches.books.isEmpty {
            Section {
                ContentUnavailableView(AudiobookMatching.noMatches, systemImage: "books.vertical")
            }
        } else {
            Section {
                ForEach(matches.books) { book in
                    BookMatchRow(book: book, prominent: !closest, busy: model.busyId == book.id,
                                 disabled: model.busy || !online) {
                        Task { await model.match(book) }
                    }
                }
            } header: {
                if closest { Text(AudiobookMatching.closestHeader) }
            }
        }
    }

    private func askSection(_ matches: BookMatches, online: Bool) -> some View {
        Section {
            if let asked = matches.askedEbook {
                Text(AudiobookMatching.askedLine(asked))
                    .font(.ui(.subheadline))
            } else {
                HStack(spacing: 10) {
                    Group {
                        if AudiobookMatching.askProminent(matches) {
                            Button(AudiobookMatching.askEbook) { Task { await model.askEbook() } }
                                .buttonStyle(.borderedProminent)
                        } else {
                            Button(AudiobookMatching.askEbook) { Task { await model.askEbook() } }
                                .buttonStyle(.bordered)
                        }
                    }
                    .disabled(model.busy || !online || model.title.trimmingCharacters(in: .whitespaces).isEmpty)
                    if model.asking { ProgressView() }
                }
            }
            if let message = model.askMessage {
                Text(message)
                    .font(.ui(.footnote))
                    .foregroundStyle(model.askFailed ? Color.red : .secondary)
            }
        } footer: {
            if matches.askedEbook == nil { Text(AudiobookMatching.askFootnote) }
        }
    }
}

/// A field with its label above it, visible (not only a placeholder).
private struct LabeledField: View {
    let label: String
    let prompt: String
    @Binding var text: String

    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            Text(label)
                .font(.ui(.subheadline, .semibold))
                .accessibilityHidden(true)
            TextField(label, text: $text, prompt: Text(prompt))
                .textFieldStyle(.roundedBorder)
                .autocorrectionDisabled()
                .accessibilityLabel(label)
        }
        .padding(.vertical, 2)
    }
}

/// One book of the results: cover, title, author, series, "Has an audiobook",
/// and "It’s this one". VoiceOver reads it as one element whose action is the button.
private struct BookMatchRow: View {
    let book: BookMatch
    let prominent: Bool
    let busy: Bool
    let disabled: Bool
    let choose: () -> Void

    var body: some View {
        HStack(alignment: .top, spacing: 12) {
            CoverView(url: book.coverUrl, title: book.title, cornerRadius: 4, targetWidth: 48)
                .frame(width: 48)
            VStack(alignment: .leading, spacing: 3) {
                Text(book.title).font(.ui(.body, .semibold))
                Text(book.author ?? "Unknown author").font(.ui(.subheadline)).foregroundStyle(.secondary)
                if let series = book.seriesLabel {
                    Text(series).font(.ui(.footnote)).foregroundStyle(.secondary)
                }
                if book.hasAudiobook {
                    TextBadge(text: AudiobookMatching.hasAudiobook)
                }
                Group {
                    if busy {
                        ProgressView()
                    } else if prominent {
                        Button(AudiobookMatching.itsThisOne, action: choose).buttonStyle(.borderedProminent)
                    } else {
                        Button(AudiobookMatching.itsThisOne, action: choose).buttonStyle(.bordered)
                    }
                }
                .disabled(disabled)
                .padding(.top, 4)
            }
            Spacer(minLength: 0)
        }
        .padding(.vertical, 4)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(AudiobookMatching.rowAccessibilityLabel(book))
        .accessibilityAddTraits(.isButton)
        .accessibilityHint(AudiobookMatching.itsThisOne)
        .accessibilityAction { if !disabled { choose() } }
        .accessibilityAction(named: AudiobookMatching.itsThisOne) { if !disabled { choose() } }
    }
}

/// Owner only, on an unmatched audiobook's player: "Not matched to a book" and
/// Match to a book, or, while its ebook is asked for, that line with a quieter button.
struct AudiobookMatchPrompt: View {
    let ebookAsked: Bool
    let open: () -> Void

    var body: some View {
        VStack(spacing: 6) {
            Text(ebookAsked ? AudiobookMatching.ebookAskedLine : AudiobookMatching.notMatchedLine)
                .font(.ui(.footnote))
                .foregroundStyle(.secondary)
                .multilineTextAlignment(.center)
            if ebookAsked {
                Button(AudiobookMatching.screenTitle, action: open)
                    .font(.ui(.footnote, .semibold))
                    .buttonStyle(.borderless)
            } else {
                Button(AudiobookMatching.screenTitle, action: open)
                    .font(.ui(.subheadline, .semibold))
                    .buttonStyle(.bordered)
            }
        }
        .frame(maxWidth: 560)
    }
}
