package justweird.trackingplatform

import android.content.Context
import android.os.Handler
import android.os.Looper
import java.util.concurrent.CopyOnWriteArraySet

data class NativeTrackerSnapshot(
    val isRunning: Boolean = false,
    val isPausedAfterBoot: Boolean = false,
    val activeProfileId: String? = null,
    val activeProfileName: String? = null,
    val lastFixTimeMs: Long? = null,
    val lastAccuracyMeters: Double? = null,
    val lastSpeedMps: Double? = null,
    val batteryVoltage: Double? = null,
    val signalDbm: Int? = null,
    val queuedCount: Int = 0,
    val acceptedCount: Int = 0,
    val filteredCount: Int = 0,
    val lastUploadSuccessMs: Long? = null,
    val lastUploadHttpStatus: Int? = null,
    val lastUploadError: String? = null,
    val locationProvider: String? = null,
    val nextRetryAtMs: Long? = null,
    val motionState: String? = null,
    val operationMode: String = "off",
    val operationModeRevision: String? = null,
    val lastCommandType: String? = null,
    val lastCommandStatus: String? = null,
) {
    fun toChannelMap(): Map<String, Any?> = mapOf(
        "isRunning" to isRunning,
        "isPausedAfterBoot" to isPausedAfterBoot,
        "activeProfileId" to activeProfileId,
        "activeProfileName" to activeProfileName,
        "lastFixTimeMs" to lastFixTimeMs,
        "lastAccuracyMeters" to lastAccuracyMeters,
        "lastSpeedMps" to lastSpeedMps,
        "batteryVoltage" to batteryVoltage,
        "signalDbm" to signalDbm,
        "queuedCount" to queuedCount,
        "acceptedCount" to acceptedCount,
        "filteredCount" to filteredCount,
        "lastUploadSuccessMs" to lastUploadSuccessMs,
        "lastUploadHttpStatus" to lastUploadHttpStatus,
        "lastUploadError" to lastUploadError,
        "locationProvider" to locationProvider,
        "nextRetryAtMs" to nextRetryAtMs,
        "motionState" to motionState,
        "operationMode" to operationMode,
        "operationModeRevision" to operationModeRevision,
        "lastCommandType" to lastCommandType,
        "lastCommandStatus" to lastCommandStatus,
    )
}

object TrackingStatusBus {
    private val mainHandler = Handler(Looper.getMainLooper())
    private val listeners = CopyOnWriteArraySet<(NativeTrackerSnapshot) -> Unit>()

    @Volatile
    private var current = NativeTrackerSnapshot()

    fun getSnapshot(context: Context): NativeTrackerSnapshot {
        val store = TrackingConfigStore(context)
        val config = store.loadConfig()
        val effectiveProfileId = current.activeProfileId ?: config?.profileId.orEmpty()
        val queueCount = try {
            TrackingQueueDatabase.getInstance(context).count(effectiveProfileId)
        } catch (_: Exception) {
            current.queuedCount
        }
        val persistedMode = store.loadOperationMode(effectiveProfileId).wireName
        val persistedRevision = store.loadOperationModeRevision(effectiveProfileId)
        val latest = current.copy(
            isPausedAfterBoot = store.isPausedAfterBoot(),
            activeProfileId = current.activeProfileId ?: config?.profileId,
            activeProfileName = current.activeProfileName ?: config?.profileName,
            queuedCount = queueCount,
            operationMode = persistedMode,
            operationModeRevision = persistedRevision,
        )
        current = latest
        return latest
    }

    fun update(transform: (NativeTrackerSnapshot) -> NativeTrackerSnapshot) {
        synchronized(this) {
            current = transform(current)
            val snap = current
            mainHandler.post {
                for (listener in listeners) {
                    listener(snap)
                }
            }
        }
    }

    fun addListener(listener: (NativeTrackerSnapshot) -> Unit) {
        listeners.add(listener)
    }

    fun removeListener(listener: (NativeTrackerSnapshot) -> Unit) {
        listeners.remove(listener)
    }
}
