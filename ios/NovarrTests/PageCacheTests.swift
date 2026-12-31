import Foundation
import Testing
import UIKit
@testable import Novarr

@Suite("Manga pages in memory")
struct PageCacheTests {
    @Test func theLimitFollowsTheDevice() {
        let gigabyte: UInt64 = 1 << 30
        #expect(PageImageLoader.memoryLimit(physicalMemory: gigabyte) == 128 << 20)
        #expect(PageImageLoader.memoryLimit(physicalMemory: 4 * gigabyte) == 256 << 20)
        #expect(PageImageLoader.memoryLimit(physicalMemory: 16 * gigabyte) == 384 << 20)
    }

    @Test func aPageCostsWhatItTakesDecoded() throws {
        let format = UIGraphicsImageRendererFormat()
        format.scale = 1
        let png = UIGraphicsImageRenderer(size: CGSize(width: 200, height: 1_000), format: format).pngData { context in
            UIColor.red.setFill()
            context.fill(CGRect(x: 0, y: 0, width: 200, height: 1_000))
        }
        let page = try #require(PageImageLoader.decode(png, width: 100))
        #expect(page.size == CGSize(width: 100, height: 500))
        // Four bytes a pixel, rows maybe padded.
        #expect((200_000..<300_000).contains(PageImageLoader.cost(of: page)))
        #expect(PageImageLoader.cost(of: UIImage()) == 0)
    }
}
