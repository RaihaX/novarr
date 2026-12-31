package au.com.atomicinsights.novarr

import okhttp3.HttpUrl.Companion.toHttpUrl
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ServerUrl

class ServerUrlTest {
    @Test
    fun addsHttpWhenSchemeMissing() {
        assertEquals("http://192.168.0.10:8080", ServerUrl.normalize("192.168.0.10:8080"))
        assertEquals("http://novarr.local", ServerUrl.normalize("novarr.local"))
    }

    @Test
    fun keepsHttpsAndLowercasesSchemeAndHost() {
        assertEquals("https://box.tail1234.ts.net", ServerUrl.normalize("HTTPS://Box.Tail1234.ts.net/"))
    }

    @Test
    fun trimsWhitespaceSlashesQueryAndFragment() {
        assertEquals("http://10.0.2.2:8773", ServerUrl.normalize("  http://10.0.2.2:8773///?x=1#top \n"))
    }

    @Test
    fun dropsPastedApiSuffix() {
        assertEquals("http://host:8080", ServerUrl.normalize("http://host:8080/api/v1/"))
        assertEquals("http://host:8080", ServerUrl.normalize("http://host:8080/API"))
        assertEquals("http://host/novarr", ServerUrl.normalize("host/novarr/api/v1"))
    }

    @Test
    fun keepsASubpath() {
        assertEquals("http://host/novarr", ServerUrl.normalize("http://host/novarr/"))
    }

    @Test
    fun rejectsJunk() {
        assertNull(ServerUrl.normalize(""))
        assertNull(ServerUrl.normalize("   "))
        assertNull(ServerUrl.normalize("http://"))
        assertNull(ServerUrl.normalize("ftp://host"))
        assertNull(ServerUrl.normalize("my server"))
    }

    @Test
    fun aPublicNameWithoutASchemeTriesHttpsFirst() {
        fun both(rest: String) = listOf("https://$rest", "http://$rest")
        assertEquals(both("novarr.example.com"), ServerUrl.candidates(" Novarr.Example.com/ "))
        assertEquals(both("novarr.example.com:8000"), ServerUrl.candidates("novarr.example.com:8000"))
        assertEquals(both("novarr.example.com/books"), ServerUrl.candidates("novarr.example.com/books/api/v1"))
        assertEquals(both("box.tail1234.ts.net"), ServerUrl.candidates("box.tail1234.ts.net"))
        assertEquals(both("203.0.113.7:8080"), ServerUrl.candidates("203.0.113.7:8080"))
        assertEquals(both("[2001:db8::1]:8080"), ServerUrl.candidates("[2001:db8::1]:8080"))
    }

    @Test
    fun aLocalHostWithoutASchemeIsOnlyTriedOverHttp() {
        for (address in listOf("192.168.0.10:8080", "novarr", "localhost:8000", "novarr.local", "100.101.102.103", "[::1]:8080", "[fd7a:115c::1]")) {
            assertEquals(listOf("http://$address"), ServerUrl.candidates(address))
        }
        assertEquals(listOf("http://10.0.0.5:8000"), ServerUrl.candidates("10.0.0.5:8000/api/v1"))
    }

    @Test
    fun aTypedSchemeIsUsedAsTyped() {
        assertEquals(listOf("http://novarr.example.com"), ServerUrl.candidates("http://novarr.example.com"))
        assertEquals(listOf("https://novarr.example.com:8443"), ServerUrl.candidates("https://novarr.example.com:8443/api/v1"))
        assertEquals(listOf("https://192.168.0.10"), ServerUrl.candidates("https://192.168.0.10"))
        assertEquals(emptyList<String>(), ServerUrl.candidates("ftp://host"))
        assertEquals(emptyList<String>(), ServerUrl.candidates("  "))
    }

    @Test
    fun localHosts() {
        val local = listOf(
            "10.0.0.1", "10.255.255.255", "172.16.0.1", "172.31.255.255", "192.168.0.1", "169.254.1.1",
            "100.64.0.1", "100.127.255.255", "127.0.0.1", "127.9.9.9",
            "::1", "[::1]", "0:0:0:0:0:0:0:1", "fe80::1", "febf::1", "fc00::1", "fdff::1", "::ffff:192.168.0.1",
            "novarr", "LOCALHOST", "novarr.local", "novarr.local.", "nas.lan", "nas.home.arpa", "nas.internal",
        )
        val public = listOf(
            "11.0.0.1", "172.15.0.1", "172.32.0.1", "192.169.0.1", "169.253.0.1", "100.63.0.1", "100.128.0.1", "8.8.8.8",
            "2001:db8::1", "fec0::1", "fe00::1", "fe8::1", "::2", "::ffff:8.8.8.8",
            "novarr.example.com", "box.tail1234.ts.net", "10.0.0.1.example.com", "notlocal.xlocal", "local.example", "",
        )
        for (host in local) assertTrue(host, ServerUrl.isLocalHost(host))
        for (host in public) assertFalse(host, ServerUrl.isLocalHost(host))
    }

    @Test
    fun onlyPlainHttpOnAPublicHostIsUnencrypted() {
        assertTrue(ServerUrl.isUnencryptedPublic("http://novarr.example.com:8000/books"))
        assertFalse(ServerUrl.isUnencryptedPublic("https://novarr.example.com"))
        assertFalse(ServerUrl.isUnencryptedPublic("http://192.168.0.10:8080"))
        assertFalse(ServerUrl.isUnencryptedPublic("http://[fe80::1]:8080"))
        // Tailscale encrypts the hop itself.
        assertFalse(ServerUrl.isUnencryptedPublic("http://box.tail1234.ts.net:8000"))
        assertTrue(ServerUrl.isUnencryptedPublic("http://ts.net.example.com"))
    }

    @Test
    fun aRedirectToTheOtherSchemeOnTheSameHostIsSaved() {
        fun answered(asked: String, by: String) = ServerUrl.answered(asked, by.toHttpUrl())
        assertEquals("https://a.example", answered("http://a.example", "https://a.example/api/v1/meta"))
        assertEquals("https://a.example/books", answered("http://a.example:8080/books", "https://a.example/books/api/v1/meta?x=1"))
        assertEquals("https://a.example:8443", answered("http://a.example:8080", "https://a.example:8443/api/v1/meta"))
        assertEquals("http://a.example", answered("https://a.example", "http://a.example/api/v1/meta"))
        assertEquals("http://a.example", answered("http://a.example", "http://a.example/api/v1/meta"))
        // Another host is never taken over.
        assertEquals("http://a.example", answered("http://a.example", "https://b.example/api/v1/meta"))
    }

    @Test
    fun storageKeyIsFilesystemSafeAndPerServer() {
        val key = ServerUrl.storageKey("http://192.168.0.10:8080")
        assertEquals("http_192_168_0_10_8080", key)
        assertNotEquals(key, ServerUrl.storageKey("http://192.168.0.11:8080"))
        assertEquals(ServerUrl.storageKey("http://Host"), ServerUrl.storageKey("http://host"))
    }
}
