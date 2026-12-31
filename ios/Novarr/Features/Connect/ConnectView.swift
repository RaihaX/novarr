import SwiftUI

/// Enter and verify the server address. Shown on first launch and from Settings.
struct ConnectView: View {
    var isInitialSetup: Bool

    @Environment(AppModel.self) private var app
    @Environment(\.dismiss) private var dismiss
    @State private var address = ""
    @State private var isChecking = false
    @State private var errorMessage: String?
    /// Found, but only without encryption: saved once the reader says so.
    @State private var exposed: FoundServer?
    @FocusState private var fieldFocused: Bool

    private static let addressRow = "address"

    var body: some View {
        NavigationStack {
            Form {
                if isInitialSetup {
                    Section {
                        VStack(spacing: 14) {
                            BrandMark().frame(width: 44)
                            Text("Novarr")
                                .font(.literata(.largeTitle, .semibold))
                            Text("Connect to the Novarr server you run at home to read your library here.")
                                .font(.ui(.callout))
                                .foregroundStyle(.secondary)
                                .multilineTextAlignment(.center)
                        }
                        .frame(maxWidth: .infinity)
                        .padding(.vertical, 12)
                    }
                    .listRowBackground(Color.clear)
                }

                Section {
                    // Verbatim so the example isn't auto-linked as Markdown.
                    TextField("Server address", text: $address,
                              prompt: Text(verbatim: "http://192.168.0.10:8080"))
                        .keyboardType(.URL)
                        .textContentType(.URL)
                        .textInputAutocapitalization(.never)
                        .autocorrectionDisabled()
                        .submitLabel(.go)
                        .focused($fieldFocused)
                        .onSubmit { Task { await verify() } }
                        .disabled(isChecking)
                        .id(Self.addressRow)
                } header: {
                    Text("Server address")
                } footer: {
                    Text("Your server's address at home, on Tailscale or on the internet. You can leave out “http://” or “https://”: away from home, the app tries the encrypted “https://” first.")
                }

                if let errorMessage {
                    Section {
                        Label(errorMessage, systemImage: "exclamationmark.triangle.fill")
                            .foregroundStyle(.red)
                            .font(.ui(.callout))
                    }
                }
            }
            // Pinned under the form, so it rides above the keyboard (which opens at once on first launch).
            .safeAreaInset(edge: .bottom, spacing: 0) {
                Button {
                    Task { await verify() }
                } label: {
                    HStack(spacing: 6) {
                        if isChecking {
                            ProgressView()
                            Text("Checking…")
                        } else {
                            Text("Connect").bold()
                        }
                    }
                    .frame(maxWidth: .infinity, minHeight: 36)
                }
                .buttonStyle(.borderedProminent)
                .disabled(isChecking || address.trimmingCharacters(in: .whitespaces).isEmpty)
                .padding(.horizontal, 20)
                .padding(.vertical, 12)
                .background(.bar)
            }
            // The system keeps the field clear of the keyboard only, not of the button on it.
            .modifier(KeepsClearOfKeyboard(row: Self.addressRow, active: fieldFocused))
            .navigationTitle(isInitialSetup ? "" : "Server")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                if !isInitialSetup {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Cancel") { dismiss() }
                    }
                }
            }
            .alert("Connect without encryption?",
                   isPresented: Binding(get: { exposed != nil }, set: { if !$0 { exposed = nil } }),
                   presenting: exposed) { server in
                Button("Connect anyway") { connect(to: server) }
                Button("Go back", role: .cancel) { exposed = nil }
            } message: { _ in
                Text(FoundServer.exposedWarning)
            }
            .onAppear {
                if address.isEmpty, let current = app.serverURL { address = current.absoluteString }
                if isInitialSetup { fieldFocused = true }
            }
        }
    }

    private func verify() async {
        guard !isChecking else { return }
        errorMessage = nil
        isChecking = true
        defer { isChecking = false }
        do {
            let server = try await ServerFinder().find(address)
            if server.isExposed {
                exposed = server
            } else {
                connect(to: server)
            }
        } catch {
            errorMessage = error.localizedDescription
        }
    }

    private func connect(to server: FoundServer) {
        app.connect(to: server.url, meta: server.meta)
        if !isInitialSetup { dismiss() }
    }
}

/// Scrolls a form to `row` once the keyboard is up, when it isn't in view above
/// it and what is pinned under the form (a short screen: a foldable iPhone closed).
private struct KeepsClearOfKeyboard: ViewModifier {
    let row: String
    let active: Bool

    func body(content: Content) -> some View {
        ScrollViewReader { form in
            content.onReceive(NotificationCenter.default.publisher(for: UIResponder.keyboardDidShowNotification)) { _ in
                guard active else { return }
                withAnimation { form.scrollTo(row) }
            }
        }
    }
}
