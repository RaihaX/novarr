import Foundation

enum ServerURL {
    /// Turns what the user typed into a base URL: trims whitespace, adds the
    /// likeliest scheme when there is none (the first of `candidates`), drops
    /// trailing slashes and a pasted `/api` or `/api/v1` suffix. Returns nil if
    /// no usable http(s) host remains.
    static func normalize(_ raw: String) -> URL? { candidates(for: raw).first }

    /// The base URLs to try for what the user typed, in order. A typed scheme is
    /// used as it is. Without one, an address at home (`isLocal`) gets `http://`,
    /// and any other is tried on `https://` first, then `http://`.
    static func candidates(for raw: String) -> [URL] {
        let text = raw.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty, !text.contains(" ") else { return [] }
        if text.range(of: "://") != nil { return [base(text)].compactMap { $0 } }

        guard let plain = base("http://" + text) else { return [] }
        if isLocal(plain) { return [plain] }
        return [base("https://" + text), plain].compactMap { $0 }
    }

    private static func base(_ text: String) -> URL? {
        guard var components = URLComponents(string: text),
              let scheme = components.scheme?.lowercased(), scheme == "http" || scheme == "https",
              let host = components.host, !host.isEmpty
        else { return nil }

        components.scheme = scheme
        components.query = nil
        components.fragment = nil

        var path = components.path
        while path.hasSuffix("/") { path.removeLast() }
        for suffix in ["/api/v1", "/api"] where path.lowercased().hasSuffix(suffix) {
            path.removeLast(suffix.count)
            break
        }
        while path.hasSuffix("/") { path.removeLast() }
        components.path = path

        return components.url
    }

    /// The address to save when `candidate` was asked and `answered` is where the
    /// answer came from, after any redirects: the scheme and port that answered.
    /// A redirect to another host changes nothing.
    static func settled(_ candidate: URL, answered: URL?) -> URL {
        guard let answered, let scheme = answered.scheme?.lowercased(), scheme == "http" || scheme == "https",
              let host = candidate.host()?.lowercased(), answered.host()?.lowercased() == host,
              var components = URLComponents(url: candidate, resolvingAgainstBaseURL: false)
        else { return candidate }
        if components.scheme == scheme, components.port == answered.port { return candidate }
        components.scheme = scheme
        components.port = answered.port
        return components.url ?? candidate
    }

    /// Plain http to a server that isn't at home: a password sent there can be read
    /// on the way. Not so for a Tailscale name: Tailscale encrypts that itself.
    static func isExposed(_ url: URL) -> Bool {
        guard url.scheme?.lowercased() == "http", !isLocal(url) else { return false }
        let host = url.host()?.lowercased() ?? ""
        return !host.hasSuffix(".ts.net") && !host.hasSuffix(".ts.net.")
    }

    private static func isLocal(_ url: URL) -> Bool {
        guard let host = URLComponents(url: url, resolvingAgainstBaseURL: false)?.host else { return false }
        return isLocal(host: host)
    }

    /// A host on the reader's own network (or Tailscale): a private, link-local or
    /// loopback IP address, a name without dots, or a name only a home network has.
    static func isLocal(host raw: String) -> Bool {
        var host = raw.lowercased()
        if host.hasPrefix("["), host.hasSuffix("]") { host = String(host.dropFirst().dropLast()) }
        if host.contains(":") { return isLocalIPv6(host) }
        if host.hasSuffix(".") { host.removeLast() }
        guard !host.isEmpty else { return false }
        if let address = ipv4(host) { return isLocalIPv4(address) }
        if !host.contains(".") { return true }
        return [".local", ".lan", ".home.arpa", ".internal"].contains { host.hasSuffix($0) }
    }

    /// Four plain decimal numbers. Anything looser ("010.0.0.1", "10.1") isn't taken for an address.
    private static func ipv4(_ host: String) -> [UInt8]? {
        let parts = host.split(separator: ".", omittingEmptySubsequences: false)
        guard parts.count == 4 else { return nil }
        var bytes: [UInt8] = []
        for part in parts {
            guard let byte = UInt8(part), String(byte) == part else { return nil }
            bytes.append(byte)
        }
        return bytes
    }

    private static func isLocalIPv4(_ address: [UInt8]) -> Bool {
        switch (address[0], address[1]) {
        case (10, _), (127, _), (172, 16...31), (192, 168), (169, 254), (100, 64...127): true
        default: false
        }
    }

    /// Loopback (::1), link-local (fe80::/10), unique-local (fc00::/7), and an
    /// IPv4 address written as IPv6 (::ffff:192.168.0.10) by the IPv4 rules.
    private static func isLocalIPv6(_ host: String) -> Bool {
        let literal = host.prefix { $0 != "%" } // fe80::1%en0: the part after % is the interface
        var address = in6_addr()
        guard inet_pton(AF_INET6, String(literal), &address) == 1 else { return false }
        let bytes = withUnsafeBytes(of: &address) { [UInt8]($0) }
        if bytes[0] & 0xfe == 0xfc { return true }
        if bytes[0] == 0xfe, bytes[1] & 0xc0 == 0x80 { return true }
        guard bytes[0..<10].allSatisfy({ $0 == 0 }) else { return false }
        if bytes[10] == 0xff, bytes[11] == 0xff { return isLocalIPv4([UInt8](bytes[12...])) }
        return bytes[10..<15].allSatisfy { $0 == 0 } && bytes[15] == 1
    }

    /// A filesystem-safe key per server so cached data from one server never
    /// shows up after switching to another.
    static func storageKey(for url: URL) -> String {
        let raw = url.absoluteString.lowercased()
        let allowed = CharacterSet.alphanumerics
        let mapped = raw.unicodeScalars.map { allowed.contains($0) ? Character($0) : "_" }
        return String(mapped).replacingOccurrences(of: "__+", with: "_", options: .regularExpression)
    }
}
