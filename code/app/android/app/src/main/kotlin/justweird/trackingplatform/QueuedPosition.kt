package justweird.trackingplatform

import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

object QueueRecordStatus {
    const val FILTER_KEEP = "keep"
    const val FILTER_EXCLUDE = "exclude"

    const val SEND_PENDING = "pending"
    const val SEND_SENT = "sent"
    const val SEND_CONFLICT = "conflict"
    const val SEND_NOT_QUEUED = "not_queued"
}

data class QueuedPositionInput(
    val timestampUtc: String,
    val latitude: Double,
    val longitude: Double,
    val accuracyMeters: Float?,
    val speedMps: Float?,
    val trackerVoltage: Double?,
    val createdAtMs: Long,
    val profileId: String = "",
    val debugTelemetryJson: String? = null,
    val isDebugOnly: Boolean = false,
    val filterStatus: String = QueueRecordStatus.FILTER_KEEP,
    val filterReason: String? = null,
    val sendStatus: String = QueueRecordStatus.SEND_PENDING,
    val sentAtMs: Long? = null,
    val signalDbm: Int? = null,
)

data class QueuedPosition(
    val id: Long,
    val timestampUtc: String,
    val latitude: Double,
    val longitude: Double,
    val accuracyMeters: Float?,
    val speedMps: Float?,
    val trackerVoltage: Double?,
    val createdAtMs: Long,
    val profileId: String = "",
    val debugTelemetryJson: String? = null,
    val isDebugOnly: Boolean = false,
    val filterStatus: String = QueueRecordStatus.FILTER_KEEP,
    val filterReason: String? = null,
    val sendStatus: String = QueueRecordStatus.SEND_PENDING,
    val sentAtMs: Long? = null,
    val signalDbm: Int? = null,
)

interface PositionQueueStore {
    fun enqueue(input: QueuedPositionInput): Boolean
    fun promoteOrEnqueue(input: QueuedPositionInput): Boolean
    fun peekBatch(profileId: String, limit: Int): List<QueuedPosition>
    fun markAcknowledged(ids: Collection<Long>, sentAtMs: Long): Int
    fun markConflict(ids: Collection<Long>, handledAtMs: Long): Int
    fun count(profileId: String): Int
    fun totalCount(profileId: String): Int
    fun latestKeep(profileId: String): QueuedPosition?
}

object TimestampFormatter {
    private val utcFormatter = object : ThreadLocal<SimpleDateFormat>() {
        override fun initialValue(): SimpleDateFormat {
            return SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss.SSS'Z'", Locale.US).apply {
                timeZone = TimeZone.getTimeZone("UTC")
            }
        }
    }

    fun formatUtcMillis(epochMs: Long): String {
        return utcFormatter.get()!!.format(Date(epochMs))
    }
}
