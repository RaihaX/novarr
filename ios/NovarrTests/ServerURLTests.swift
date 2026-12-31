import Foundation
import Testing
@testable import Novarr

@Suite("Server URL normalisation")
struct ServerURLTests {
    @Test(arguments: [
        ("192.168.1.10", "http://192.168.1.10"),
        ("  192.168.1.10:8080/  ", "http://192.168.1.10:8080"),
        ("http://nas.local:8080///", "http://nas.local:8080"),
        ("HTTPS://novarr.example.ts.net", "https://novarr.example.ts.net"),
        ("https://example.com/novarr/", "https://example.com/novarr"),
        ("http://nas.local/api/v1/", "http://nas.local"),
        ("http://nas.local/api", "http://nas.local"),
        ("nas.local/?x=1#frag", "http://nas.local"),
    ])
    func normalises(input: String, expected: String) {
        #expect(ServerURL.normalize(input)?.absoluteString == expected)
    }

    @Test(arguments: ["", "   ", "ftp://nas.local", "http://", "not a url", "http:///path"])
    func rejects(input: String) {
        #expect(ServerURL.normalize(input) == nil)
    }

    @Test(arguments: [
        // No scheme, away from home: encrypted first.
        ("novarr.example.com", ["https://novarr.example.com", "http://novarr.example.com"]),
        ("novarr.example.com:8000", ["https://novarr.example.com:8000", "http://novarr.example.com:8000"]),
        ("novarr.example.com/api/v1/", ["https://novarr.example.com", "http://novarr.example.com"]),
        (" example.com/novarr/ ", ["https://example.com/novarr", "http://example.com/novarr"]),
        ("novarr.tail1234.ts.net", ["https://novarr.tail1234.ts.net", "http://novarr.tail1234.ts.net"]),
        ("203.0.113.9:8080", ["https://203.0.113.9:8080", "http://203.0.113.9:8080"]),
        ("[2001:db8::1]:8080", ["https://[2001:db8::1]:8080", "http://[2001:db8::1]:8080"]),
        // No scheme, at home.
        ("192.168.1.10:8080/api/v1", ["http://192.168.1.10:8080"]),
        ("100.101.102.103", ["http://100.101.102.103"]),
        ("novarr:8000", ["http://novarr:8000"]),
        ("localhost", ["http://localhost"]),
        ("NAS.local", ["http://NAS.local"]),
        ("[::1]:8080", ["http://[::1]:8080"]),
        ("[fd12:3456::1]", ["http://[fd12:3456::1]"]),
        // A typed scheme is kept.
        ("http://novarr.example.com", ["http://novarr.example.com"]),
        ("https://novarr.example.com:8443", ["https://novarr.example.com:8443"]),
        ("https://192.168.1.10", ["https://192.168.1.10"]),
        ("ftp://novarr.example.com", []),
        ("", []),
    ])
    func candidates(input: String, expected: [String]) {
        #expect(ServerURL.candidates(for: input).map(\.absoluteString) == expected)
        #expect(ServerURL.normalize(input)?.absoluteString == expected.first)
    }

    @Test(arguments: [
        "10.0.0.1", "10.255.255.255", "172.16.0.1", "172.31.255.255", "192.168.0.1", "169.254.1.1",
        "100.64.0.1", "100.127.255.255", "127.0.0.1", "127.9.9.9",
        "::1", "[::1]", "fe80::1", "fe80::1%en0", "febf::1", "fc00::1", "fdff::1", "::ffff:192.168.0.10",
        "novarr", "localhost", "LOCALHOST", "nas.local", "nas.local.", "nas.lan", "nas.home.arpa", "nas.internal",
    ])
    func atHome(host: String) {
        #expect(ServerURL.isLocal(host: host))
    }

    @Test(arguments: [
        "11.0.0.1", "172.15.0.1", "172.32.0.1", "192.169.0.1", "169.253.1.1", "100.63.0.1", "100.128.0.1", "8.8.8.8",
        "010.0.0.1", "10.0.0.256", "10.1", "10.0.0.1.example.com",
        "2001:db8::1", "fec0::1", "::2", "::ffff:8.8.8.8", "[bad:]",
        "novarr.example.com", "novarr.tail1234.ts.net", "notlocal.com", "mylocal.example", "local.example.com", "",
    ])
    func awayFromHome(host: String) {
        #expect(!ServerURL.isLocal(host: host))
    }

    @Test(arguments: [
        ("http://a.example.com", "https://a.example.com/api/v1/meta", "https://a.example.com"),
        ("http://a.example.com:8080/novarr", "https://A.example.com/novarr/api/v1/meta", "https://a.example.com/novarr"),
        ("http://a.example.com", "http://a.example.com:8080/api/v1/meta", "http://a.example.com:8080"),
        ("https://a.example.com", "http://a.example.com/api/v1/meta", "http://a.example.com"),
        ("http://a.example.com:8080", "http://a.example.com:8080/api/v1/meta", "http://a.example.com:8080"),
        ("http://a.example.com", "https://b.example.com/api/v1/meta", "http://a.example.com"),
    ])
    func savesWhatAnswered(candidate: String, answered: String, expected: String) throws {
        let url = try #require(URL(string: candidate))
        #expect(ServerURL.settled(url, answered: URL(string: answered)).absoluteString == expected)
        #expect(ServerURL.settled(url, answered: nil) == url)
    }

    @Test(arguments: [
        ("http://novarr.example.com", true), ("http://8.8.8.8:8080", true), ("http://[2001:db8::1]", true),
        ("https://novarr.example.com", false), ("http://192.168.1.10", false), ("http://novarr:8000", false),
        ("http://[::1]:8080", false), ("http://novarr.tail1234.ts.net", false), ("http://NOVARR.tail1234.TS.net.:8000", false),
        ("http://notts.net", true), ("http://a.ts.net.example.com", true),
    ])
    func warnsOnlyForPlainHTTPAwayFromHome(address: String, exposed: Bool) throws {
        #expect(ServerURL.isExposed(try #require(URL(string: address))) == exposed)
    }

    @Test func apiPathsHangOffTheBase() throws {
        let base = try #require(ServerURL.normalize("https://example.com/novarr"))
        let client = APIClient(baseURL: base)
        #expect(client.url(for: "meta").absoluteString == "https://example.com/novarr/api/v1/meta")
    }

    @Test func storageKeysDifferPerServer() throws {
        let a = try #require(ServerURL.normalize("192.168.1.10:8080"))
        let b = try #require(ServerURL.normalize("192.168.1.11:8080"))
        #expect(ServerURL.storageKey(for: a) != ServerURL.storageKey(for: b))
        #expect(!ServerURL.storageKey(for: a).contains("/"))
    }
}

@Suite("Server verification")
struct MetaTests {
    @Test func acceptsNovarr() async throws {
        let client = StubURLProtocol.client { request, _ in
            #expect(request.url?.path == "/api/v1/meta")
            return (200, Data(#"{"app":"novarr","api_version":1,"server_version":"abc123"}"#.utf8))
        }
        let meta = try await client.meta()
        #expect(meta.serverVersion == "abc123")
    }

    @Test func rejectsOtherApps() async {
        let client = StubURLProtocol.client { _, _ in (200, Data(#"{"app":"sonarr","api_version":3}"#.utf8)) }
        await #expect(throws: APIError.notNovarr) { try await client.meta() }
    }

    @Test func rejectsHTMLPages() async {
        let client = StubURLProtocol.client { _, _ in (200, Data("<html>router login</html>".utf8)) }
        await #expect(throws: APIError.notNovarr) { try await client.meta() }
    }

    @Test func rejectsMissingRoute() async {
        let client = StubURLProtocol.client { _, _ in (404, Data(#"{"message":"Not Found"}"#.utf8)) }
        await #expect(throws: APIError.notNovarr) { try await client.meta() }
    }

    @Test func rejectsOldAPI() async {
        let client = StubURLProtocol.client { _, _ in (200, Data(#"{"app":"novarr","api_version":0}"#.utf8)) }
        await #expect(throws: APIError.apiTooOld(serverVersion: 0, required: 1)) { try await client.meta() }
    }

    @Test func reportsUnreachable() async {
        let client = StubURLProtocol.client { _, _ in throw URLError(.cannotConnectToHost) }
        do {
            _ = try await client.meta()
            Issue.record("Expected a failure")
        } catch let error as APIError {
            #expect(error.isConnectivity)
        } catch {
            Issue.record("Unexpected error \(error)")
        }
    }
}
