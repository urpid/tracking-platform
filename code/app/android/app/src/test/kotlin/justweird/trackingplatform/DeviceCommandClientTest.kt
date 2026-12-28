package justweird.trackingplatform

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

private class FakeCommandTransport(
    private val handler: (url: String, token: String, body: String) -> HttpResponseData,
) : HttpTransport {
    val calls = mutableListOf<Triple<String, String, String>>()

    override fun postJson(url: String, bearerToken: String, jsonBody: String): HttpResponseData {
        calls.add(Triple(url, bearerToken, jsonBody))
        return handler(url, bearerToken, jsonBody)
    }
}

class DeviceCommandClientTest {

    private val defaultHardware = HardwareReportInfo(
        hardwareInstance = "android_1234567890abcdef",
        board = "android",
        boardRevision = "Google Pixel",
        mcu = "ranchu",
        firmwareVersion = "0.0.2",
        firmwareBuild = "Android 16 (API 36)",
    )

    @Test
    fun buildsExpectedCommandUrls() {
        assertEquals(
            "https://nearbyyou.justweird.one/tracking-test/index.php?route=api/v1/commands/poll",
            TrackingConfig.buildCommandsPollUrl("https://nearbyyou.justweird.one/tracking-test/"),
        )
        assertEquals(
            "https://nearbyyou.justweird.one/tracking-test/index.php?route=api/v1/commands/cmd_01K7ABC/result",
            TrackingConfig.buildCommandResultUrl("https://nearbyyou.justweird.one/tracking-test/", "cmd_01K7ABC"),
        )
    }

    @Test
    fun handlesSetOperationModeWithExactTwoResultFields() {
        val transport = FakeCommandTransport { _, _, _ -> HttpResponseData(200, """{"success":true}""") }
        val client = DeviceCommandClient(transport)
        val cmd = DeviceCommand.parseFromResponseBody(
            """{"success":true,"command":{"id":"cmd_42","type":"set_operation_mode","operation_revision":"7","operation_mode":"debug_awake"}}""",
        )
        assertNotNull(cmd)

        var appliedMode: OperationMode? = null
        var appliedRevision: String? = null
        val (bodyJson, applied) = client.buildCommandResultBody(cmd!!, defaultHardware) { mode, rev ->
            appliedMode = mode
            appliedRevision = rev
            true
        }

        assertEquals(OperationMode.DEBUG_AWAKE, appliedMode)
        assertEquals("7", appliedRevision)
        assertEquals(OperationMode.DEBUG_AWAKE to "7", applied)

        val root = JSONObject(bodyJson)
        assertTrue(root.getBoolean("success"))
        val resObj = root.getJSONObject("result")
        assertEquals(2, resObj.length())
        assertEquals("7", resObj.getString("operation_revision"))
        assertEquals("debug_awake", resObj.getString("operation_mode"))
    }

    @Test
    fun rejectsInvalidOperationModeRevisionAndUnsupportedCommands() {
        val client = DeviceCommandClient(FakeCommandTransport { _, _, _ -> HttpResponseData(200, "{}") })

        val badRev = DeviceCommand.parseFromResponseBody(
            """{"success":true,"command":{"id":"cmd_1","type":"set_operation_mode","operation_revision":"0","operation_mode":"heartbeat"}}""",
        )!!
        val (badJson, badApplied) = client.buildCommandResultBody(badRev, defaultHardware) { _, _ -> true }
        assertNull(badApplied)
        assertFalse(JSONObject(badJson).getBoolean("success"))
        assertEquals("invalid_operation_mode", JSONObject(badJson).getString("error"))

        val unsupported = DeviceCommand.parseFromResponseBody(
            """{"success":true,"command":{"id":"cmd_2","type":"firmware_update"}}""",
        )!!
        val (unsupJson, _) = client.buildCommandResultBody(unsupported, defaultHardware) { _, _ -> true }
        assertFalse(JSONObject(unsupJson).getBoolean("success"))
        assertEquals("unsupported_command", JSONObject(unsupJson).getString("error"))
    }

    @Test
    fun buildsHardwareReportAndSetTimeAndPollsCommands() {
        val transport = FakeCommandTransport { url, _, _ ->
            if (url.contains("commands/poll")) {
                HttpResponseData(200, """{"success":true,"command":{"id":"cmd_hw","type":"report_hardware"}}""")
            } else {
                HttpResponseData(200, """{"success":true}""")
            }
        }
        val client = DeviceCommandClient(transport)
        val poll = client.pollCommand("https://example.org", "dvt_abc")
        assertEquals(200, poll.httpStatus)
        assertNotNull(poll.command)
        assertEquals("report_hardware", poll.command!!.type)

        val (hwJson, _) = client.buildCommandResultBody(poll.command!!, defaultHardware) { _, _ -> true }
        val hwRoot = JSONObject(hwJson)
        assertTrue(hwRoot.getBoolean("success"))
        assertEquals("android", hwRoot.getJSONObject("result").getString("board"))

        val (posted, status) = client.postRawCommandResult("https://example.org", "dvt_abc", "cmd_hw", hwJson)
        assertTrue(posted)
        assertEquals(200, status)

        val setTime = DeviceCommand.parseFromResponseBody("""{"success":true,"command":{"id":"cmd_t","type":"set_time"}}""")!!
        val (timeJson, _) = client.buildCommandResultBody(setTime, defaultHardware) { _, _ -> true }
        assertTrue(JSONObject(timeJson).getBoolean("success"))
    }
}
