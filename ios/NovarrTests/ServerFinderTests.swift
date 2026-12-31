import Foundation
import Testing
@testable import Novarr

/// Connecting to what was typed: which scheme is tried, saved and warned about.
@Suite("Finding the server")
struct ServerFinderTests {
    private static let novarr = Data(#"{"app":"novarr","api_version":1}"#.utf8)
    private static let page = Data("<html>Welcome</html>".utf8)

    private struct Setup {
        let host: String
        let finder: ServerFinder
        /// The schemes asked, in order.
        let asked: Locked<[String]>
    }

    /// A public-looking host; `answer` gets the scheme of each request.
    private static func setup(_ answer: @escaping @Sendable (_ scheme: String, _ host: String) throws -> (Int, Data)) -> Setup {
        let asked = Locked<[String]>([])
        let (base, session) = StubURLProtocol.register { request, _ in
            let scheme = request.url?.scheme ?? ""
            asked.mutate { $0.append(scheme) }
            let (status, body) = try answer(scheme, request.url?.host() ?? "")
            return (status: status, body: body)
        }
        return Setup(host: base.host() ?? "", finder: ServerFinder(session: session), asked: asked)
    }

    @Test func httpsIsTriedFirstAndKept() async throws {
        let setup = Self.setup { _, _ in (200, Self.novarr) }
        let found = try await setup.finder.find(setup.host)
        #expect(found.url.absoluteString == "https://\(setup.host)")
        #expect(!found.isExposed)
        #expect(setup.asked.value == ["https"])
    }

    @Test(arguments: [URLError.Code.cannotConnectToHost, .timedOut, .secureConnectionFailed, .networkConnectionLost])
    func withoutHTTPSItFallsBackAndWarns(code: URLError.Code) async throws {
        let setup = Self.setup { scheme, _ in
            if scheme == "https" { throw URLError(code) }
            return (200, Self.novarr)
        }
        let found = try await setup.finder.find("\(setup.host):8000")
        #expect(found.url.absoluteString == "http://\(setup.host):8000")
        #expect(found.isExposed)
        #expect(setup.asked.value == ["https", "http"])
    }

    @Test func anotherSiteOnHTTPSStillTriesHTTP() async throws {
        let setup = Self.setup { scheme, _ in (200, scheme == "https" ? Self.page : Self.novarr) }
        let found = try await setup.finder.find(setup.host)
        #expect(found.url.absoluteString == "http://\(setup.host)")
        #expect(found.isExposed)
    }

    @Test(arguments: [URLError.Code.serverCertificateUntrusted, .serverCertificateHasBadDate,
                      .serverCertificateHasUnknownRoot, .serverCertificateNotYetValid])
    func aBadCertificateNeverFallsBack(code: URLError.Code) async {
        let setup = Self.setup { scheme, _ in
            if scheme == "https" { throw URLError(code) }
            return (200, Self.novarr)
        }
        await #expect(throws: ServerFinder.UntrustedCertificate()) { try await setup.finder.find(setup.host) }
        #expect(setup.asked.value == ["https"])
        // With https:// typed there is no other scheme to suggest.
        await #expect(throws: APIError.self) { try await setup.finder.find("https://\(setup.host)") }
    }

    @Test(arguments: [URLError.Code.cannotFindHost, .dnsLookupFailed])
    func anUnknownHostNameNeverFallsBack(code: URLError.Code) async {
        let setup = Self.setup { _, _ in throw URLError(code) }
        await #expect(throws: APIError.self) { try await setup.finder.find(setup.host) }
        #expect(setup.asked.value == ["https"])
    }

    @Test func aFailureOnceEncryptedNeverFallsBack() {
        for code in [URLError.Code.timedOut, .networkConnectionLost, .badServerResponse] {
            #expect(ServerFinder.neverConnected(code, encrypted: false))
            #expect(!ServerFinder.neverConnected(code, encrypted: true))
        }
    }

    @Test func aTypedSchemeIsTheOnlyOneTried() async throws {
        let plain = Self.setup { _, _ in (200, Self.novarr) }
        let found = try await plain.finder.find("http://\(plain.host)")
        #expect(found.url.absoluteString == "http://\(plain.host)")
        #expect(found.isExposed)
        #expect(plain.asked.value == ["http"])

        let secure = Self.setup { _, _ in throw URLError(.cannotConnectToHost) }
        await #expect(throws: APIError.self) { try await secure.finder.find("https://\(secure.host)") }
        #expect(secure.asked.value == ["https"])
    }

    @Test func httpRedirectedToHTTPSIsSavedAsHTTPS() async throws {
        let setup = Self.setup { scheme, host in
            if scheme == "http", let url = URL(string: "https://\(host)/api/v1/meta") {
                throw StubURLProtocol.Redirect(to: url)
            }
            return (200, Self.novarr)
        }
        let found = try await setup.finder.find("http://\(setup.host)")
        #expect(found.url.absoluteString == "https://\(setup.host)")
        #expect(!found.isExposed)
        #expect(setup.asked.value == ["http", "https"])
    }

    @Test func httpsRedirectedToHTTPIsSavedAsHTTPAndWarns() async throws {
        let setup = Self.setup { scheme, host in
            if scheme == "https", let url = URL(string: "http://\(host)/api/v1/meta") {
                throw StubURLProtocol.Redirect(to: url)
            }
            return (200, Self.novarr)
        }
        for typed in [setup.host, "https://\(setup.host)"] {
            let found = try await setup.finder.find(typed)
            #expect(found.url.absoluteString == "http://\(setup.host)")
            #expect(found.isExposed)
        }
    }

    // MARK: Neither works

    @Test func anAnswerSaysMoreThanSilence() async {
        let first = Self.setup { scheme, _ in
            if scheme == "http" { throw URLError(.timedOut) }
            return (200, Self.page)
        }
        await #expect(throws: APIError.notNovarr) { try await first.finder.find(first.host) }
        let second = Self.setup { scheme, _ in
            if scheme == "https" { throw URLError(.timedOut) }
            return (200, Self.page)
        }
        await #expect(throws: APIError.notNovarr) { try await second.finder.find(second.host) }
    }

    @Test func theFirstAnswerOrElseTheLastErrorCounts() async {
        let answers = Self.setup { scheme, _ in scheme == "https" ? (502, Data()) : (404, Data()) }
        await #expect(throws: APIError.http(status: 502, message: nil)) { try await answers.finder.find(answers.host) }
        #expect(answers.asked.value == ["https", "http"])
        let silent = Self.setup { scheme, _ in
            throw URLError(scheme == "https" ? .cannotConnectToHost : .timedOut)
        }
        await #expect(throws: APIError.timedOut) { try await silent.finder.find(silent.host) }
        #expect(silent.asked.value == ["https", "http"])
    }

    @Test func anOldNovarrIsReportedAtOnce() async {
        let setup = Self.setup { _, _ in (200, Data(#"{"app":"novarr","api_version":0}"#.utf8)) }
        await #expect(throws: APIError.apiTooOld(serverVersion: 0, required: 1)) { try await setup.finder.find(setup.host) }
        #expect(setup.asked.value == ["https"])
        // On http it wins over what https answered.
        let mixed = Self.setup { scheme, _ in
            (200, scheme == "https" ? Self.page : Data(#"{"app":"novarr","api_version":0}"#.utf8))
        }
        await #expect(throws: APIError.apiTooOld(serverVersion: 0, required: 1)) { try await mixed.finder.find(mixed.host) }
    }

    @Test func whatIsNotAnAddressIsNotAsked() async {
        await #expect(throws: APIError.invalidServerURL) { try await ServerFinder().find("not a url") }
    }
}
