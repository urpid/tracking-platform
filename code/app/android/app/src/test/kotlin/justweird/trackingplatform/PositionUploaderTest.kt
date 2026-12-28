package justweird.trackingplatform

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.IOException

private class FakeQueueStore(initial: List<QueuedPosition> = emptyList()) : PositionQueueStore {
    private val rows = initial.toMutableList()
    private var nextId = (rows.maxOfOrNull { it.id } ?: 0L) + 1L

    override fun enqueue(input: QueuedPositionInput): Boolean {
        if (rows.any { it.timestampUtc == input.timestampUtc }) return false
        rows.add(
            QueuedPosition(
                id = nextId++,
                profileId = input.profileId,
                timestampUtc = input.timestampUtc,
                latitude = input.latitude,
                longitude = input.longitude,
                accuracyMeters = input.accuracyMeters,
                speedMps = input.speedMps,
                trackerVoltage = input.trackerVoltage,
                createdAtMs = input.createdAtMs,
                debugTelemetryJson = input.debugTelemetryJson,
                isDebugOnly = input.isDebugOnly,
                filterStatus = input.filterStatus,
                filterReason = input.filterReason,
                sendStatus = input.sendStatus,
                sentAtMs = input.sentAtMs,
            ),
        )
        return true
    }

    override fun promoteOrEnqueue(input: QueuedPositionInput): Boolean {
        if (input.filterStatus != QueueRecordStatus.FILTER_KEEP) {
            return enqueue(input)
        }
        val idx = rows.indexOfFirst { it.timestampUtc == input.timestampUtc }
        if (idx < 0) {
            return enqueue(input)
        }
        val existing = rows[idx]
        if (existing.sendStatus == QueueRecordStatus.SEND_SENT ||
            existing.sendStatus == QueueRecordStatus.SEND_CONFLICT
        ) {
            return false
        }
        rows[idx] = existing.copy(
            profileId = input.profileId,
            latitude = input.latitude,
            longitude = input.longitude,
            accuracyMeters = input.accuracyMeters,
            speedMps = input.speedMps,
            trackerVoltage = input.trackerVoltage,
            debugTelemetryJson = input.debugTelemetryJson,
            isDebugOnly = input.isDebugOnly,
            filterStatus = input.filterStatus,
            filterReason = input.filterReason,
            sendStatus = input.sendStatus,
            sentAtMs = input.sentAtMs,
        )
        return true
    }

    override fun peekBatch(profileId: String, limit: Int): List<QueuedPosition> {
        return rows
            .filter { it.profileId == profileId && it.sendStatus == QueueRecordStatus.SEND_PENDING }
            .sortedWith(compareBy<QueuedPosition> { it.timestampUtc }.thenBy { it.id })
            .take(limit)
    }

    override fun markAcknowledged(ids: Collection<Long>, sentAtMs: Long): Int {
        val set = ids.toSet()
        var updated = 0
        for (i in rows.indices) {
            val row = rows[i]
            if (row.id in set && row.sendStatus == QueueRecordStatus.SEND_PENDING) {
                rows[i] = row.copy(sendStatus = QueueRecordStatus.SEND_SENT, sentAtMs = sentAtMs)
                updated++
            }
        }
        return updated
    }

    override fun markConflict(ids: Collection<Long>, handledAtMs: Long): Int {
        val set = ids.toSet()
        var updated = 0
        for (i in rows.indices) {
            val row = rows[i]
            if (row.id in set && row.sendStatus == QueueRecordStatus.SEND_PENDING) {
                rows[i] = row.copy(sendStatus = QueueRecordStatus.SEND_CONFLICT, sentAtMs = handledAtMs)
                updated++
            }
        }
        return updated
    }

    override fun count(profileId: String): Int = rows.count {
        it.profileId == profileId && it.sendStatus == QueueRecordStatus.SEND_PENDING
    }

    override fun totalCount(profileId: String): Int = rows.count { it.profileId == profileId }

    override fun latestKeep(profileId: String): QueuedPosition? {
        return rows
            .filter {
                it.profileId == profileId &&
                    it.filterStatus == QueueRecordStatus.FILTER_KEEP &&
                    !it.isDebugOnly
            }
            .maxWithOrNull(compareBy<QueuedPosition> { it.timestampUtc }.thenBy { it.id })
    }

    fun pendingIds(): List<Long> = rows
        .filter { it.sendStatus == QueueRecordStatus.SEND_PENDING }
        .map { it.id }

    fun findById(id: Long): QueuedPosition? = rows.firstOrNull { it.id == id }
}

private class FakeHttpTransport(
    private val handler: (url: String, token: String, body: String, callIndex: Int) -> HttpResponseData,
) : HttpTransport {
    val calls = mutableListOf<Triple<String, String, String>>()

    override fun postJson(url: String, bearerToken: String, jsonBody: String): HttpResponseData {
        calls.add(Triple(url, bearerToken, jsonBody))
        return handler(url, bearerToken, jsonBody, calls.size)
    }
}

class PositionUploaderTest {

    private fun makeRows(n: Int): List<QueuedPosition> {
        return (1..n).map { i ->
            QueuedPosition(
                id = i.toLong(),
                timestampUtc = TimestampFormatter.formatUtcMillis(1_760_000_000_000L + i * 10_000L),
                latitude = 48.137 + i * 0.0001,
                longitude = 11.576 + i * 0.0001,
                accuracyMeters = 5.0f,
                speedMps = 2.0f,
                trackerVoltage = 4.05,
                createdAtMs = 1_760_000_000_000L + i * 10_000L,
            )
        }
    }

    @Test
    fun flushesQueueOnHttp200AndNormalizesEndpointUrl() {
        val queue = FakeQueueStore(makeRows(3))
        val transport = FakeHttpTransport { _, _, _, _ ->
            HttpResponseData(200, """{"success":true}""")
        }
        val uploader = PositionUploader(queue, transport)

        val summary = uploader.flushAll(
            serverUrl = "https://nearbyyou.justweird.one/tracking-test/",
            deviceToken = " dvt_testtoken123 ",
            nowMs = 1_760_000_100_000L,
        )

        assertEquals(3, summary.uploadedCount)
        assertEquals(0, summary.remainingCount)
        assertEquals(200, summary.lastHttpStatus)
        assertNull(summary.lastError)
        assertEquals(
            "https://nearbyyou.justweird.one/tracking-test/index.php?route=api/v1/positions",
            transport.calls[0].first,
        )
        assertEquals("dvt_testtoken123", transport.calls[0].second)
    }

    @Test
    fun deletesOnlyConflictIndicesOnHttp409ThenSendsRest() {
        val queue = FakeQueueStore(makeRows(3))
        val transport = FakeHttpTransport { _, _, _, callIdx ->
            if (callIdx == 1) {
                HttpResponseData(409, """{"success":false,"error":"position_identity_conflict","conflict_batch_indices":[1]}""")
            } else {
                HttpResponseData(200, """{"success":true}""")
            }
        }
        val uploader = PositionUploader(queue, transport)

        val summary = uploader.flushAll("https://example.org", "dvt_abc", nowMs = 1_000_000L)

        assertEquals(2, transport.calls.size)
        assertEquals(2, summary.uploadedCount)
        assertEquals(0, summary.remainingCount)
        assertEquals(3, queue.totalCount(""))
        assertEquals(QueueRecordStatus.SEND_CONFLICT, queue.findById(2L)?.sendStatus)
        assertEquals(QueueRecordStatus.SEND_SENT, queue.findById(1L)?.sendStatus)
        assertEquals(QueueRecordStatus.SEND_SENT, queue.findById(3L)?.sendStatus)
        assertNull(summary.lastError)
    }

    @Test
    fun halvesBatchSizeOnHttp413AndSucceeds() {
        val queue = FakeQueueStore(makeRows(60))
        val transport = FakeHttpTransport { _, _, _, callIdx ->
            if (callIdx == 1) {
                HttpResponseData(413, "")
            } else {
                HttpResponseData(200, """{"success":true}""")
            }
        }
        val uploader = PositionUploader(queue, transport)

        val summary = uploader.flushAll("https://example.org", "dvt_abc", nowMs = 1_000_000L)

        // 50 -> 413 -> halbiert auf 25 -> 25 + 25 + 10 = 60 hochgeladen
        assertEquals(60, summary.uploadedCount)
        assertEquals(0, summary.remainingCount)
    }

    @Test
    fun respectsRetryAfterAndPreservesQueueOn429AndIoError() {
        val queue = FakeQueueStore(makeRows(2))
        val transport429 = FakeHttpTransport { _, _, _, _ ->
            HttpResponseData(429, """{"success":false}""", mapOf("retry-after" to "120"))
        }
        val uploader429 = PositionUploader(queue, transport429, jitterProvider = { 0 })
        val res429 = uploader429.flushAll("https://example.org", "dvt_abc", nowMs = 50_000L)

        assertEquals(2, res429.remainingCount)
        assertEquals("rate_limited", res429.lastError)
        assertEquals(50_000L + 120_000L, res429.nextRetryAtMs)

        val uploader429MaxJitter = PositionUploader(queue, transport429, jitterProvider = { 1000 })
        val res429Jitter = uploader429MaxJitter.flushAll("https://example.org", "dvt_abc", nowMs = 50_000L)
        assertEquals(50_000L + 144_000L, res429Jitter.nextRetryAtMs)

        val transportIo = FakeHttpTransport { _, _, _, _ -> throw IOException("offline") }
        val uploaderIo = PositionUploader(queue, transportIo)
        val resIo = uploaderIo.flushAll("https://example.org", "dvt_abc", nowMs = 50_000L)

        assertEquals(2, resIo.remainingCount)
        assertEquals("network_error", resIo.lastError)
        assertTrue((resIo.nextRetryAtMs ?: 0L) > 50_000L)
    }

    @Test
    fun flushesOnlyMatchingProfileAndPreservesOtherProfileQueue() {
        val rows = listOf(
            QueuedPosition(1L, TimestampFormatter.formatUtcMillis(1_760_000_010_000L), 48.1, 11.5, 5f, 1f, 4.1, 1L, "prof_a"),
            QueuedPosition(2L, TimestampFormatter.formatUtcMillis(1_760_000_020_000L), 48.2, 11.6, 5f, 1f, 4.1, 2L, "prof_b"),
            QueuedPosition(3L, TimestampFormatter.formatUtcMillis(1_760_000_030_000L), 48.3, 11.7, 5f, 1f, 4.1, 3L, "prof_a"),
        )
        val queue = FakeQueueStore(rows)
        val transport = FakeHttpTransport { _, _, _, _ -> HttpResponseData(200, """{"success":true}""") }
        val uploader = PositionUploader(queue, transport)

        val res = uploader.flushAll("https://example.org", "dvt_a", nowMs = 1_000_000L, profileId = "prof_a")
        assertEquals(2, res.uploadedCount)
        assertEquals(0, res.remainingCount)
        assertEquals(0, queue.count("prof_a"))
        assertEquals(2, queue.totalCount("prof_a"))
        assertEquals(1, queue.count("prof_b"))
        assertEquals(listOf(2L), queue.pendingIds())
    }

    @Test
    fun forwardsDeliveredCommandFromIngestResponse() {
        val queue = FakeQueueStore(makeRows(1))
        val transport = FakeHttpTransport { _, _, _, _ ->
            HttpResponseData(200, """{"success":true,"command":{"id":"cmd_99","type":"set_operation_mode","operation_revision":"2","operation_mode":"heartbeat"}}""")
        }
        val uploader = PositionUploader(queue, transport)
        var captured: DeviceCommand? = null

        val res = uploader.flushAll(
            serverUrl = "https://example.org",
            deviceToken = "dvt_abc",
            nowMs = 1_000_000L,
            onCommandReceived = { captured = it },
        )

        assertEquals(1, res.uploadedCount)
        assertEquals("cmd_99", res.deliveredCommand?.id)
        assertEquals("set_operation_mode", captured?.type)
    }

    @Test
    fun doesNotAcknowledgeInvalidHttp200ResponsesAndSetsBackoff() {
        val badBodies = listOf(
            "<html>Captive Portal Login</html>",
            "",
            """{"success":false,"error":"maintenance"}""",
            """{"success":"true"}""",
            """{"success":true,"command":null}""",
            """{"success":true,"command":{"id":"bad_id","type":"set_operation_mode"}}""",
            """{"success":true,"command":{"id":"cmd_123","type":"INVALID-TYPE"}}""",
        )

        for (badBody in badBodies) {
            val queue = FakeQueueStore(makeRows(2))
            val transport = FakeHttpTransport { _, _, _, _ -> HttpResponseData(200, badBody) }
            val uploader = PositionUploader(queue, transport, jitterProvider = { 0 })

            val summary = uploader.flushAll("https://example.org", "dvt_abc", nowMs = 100_000L)

            assertEquals("Failed for body: $badBody", 0, summary.uploadedCount)
            assertEquals("Failed for body: $badBody", 2, summary.remainingCount)
            assertEquals("Failed for body: $badBody", "invalid_response", summary.lastError)
            assertEquals("Failed for body: $badBody", 105_000L, summary.nextRetryAtMs)
            assertEquals("Failed for body: $badBody", QueueRecordStatus.SEND_PENDING, queue.findById(1L)?.sendStatus)
        }
    }

    @Test
    fun appliesH707ExponentialBackoffWithJitter() {
        val queue = FakeQueueStore(makeRows(1))
        val transport = FakeHttpTransport { _, _, _, _ -> throw IOException("offline") }
        val uploader = PositionUploader(queue, transport, jitterProvider = { 0 })

        val expectedSeconds = listOf(5L, 10L, 20L, 40L, 80L, 160L, 300L, 300L)
        for (sec in expectedSeconds) {
            val summary = uploader.flushAll(
                serverUrl = "https://example.org",
                deviceToken = "dvt_abc",
                nowMs = 1_000_000L,
                forceIgnoreBackoff = true,
            )
            assertEquals(1_000_000L + sec * 1_000L, summary.nextRetryAtMs)
        }

        // Maximaler Jitter (+20 %) auf erste Fehlerstufe 5 s -> 6 s
        val maxJitterUploader = PositionUploader(queue, transport, jitterProvider = { 1000 })
        val maxJitterSummary = maxJitterUploader.flushAll("https://example.org", "dvt_abc", nowMs = 1_000_000L)
        assertEquals(1_006_000L, maxJitterSummary.nextRetryAtMs)
    }

    @Test
    fun sendsGlobalLatestKeepAsCurrentPositionEvenForOlderBacklog() {
        val backlogTime = TimestampFormatter.formatUtcMillis(1_760_000_000_000L)
        val latestTime = TimestampFormatter.formatUtcMillis(1_760_000_600_000L)
        val rows = listOf(
            QueuedPosition(
                id = 1L,
                timestampUtc = backlogTime,
                latitude = 48.1000,
                longitude = 11.5000,
                accuracyMeters = 5.0f,
                speedMps = 2.0f,
                trackerVoltage = 4.10,
                createdAtMs = 1_760_000_000_000L,
                sendStatus = QueueRecordStatus.SEND_PENDING,
            ),
            QueuedPosition(
                id = 2L,
                timestampUtc = latestTime,
                latitude = 48.2000,
                longitude = 11.6000,
                accuracyMeters = 5.0f,
                speedMps = 0.0f,
                trackerVoltage = 4.05,
                createdAtMs = 1_760_000_600_000L,
                sendStatus = QueueRecordStatus.SEND_SENT,
                sentAtMs = 1_760_000_601_000L,
            ),
        )
        val queue = FakeQueueStore(rows)
        val transport = FakeHttpTransport { _, _, _, _ -> HttpResponseData(200, """{"success":true}""") }
        val uploader = PositionUploader(queue, transport)

        val summary = uploader.flushAll("https://example.org", "dvt_abc", nowMs = 1_760_000_700_000L)

        assertEquals(1, summary.uploadedCount)
        assertEquals(1, transport.calls.size)
        val sentJson = JSONObject(transport.calls[0].third)
        val current = sentJson.getJSONObject("current_position")
        assertEquals(latestTime, current.getString("measured_at"))
        assertEquals(48.2000, current.getDouble("latitude"), 1e-6)
        assertEquals(1, sentJson.getJSONArray("items").length())
        assertEquals(backlogTime, sentJson.getJSONArray("items").getJSONObject(0).getString("timestamp"))
    }
}
