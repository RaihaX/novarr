package au.com.atomicinsights.novarr

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.app.ImageCacheRule

class ImageCacheRuleTest {
    @Test
    fun aFailureIsNeverKeptAsAnImage() {
        assertTrue(ImageCacheRule.isImage(200))
        for (failure in listOf(403, 404, 410, 429, 500, 503)) assertFalse(ImageCacheRule.isImage(failure))
    }
}
