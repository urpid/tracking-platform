package justweird.trackingplatform

import org.json.JSONArray
import org.json.JSONObject
import kotlin.math.roundToLong

object PositionPayloadBuilder {
    fun buildBatchJson(
        items: List<QueuedPosition>,
        currentKeep: QueuedPosition? = items.lastOrNull {
            !it.isDebugOnly && it.filterStatus == QueueRecordStatus.FILTER_KEEP
        },
    ): String {
        require(items.isNotEmpty()) { "Batch items must not be empty" }
        require(items.size <= 100) { "Batch size must be <= 100" }

        val currentPosition: Any = if (currentKeep != null) {
            JSONObject().apply {
                put("latitude", currentKeep.latitude)
                put("longitude", currentKeep.longitude)
                put("measured_at", currentKeep.timestampUtc)
            }
        } else {
            JSONObject.NULL
        }

        val itemsArray = JSONArray()
        for (item in items) {
            val telemetry = JSONObject().apply {
                put("gnss_fix", true)
                val voltage = item.trackerVoltage
                if (voltage != null && voltage.isFinite() && voltage >= 0.0) {
                    val rounded = (voltage * 100.0).roundToLong() / 100.0
                    put("tracker_voltage", rounded)
                }
                val signalDbm = item.signalDbm
                if (signalDbm != null && signalDbm in CellularSignalReader.MIN_VALID_DBM..CellularSignalReader.MAX_VALID_DBM) {
                    put("signal_dbm", signalDbm)
                }
                val extraRaw = item.debugTelemetryJson
                if (!extraRaw.isNullOrBlank()) {
                    try {
                        val extraObj = JSONObject(extraRaw)
                        val keys = extraObj.keys()
                        while (keys.hasNext()) {
                            val k = keys.next()
                            if (k != "gnss_fix" && k != "signal_dbm") {
                                put(k, extraObj.get(k))
                            }
                        }
                    } catch (_: Exception) {
                        // Fehlerhafte Zusatztelemetrie überspringen
                    }
                }
            }
            val itemObj = JSONObject().apply {
                put("timestamp", item.timestampUtc)
                put("latitude", item.latitude)
                put("longitude", item.longitude)
                put("telemetry", telemetry)
            }
            itemsArray.put(itemObj)
        }

        val root = JSONObject().apply {
            put("current_position", currentPosition)
            put("items", itemsArray)
        }
        return root.toString()
    }
}
