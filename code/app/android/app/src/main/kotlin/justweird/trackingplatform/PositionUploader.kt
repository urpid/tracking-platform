package justweird.trackingplatform

import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.util.Locale
import kotlin.math.min
import kotlin.random.Random

data class HttpResponseData(
    val statusCode: Int,
    val body: String,
    val headers: Map<String, String> = emptyMap(),
)

interface HttpTransport {
    @Throws(IOException::class)
    fun postJson(url: String, bearerToken: String, jsonBody: String): HttpResponseData
}

class UrlConnectionHttpTransport(
    private val userAgent: String = "TrackingPlatform-Android",
) : HttpTransport {
    override fun postJson(url: String, bearerToken: String, jsonBody: String): HttpResponseData {
        val conn = (URL(url).openConnection() as HttpURLConnection).apply {
            requestMethod = "POST"
            connectTimeout = 15_000
            readTimeout = 20_000
            doOutput = true
            useCaches = false
            setRequestProperty("Authorization", "Bearer $bearerToken")
            setRequestProperty("Content-Type", "application/json; charset=utf-8")
            setRequestProperty("Accept", "application/json")
            setRequestProperty("User-Agent", userAgent)
        }
        return try {
            val bytes = jsonBody.toByteArray(Charsets.UTF_8)
            conn.setFixedLengthStreamingMode(bytes.size)
            conn.outputStream.use { it.write(bytes) }
            val code = conn.responseCode
            val stream = if (code in 200..399) conn.inputStream else conn.errorStream
            val bodyText = stream?.bufferedReader(Charsets.UTF_8)?.use { it.readText() } ?: ""
            val normalizedHeaders = HashMap<String, String>()
            conn.headerFields.forEach { (key, values) ->
                if (!key.isNullOrBlank() && !values.isNullOrEmpty()) {
                    normalizedHeaders[key.lowercase(Locale.US)] = values.first()
                }
            }
            HttpResponseData(statusCode = code, body = bodyText, headers = normalizedHeaders)
        } finally {
            conn.disconnect()
        }
    }
}

data class UploadFlushSummary(
    val uploadedCount: Int,
    val remainingCount: Int,
    val lastHttpStatus: Int?,
    val lastSuccessMs: Long?,
    val lastError: String?,
    val nextRetryAtMs: Long?,
    val deliveredCommand: DeviceCommand? = null,
)

class PositionUploader(
    private val queue: PositionQueueStore,
    private val transport: HttpTransport = UrlConnectionHttpTransport(),
    private val jitterProvider: () -> Int = { Random.nextInt(0, 1001) },
) {
    private data class AckParseResult(
        val valid: Boolean,
        val command: DeviceCommand? = null,
    )

    private var batchSize = DEFAULT_BATCH_SIZE
    private var consecutiveFailures = 0

    fun flushAll(
        serverUrl: String,
        deviceToken: String,
        nowMs: Long,
        profileId: String = "",
        forceIgnoreBackoff: Boolean = false,
        currentNextRetryAtMs: Long? = null,
        onCommandReceived: ((DeviceCommand) -> Unit)? = null,
    ): UploadFlushSummary {
        val cleanUrl = TrackingConfig.normalizeServerUrl(serverUrl)
        val cleanToken = deviceToken.trim()
        if (cleanUrl.isEmpty() || cleanToken.isEmpty()) {
            return UploadFlushSummary(
                uploadedCount = 0,
                remainingCount = queue.count(profileId),
                lastHttpStatus = null,
                lastSuccessMs = null,
                lastError = "missing_configuration",
                nextRetryAtMs = null,
            )
        }
        if (!forceIgnoreBackoff && currentNextRetryAtMs != null && nowMs < currentNextRetryAtMs) {
            return UploadFlushSummary(
                uploadedCount = 0,
                remainingCount = queue.count(profileId),
                lastHttpStatus = null,
                lastSuccessMs = null,
                lastError = null,
                nextRetryAtMs = currentNextRetryAtMs,
            )
        }

        val endpoint = TrackingConfig.buildPositionsEndpointUrl(cleanUrl)
        var uploadedTotal = 0
        var lastHttpStatus: Int? = null
        var lastSuccessMs: Long? = null
        var lastError: String? = null
        var nextRetryAtMs: Long? = null
        var lastDeliveredCommand: DeviceCommand? = null
        var guardIterations = 0

        while (guardIterations < MAX_FLUSH_ITERATIONS) {
            guardIterations++
            val batch = queue.peekBatch(profileId, batchSize)
            if (batch.isEmpty()) {
                break
            }
            val currentKeep = queue.latestKeep(profileId)
            val bodyJson = PositionPayloadBuilder.buildBatchJson(batch, currentKeep = currentKeep)
            val response = try {
                transport.postJson(endpoint, cleanToken, bodyJson)
            } catch (_: IOException) {
                val backoffMs = computeExponentialBackoffMs()
                nextRetryAtMs = nowMs + backoffMs
                lastError = "network_error"
                break
            }

            lastHttpStatus = response.statusCode
            when (response.statusCode) {
                200 -> {
                    val ack = parseAckResponse(response.body)
                    if (!ack.valid) {
                        val backoffMs = computeExponentialBackoffMs()
                        nextRetryAtMs = nowMs + backoffMs
                        lastError = "invalid_response"
                        break
                    }
                    queue.markAcknowledged(batch.map { it.id }, nowMs)
                    uploadedTotal += batch.size
                    consecutiveFailures = 0
                    batchSize = DEFAULT_BATCH_SIZE
                    lastSuccessMs = nowMs
                    lastError = null
                    nextRetryAtMs = null
                    if (ack.command != null) {
                        lastDeliveredCommand = ack.command
                        onCommandReceived?.invoke(ack.command)
                    }
                }

                409 -> {
                    val indices = parseConflictIndices(response.body)
                    val dropIds = if (indices.isNotEmpty()) {
                        indices.mapNotNull { idx -> batch.getOrNull(idx)?.id }
                    } else if (batch.size == 1) {
                        listOf(batch.first().id)
                    } else {
                        emptyList()
                    }
                    if (dropIds.isNotEmpty()) {
                        queue.markConflict(dropIds, nowMs)
                        consecutiveFailures = 0
                        lastError = null
                        // Restliche Einträge im nächsten Schleifendurchlauf sofort senden
                    } else {
                        val backoffMs = computeExponentialBackoffMs()
                        nextRetryAtMs = nowMs + backoffMs
                        lastError = "conflict_unknown"
                        break
                    }
                }

                413 -> {
                    if (batchSize > 1) {
                        batchSize = maxOf(1, batchSize / 2)
                    } else {
                        val backoffMs = computeExponentialBackoffMs()
                        nextRetryAtMs = nowMs + backoffMs
                        lastError = "payload_too_large"
                        break
                    }
                }

                401 -> {
                    val retrySec = maxOf(60, parseRetryAfterSeconds(response.headers, defaultSeconds = 60))
                    nextRetryAtMs = nowMs + retrySec * 1_000L
                    lastError = "unauthorized"
                    break
                }

                403 -> {
                    val retrySec = parseRetryAfterSeconds(response.headers, defaultSeconds = 900)
                    nextRetryAtMs = nowMs + retrySec * 1_000L
                    lastError = parseErrorCode(response.body) ?: "account_suspended"
                    break
                }

                429 -> {
                    val retrySec = parseRetryAfterSeconds(response.headers, defaultSeconds = 60)
                    nextRetryAtMs = nowMs + applyJitterMs(retrySec * 1_000L)
                    lastError = "rate_limited"
                    break
                }

                400, 422 -> {
                    val backoffMs = computeExponentialBackoffMs()
                    nextRetryAtMs = nowMs + backoffMs
                    lastError = parseErrorCode(response.body) ?: "invalid_payload"
                    break
                }

                else -> {
                    val backoffMs = computeExponentialBackoffMs()
                    nextRetryAtMs = nowMs + backoffMs
                    lastError = "http_${response.statusCode}"
                    break
                }
            }
        }

        return UploadFlushSummary(
            uploadedCount = uploadedTotal,
            remainingCount = queue.count(profileId),
            lastHttpStatus = lastHttpStatus,
            lastSuccessMs = lastSuccessMs,
            lastError = lastError,
            nextRetryAtMs = nextRetryAtMs,
            deliveredCommand = lastDeliveredCommand,
        )
    }

    private fun parseAckResponse(body: String): AckParseResult {
        if (body.length > MAX_RESPONSE_BODY_CHARS) {
            return AckParseResult(valid = false)
        }
        val trimmed = body.trim()
        if (trimmed.isEmpty() || !trimmed.startsWith("{")) {
            return AckParseResult(valid = false)
        }
        val obj = try {
            JSONObject(trimmed)
        } catch (_: Exception) {
            return AckParseResult(valid = false)
        }
        if ((obj.opt("success") as? Boolean) != true) {
            return AckParseResult(valid = false)
        }
        if (!obj.has("command")) {
            return AckParseResult(valid = true, command = null)
        }
        val cmdObj = obj.opt("command") as? JSONObject ?: return AckParseResult(valid = false)
        val rawId = cmdObj.opt("id") as? String ?: return AckParseResult(valid = false)
        val rawType = cmdObj.opt("type") as? String ?: return AckParseResult(valid = false)
        if (rawId.length !in 5..128 || !COMMAND_ID_REGEX.matches(rawId)) {
            return AckParseResult(valid = false)
        }
        if (rawType.length !in 1..64 || !COMMAND_TYPE_REGEX.matches(rawType)) {
            return AckParseResult(valid = false)
        }
        return AckParseResult(
            valid = true,
            command = DeviceCommand(id = rawId, type = rawType, rawJson = cmdObj),
        )
    }

    private fun computeExponentialBackoffMs(): Long {
        val shift = min(consecutiveFailures, 6)
        consecutiveFailures++
        val baseMs = min(MAX_BACKOFF_MS, BASE_BACKOFF_MS shl shift)
        return applyJitterMs(baseMs)
    }

    private fun applyJitterMs(baseMs: Long): Long {
        val factor = jitterProvider().coerceIn(0, 1_000).toLong()
        val extra = (baseMs / 5_000L) * factor + ((baseMs % 5_000L) * factor) / 5_000L
        return baseMs + extra
    }

    private fun parseRetryAfterSeconds(headers: Map<String, String>, defaultSeconds: Int): Int {
        val raw = headers["retry-after"]?.trim() ?: return defaultSeconds
        val parsed = raw.toIntOrNull() ?: return defaultSeconds
        return parsed.coerceIn(5, 3600)
    }

    private fun parseErrorCode(body: String): String? {
        return try {
            val obj = JSONObject(body)
            val error = obj.optString("error", "").trim()
            if (error.isEmpty()) null else error
        } catch (_: Exception) {
            null
        }
    }

    private fun parseConflictIndices(body: String): List<Int> {
        return try {
            val obj = JSONObject(body)
            val arr = obj.optJSONArray("conflict_batch_indices") ?: return emptyList()
            val indices = ArrayList<Int>(arr.length())
            for (i in 0 until arr.length()) {
                val idx = arr.optInt(i, -1)
                if (idx >= 0) indices.add(idx)
            }
            indices
        } catch (_: Exception) {
            emptyList()
        }
    }

    companion object {
        const val DEFAULT_BATCH_SIZE = 50
        private const val BASE_BACKOFF_MS = 5_000L
        private const val MAX_BACKOFF_MS = 300_000L
        private const val MAX_FLUSH_ITERATIONS = 50
        private const val MAX_RESPONSE_BODY_CHARS = 16_384
        private val COMMAND_ID_REGEX = Regex("^cmd_[A-Za-z0-9_-]{1,124}$")
        private val COMMAND_TYPE_REGEX = Regex("^[a-z0-9_]{1,64}$")
    }
}
