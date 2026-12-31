import Foundation
import Testing
@testable import Novarr

@Suite("Files opened in Novarr")
struct IncomingFilesTests {
    private let base = temporaryFile("x").deletingLastPathComponent()
    private var documents: URL { base.appending(path: "Documents") }
    private var caches: URL { base.appending(path: "Caches") }

    private func file(_ path: String) throws -> URL {
        let url = base.appending(path: path)
        try FileManager.default.createDirectory(at: url.deletingLastPathComponent(), withIntermediateDirectories: true)
        try Data("book".utf8).write(to: url)
        return url
    }

    private func exists(_ url: URL) -> Bool { FileManager.default.fileExists(atPath: url.path) }

    @Test func theInboxCopyIsTakenIn() throws {
        let opened = try file("Documents/Inbox/Book.epub")
        let incoming = try #require(IncomingFiles.receive(opened, documents: documents, caches: caches))
        #expect(incoming.kind == .books)
        let taken = try #require(incoming.files.first)
        #expect(taken.lastPathComponent == "Book.epub")
        #expect(try Data(contentsOf: taken) == Data("book".utf8))
        #expect(!exists(opened))
    }

    @Test func aFileFromElsewhereStaysWhereItIs() throws {
        for path in ["Elsewhere/Book.m4b", "Documents/Book.m4b", "Documents/Inbox2/Book.m4b"] {
            let opened = try file(path)
            let incoming = try #require(IncomingFiles.receive(opened, documents: documents, caches: caches))
            #expect(incoming.kind == .audio)
            #expect(exists(try #require(incoming.files.first)))
            #expect(exists(opened), "\(path)")
        }
    }

    @Test func oneThatCantBeUsedLeavesTheInboxOnly() throws {
        let opened = try file("Documents/Inbox/Notes.txt")
        let other = try file("Elsewhere/Notes.txt")
        #expect(IncomingFiles.receive(opened, documents: documents, caches: caches) == nil)
        #expect(IncomingFiles.receive(other, documents: documents, caches: caches) == nil)
        #expect(!exists(opened))
        #expect(exists(other))
    }

    @Test func oneThatCantBeTakenInIsRemoved() throws {
        let opened = try file("Documents/Inbox/Book.epub")
        let blocked = try file("Blocked") // a file where the folder should go
        #expect(IncomingFiles.receive(opened, documents: documents, caches: blocked) == nil)
        #expect(!exists(opened))
    }

    /// The app may have been launched to open the file that just arrived.
    @Test func leftoversGoButNotAFileThatJustArrived() throws {
        let inbox = try file("Documents/Inbox/Old.m4b")
        let incoming = try file("Caches/Incoming/1/Old.epub")
        let own = try file("Documents/Kept.epub")
        // Its own date says nothing about when it got here.
        try FileManager.default.setAttributes([.modificationDate: Date(timeIntervalSince1970: 0)], ofItemAtPath: inbox.path)
        IncomingFiles.sweepLeftovers(documents: documents, caches: caches)
        #expect(exists(inbox) && exists(incoming))
        IncomingFiles.sweepLeftovers(documents: documents, caches: caches, now: Date() + IncomingFiles.leftoverAge + 60)
        #expect(!exists(inbox) && !exists(incoming.deletingLastPathComponent()))
        #expect(exists(own))
    }
}
