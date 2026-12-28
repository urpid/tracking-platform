package justweird.trackingplatform

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class PositionPayloadBuilderTest {

    @Test
    fun buildsExactBackendContractJson() {
        val t1 = TimestampFormatter.formatUtcMillis(1_760_000_000_000L)
        val t2 = TimestampFormatter.formatUtcMillis(1_760_000_012_345L)

        val items = listOf(
            QueuedPosition(1L, t1, 48.137154, 11.576124, 6.5f, 1.2f, 4.126, 1_760_000_000_100L),
            QueuedPosition(2L, t2, 48.137454, 11.576424, 5.2f, 3.4f, 4.12, 1_760_000_012_400L),
        )

        val rawJson = PositionPayloadBuilder.buildBatchJson(items)
        val root = JSONObject(rawJson)

        assertEquals(2, root.length())
        assertTrue(root.has("current_position"))
        assertTrue(root.has("items"))

        val currentPos = root.getJSONObject("current_position")
        assertEquals(3, currentPos.length())
        assertEquals(48.137454, currentPos.getDouble("latitude"), 1e-6)
        assertEquals(11.576424, currentPos.getDouble("longitude"), 1e-6)
        assertEquals(t2, currentPos.getString("measured_at"))
        assertTrue(Regex("""^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$""").matches(t1))

        val jsonItems = root.getJSONArray("items")
        assertEquals(2, jsonItems.length())

        val first = jsonItems.getJSONObject(0)
        assertEquals(t1, first.getString("timestamp"))
        assertFalse(first.has("recording_id"))
        assertFalse(first.has("sequence"))
        assertFalse(first.has("capture_uptime_ms"))

        val telemetry = first.getJSONObject("telemetry")
        assertTrue(telemetry.getBoolean("gnss_fix"))
        assertEquals(4.13, telemetry.getDouble("tracker_voltage"), 1e-6)
    }

    @Test
    fun debugOnlyBatchUsesNullCurrentPositionAndMergesDebugTelemetry() {
        val t1 = TimestampFormatter.formatUtcMillis(1_760_000_100_000L)
        val items = listOf(
            QueuedPosition(
                id = 10L,
                timestampUtc = t1,
                latitude = 48.137154,
                longitude = 11.576124,
                accuracyMeters = 7.5f,
                speedMps = 0.0f,
                trackerVoltage = 4.08,
                createdAtMs = 1_760_000_100_100L,
                profileId = "p1",
                debugTelemetryJson = """{"operation_mode":"debug","motion_state":"stationary","filter_decision":"exclude","filter_reason":"stationary_hold","gnss_fix":false}""",
                isDebugOnly = true,
            ),
        )

        val root = JSONObject(PositionPayloadBuilder.buildBatchJson(items))
        assertTrue(root.isNull("current_position"))
        val telemetry = root.getJSONArray("items").getJSONObject(0).getJSONObject("telemetry")
        assertTrue(telemetry.getBoolean("gnss_fix"))
        assertEquals("debug", telemetry.getString("operation_mode"))
        assertEquals("stationary_hold", telemetry.getString("filter_reason"))
    }

    @Test
    fun usesExplicitGlobalCurrentKeepEvenForBacklogOrDebugOnlyBatches() {
        val tBacklog = TimestampFormatter.formatUtcMillis(1_760_000_000_000L)
        val tLatestKeep = TimestampFormatter.formatUtcMillis(1_760_000_500_000L)

        val backlogItem = QueuedPosition(
            id = 5L,
            timestampUtc = tBacklog,
            latitude = 48.130000,
            longitude = 11.570000,
            accuracyMeters = 6.0f,
            speedMps = 2.0f,
            trackerVoltage = 4.10,
            createdAtMs = 1_760_000_000_100L,
        )
        val globalKeep = QueuedPosition(
            id = 50L,
            timestampUtc = tLatestKeep,
            latitude = 48.155555,
            longitude = 11.599999,
            accuracyMeters = 5.0f,
            speedMps = 0.0f,
            trackerVoltage = 4.05,
            createdAtMs = 1_760_000_500_100L,
        )

        val backlogRoot = JSONObject(
            PositionPayloadBuilder.buildBatchJson(listOf(backlogItem), currentKeep = globalKeep),
        )
        val current = backlogRoot.getJSONObject("current_position")
        assertEquals(48.155555, current.getDouble("latitude"), 1e-6)
        assertEquals(11.599999, current.getDouble("longitude"), 1e-6)
        assertEquals(tLatestKeep, current.getString("measured_at"))
        assertEquals(tBacklog, backlogRoot.getJSONArray("items").getJSONObject(0).getString("timestamp"))

        val debugItem = backlogItem.copy(
            id = 51L,
            isDebugOnly = true,
            filterStatus = QueueRecordStatus.FILTER_EXCLUDE,
            filterReason = "stationary_hold",
        )
        val debugWithKeepRoot = JSONObject(
            PositionPayloadBuilder.buildBatchJson(listOf(debugItem), currentKeep = globalKeep),
        )
        assertEquals(tLatestKeep, debugWithKeepRoot.getJSONObject("current_position").getString("measured_at"))

        val debugWithoutKeepRoot = JSONObject(
            PositionPayloadBuilder.buildBatchJson(listOf(debugItem), currentKeep = null),
        )
        assertTrue(debugWithoutKeepRoot.isNull("current_position"))
    }

    @Test
    fun includesValidSignalDbmAndOmitsInvalidValues() {
        val t1 = TimestampFormatter.formatUtcMillis(1_760_000_000_000L)
        val base = QueuedPosition(1L, t1, 48.137154, 11.576124, 6.5f, 1.2f, 4.10, 1_760_000_000_100L)

        val valid = JSONObject(PositionPayloadBuilder.buildBatchJson(listOf(base.copy(signalDbm = -83))))
            .getJSONArray("items").getJSONObject(0).getJSONObject("telemetry")
        assertEquals(-83, valid.getInt("signal_dbm"))

        val overrideBlocked = JSONObject(
            PositionPayloadBuilder.buildBatchJson(
                listOf(base.copy(signalDbm = -85, debugTelemetryJson = """{"signal_dbm":-10}""")),
            ),
        ).getJSONArray("items").getJSONObject(0).getJSONObject("telemetry")
        assertEquals(-85, overrideBlocked.getInt("signal_dbm"))

        for (invalid in listOf(null, 0, 10, -200)) {
            val telemetry = JSONObject(
                PositionPayloadBuilder.buildBatchJson(listOf(base.copy(signalDbm = invalid))),
            ).getJSONArray("items").getJSONObject(0).getJSONObject("telemetry")
            assertFalse("Expected signal_dbm omitted for $invalid", telemetry.has("signal_dbm"))
        }
    }
}
