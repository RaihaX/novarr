import Foundation

/// A Novarr server that answered, at the address to save.
struct FoundServer: Sendable {
    static let exposedWarning = "This connection is not encrypted. Your password would be sent in the clear."

    let url: URL
    let meta: ServerMeta

    /// Ask the reader before connecting (`exposedWarning`).
    var isExposed: Bool { ServerURL.isExposed(url) }
}

/// Finds the server behind what the reader typed: asks each of
/// `ServerURL.candidates` until one says it is Novarr.
struct ServerFinder: Sendable {
    /// `https://` was tried because no scheme was typed, and its certificate isn't
    /// trusted. Going on without encryption is then the reader's choice.
    struct UntrustedCertificate: LocalizedError, Equatable {
        var errorDescription: String? {
            "That address uses https, but this device doesn't trust its certificate. Check the address and the server's certificate, or type the address with http:// to connect without encryption."
        }
    }

    var session: URLSession = .novarr

    /// Throws `APIError` or `UntrustedCertificate`. When no candidate works, an
    /// answer says more than silence (the first one's, if both answered);
    /// otherwise the last one's error counts.
    func find(_ typed: String) async throws -> FoundServer {
        let candidates = ServerURL.candidates(for: typed)
        var failure = APIError.invalidServerURL
        for (index, candidate) in candidates.enumerated() {
            let hasNext = index + 1 < candidates.count
            let connection = ConnectionWatcher()
            do {
                return try await ask(candidate, connection)
            } catch let error as URLError {
                if hasNext, !Self.neverConnected(error.code, encrypted: connection.wasEncrypted) {
                    if Self.untrusted.contains(error.code) { throw UntrustedCertificate() }
                    throw APIError.from(error)
                }
                if index == 0 || failure.isConnectivity { failure = APIError.from(error) }
            } catch {
                let answer = APIError.from(error)
                // Novarr itself answered, or nobody is waiting any more: no other scheme changes that.
                switch answer {
                case .apiTooOld, .cancelled: throw answer
                default: if index == 0 || failure.isConnectivity { failure = answer }
                }
            }
        }
        throw failure
    }

    /// Throws `URLError` when there was no answer, `APIError` for one that isn't Novarr's.
    private func ask(_ candidate: URL, _ connection: ConnectionWatcher) async throws -> FoundServer {
        let client = APIClient(baseURL: candidate, session: session)
        // Fresh: a stored answer or redirect doesn't show what the server speaks now.
        let (data, response) = try await session.data(for: client.metaRequest(fresh: true), delegate: connection)
        guard let http = response as? HTTPURLResponse else { throw APIError.unreachable("No HTTP response.") }
        let meta = try client.readMeta(http, data)
        return FoundServer(url: ServerURL.settled(candidate, answered: http.url), meta: meta)
    }

    /// The https request failed before there was an encrypted connection, for a reason plain
    /// http may not share. Not so when the certificate is wrong or the host doesn't exist.
    static func neverConnected(_ code: URLError.Code, encrypted: Bool) -> Bool {
        if encrypted || untrusted.contains(code) { return false }
        switch code {
        case .clientCertificateRequired, .clientCertificateRejected, .cannotFindHost, .dnsLookupFailed, .cancelled:
            return false
        default:
            return true
        }
    }

    private static let untrusted: Set<URLError.Code> = [
        .serverCertificateUntrusted, .serverCertificateHasBadDate, .serverCertificateHasUnknownRoot,
        .serverCertificateNotYetValid,
    ]
}

/// Whether a request got as far as an encrypted connection (its metrics arrive before its result).
private final class ConnectionWatcher: NSObject, URLSessionTaskDelegate, @unchecked Sendable {
    private let lock = NSLock()
    private var encrypted = false

    var wasEncrypted: Bool { lock.withLock { encrypted } }

    func urlSession(_ session: URLSession, task: URLSessionTask, didFinishCollecting metrics: URLSessionTaskMetrics) {
        let reached = metrics.transactionMetrics.contains { $0.negotiatedTLSProtocolVersion != nil }
        lock.withLock { encrypted = reached }
    }
}
