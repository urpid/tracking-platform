package justweird.trackingplatform

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class CellularSignalAndLocaleTest {
    @Test
    fun selectBestDbmFiltersInvalidValuesAndPicksStrongest() {
        assertEquals(-79, CellularSignalReader.selectBestDbm(listOf(-105, -79, -91)))
        assertEquals(-120, CellularSignalReader.selectBestDbm(listOf(-151, -120, 0, 5, Int.MAX_VALUE)))
        assertNull(CellularSignalReader.selectBestDbm(emptyList()))
        assertNull(CellularSignalReader.selectBestDbm(listOf(0, 15, -151, -200, Int.MAX_VALUE)))
    }

    @Test
    fun callbackApiModeForSdkSelectsSafeOverloadPerApiLevel() {
        assertEquals(CellularSignalReader.CallbackApiMode.NONE, CellularSignalReader.callbackApiModeForSdk(24))
        assertEquals(CellularSignalReader.CallbackApiMode.NONE, CellularSignalReader.callbackApiModeForSdk(29))
        assertEquals(CellularSignalReader.CallbackApiMode.NONE, CellularSignalReader.callbackApiModeForSdk(30))
        assertEquals(CellularSignalReader.CallbackApiMode.API_31_TWO_ARG, CellularSignalReader.callbackApiModeForSdk(31))
        assertEquals(CellularSignalReader.CallbackApiMode.API_31_TWO_ARG, CellularSignalReader.callbackApiModeForSdk(32))
        assertEquals(CellularSignalReader.CallbackApiMode.API_33_NO_LOCATION, CellularSignalReader.callbackApiModeForSdk(33))
        assertEquals(CellularSignalReader.CallbackApiMode.API_33_NO_LOCATION, CellularSignalReader.callbackApiModeForSdk(36))
    }

    @Test
    fun resolveIsGermanFollowsPreferenceAndLocaleListWithEnglishFallback() {
        assertTrue(NativeNotificationStrings.resolveIsGerman("de", listOf("en", "fr")))
        assertFalse(NativeNotificationStrings.resolveIsGerman("en", listOf("de", "at")))
        assertTrue(NativeNotificationStrings.resolveIsGerman("system", listOf("fr", "de")))
        assertFalse(NativeNotificationStrings.resolveIsGerman("system", listOf("en", "de")))
        assertFalse(NativeNotificationStrings.resolveIsGerman("system", listOf("fr", "es")))
        assertFalse(NativeNotificationStrings.resolveIsGerman(null, emptyList()))
    }
}
