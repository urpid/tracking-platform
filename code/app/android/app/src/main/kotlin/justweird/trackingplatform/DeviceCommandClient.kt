package justweird.trackingplatform

import org.json.JSONObject
import java.io.IOException
import java.math.BigInteger
import java.util.Locale

enum class OperationMode(val wireName: String) {
    OFF("off"),
    HEARTBEAT("heartbeat"),
    DEBUG("debug"),
    DEBUG_AWAKE("debug_awake"),
    ;

    val isDebug: Boolean
        get() = this == DEBUG || this == DEBUG_AWAKE

    companion object {
        fun fromWireName(raw: String?): OperationMode? {
            val normalized = raw?.trim()?.lowercase(Locale.US) ?: return null
            return entries.firstOrNull { it.wireName == normalized }
        }
    }
}

data class DeviceCommand(
    val id: String,
    val type: String,
    val rawJson: JSONObject,
) {
    companion object {
        fun parseFromResponseBody(body: String): DeviceCommand? {
            return try {
                val root = JSONObject(body)
                val cmdObj = root.optJSONObject("command") ?: return null
                val id = cmdObj.optString("id", "").trim()
                val type = cmdObj.optString("type", "").trim()
                if (id.isEmpty() || type.isEmpty()) null else DeviceCommand(id = id, type = type, rawJson = cmdObj)
            } catch (_: Exception) {
                null
            }
        }
    }
}

data class PendingCommandResult(
    val commandId: String,
    val commandType: String,
    val bodyJson: String,
)

data class CommandPollOutcome(
    val httpStatus: Int?,
    val command: DeviceCommand?,
    val error: String?,
    val retryAfterSeconds: Int?,
)

data class CommandExecutionOutcome(
    val commandId: String,
    val commandType: String,
    val appliedMode: OperationMode? = null,
    val appliedRevision: String? = null,
    val reportedToServer: Boolean = false,
    val httpStatus: Int? = null,
    val error: String? = null,
)

data class HardwareReportInfo(
    val hardwareInstance: String,
    val board: String,
    val boardRevision: String,
    val mcu: String,
    val firmwareVersion: String,
    val firmwareBuild: String,
)

/**
 * Verarbeitet Backend-Steuerbefehle (set_operation_mode, report_hardware, set_time)
 * sowie Heartbeat-Polls gegen api/v1/commands/poll und Ergebnisbestätigungen an
 * api/v1/commands/{id}/result.
 */
class DeviceCommandClient(
    private val transport: HttpTransport,
) {
    fun pollCommand(serverUrl: String, deviceToken: String): CommandPollOutcome {
        val cleanUrl = TrackingConfig.normalizeServerUrl(serverUrl)
        val cleanToken = deviceToken.trim()
        if (cleanUrl.isEmpty() || cleanToken.isEmpty()) {
            return CommandPollOutcome(null, null, "missing_configuration", null)
        }
        val endpoint = TrackingConfig.buildCommandsPollUrl(cleanUrl)
        val response = try {
            transport.postJson(endpoint, cleanToken, """{"needs_time":false}""")
        } catch (_: IOException) {
            return CommandPollOutcome(null, null, "network_error", null)
        }

        return when (response.statusCode) {
            200 -> CommandPollOutcome(
                httpStatus = 200,
                command = DeviceCommand.parseFromResponseBody(response.body),
                error = null,
                retryAfterSeconds = null,
            )

            401 -> CommandPollOutcome(401, null, "unauthorized", parseRetryAfterSeconds(response.headers, 60))
            403 -> CommandPollOutcome(403, null, parseErrorCode(response.body) ?: "account_suspended", parseRetryAfterSeconds(response.headers, 900))
            429 -> CommandPollOutcome(429, null, "rate_limited", parseRetryAfterSeconds(response.headers, 60))
            else -> CommandPollOutcome(response.statusCode, null, parseErrorCode(response.body) ?: "http_${response.statusCode}", null)
        }
    }

    /**
     * Erzeugt den Ergebnis-JSON-Payload für einen gelieferten Backend-Command.
     * Gibt (resultJson, optionales Pair(OperationMode, Revision)) zurück.
     */
    fun buildCommandResultBody(
        command: DeviceCommand,
        hardwareInfo: HardwareReportInfo,
        onApplyOperationMode: (OperationMode, String) -> Boolean,
    ): Pair<String, Pair<OperationMode, String>?> {
        return when (command.type) {
            "set_operation_mode" -> {
                val revision = command.rawJson.optString("operation_revision", "").trim()
                val modeRaw = command.rawJson.optString("operation_mode", "").trim()
                val mode = OperationMode.fromWireName(modeRaw)
                if (!isValidOperationRevision(revision) || mode == null) {
                    JSONObject().apply {
                        put("success", false)
                        put("error", "invalid_operation_mode")
                    }.toString() to null
                } else {
                    val applied = onApplyOperationMode(mode, revision)
                    if (!applied) {
                        JSONObject().apply {
                            put("success", false)
                            put("error", "operation_mode_apply_failed")
                        }.toString() to null
                    } else {
                        val resultObj = JSONObject().apply {
                            put("operation_revision", revision)
                            put("operation_mode", mode.wireName)
                        }
                        JSONObject().apply {
                            put("success", true)
                            put("result", resultObj)
                        }.toString() to (mode to revision)
                    }
                }
            }

            "report_hardware" -> {
                val resultObj = JSONObject().apply {
                    put("hardware_instance", truncateUtf8(hardwareInfo.hardwareInstance, 128))
                    put("board", truncateUtf8(hardwareInfo.board, 64))
                    put("board_revision", truncateUtf8(hardwareInfo.boardRevision, 64))
                    put("mcu", truncateUtf8(hardwareInfo.mcu, 128))
                    put("firmware_version", truncateUtf8(hardwareInfo.firmwareVersion, 64))
                    put("firmware_build", truncateUtf8(hardwareInfo.firmwareBuild, 255))
                }
                JSONObject().apply {
                    put("success", true)
                    put("result", resultObj)
                }.toString() to null
            }

            "set_time" -> {
                JSONObject().apply {
                    put("success", true)
                }.toString() to null
            }

            else -> {
                JSONObject().apply {
                    put("success", false)
                    put("error", "unsupported_command")
                }.toString() to null
            }
        }
    }

    /**
     * Sendet ein vorgemerktes Commandergebnis an das Backend.
     * Gibt (terminalAbgeschlossen, httpStatus) zurück:
     * true bei 200 sowie dauerhaften 400/404/409/422, false bei wiederholbaren Fehlern.
     */
    fun postRawCommandResult(
        serverUrl: String,
        deviceToken: String,
        commandId: String,
        bodyJson: String,
    ): Pair<Boolean, Int?> {
        val cleanUrl = TrackingConfig.normalizeServerUrl(serverUrl)
        val cleanToken = deviceToken.trim()
        if (cleanUrl.isEmpty() || cleanToken.isEmpty() || commandId.isBlank()) {
            return false to null
        }
        val endpoint = TrackingConfig.buildCommandResultUrl(cleanUrl, commandId)
        val response = try {
            transport.postJson(endpoint, cleanToken, bodyJson)
        } catch (_: IOException) {
            return false to null
        }
        return when (response.statusCode) {
            200, 400, 404, 409, 422 -> true to response.statusCode
            else -> false to response.statusCode
        }
    }

    private fun parseRetryAfterSeconds(headers: Map<String, String>, defaultSeconds: Int): Int {
        val raw = headers["retry-after"]?.trim() ?: return defaultSeconds
        val parsed = raw.toIntOrNull() ?: return defaultSeconds
        return parsed.coerceIn(5, 3600)
    }

    private fun parseErrorCode(body: String): String? {
        return try {
            val error = JSONObject(body).optString("error", "").trim()
            error.ifEmpty { null }
        } catch (_: Exception) {
            null
        }
    }

    companion object {
        private val REVISION_REGEX = Regex("^[1-9][0-9]{0,19}$")
        private val MAX_UINT64 = BigInteger("18446744073709551615")

        fun isValidOperationRevision(revision: String): Boolean {
            if (!REVISION_REGEX.matches(revision)) return false
            val value = revision.toBigIntegerOrNull() ?: return false
            return value > BigInteger.ZERO && value <= MAX_UINT64
        }

        fun truncateUtf8(value: String, maxChars: Int): String {
            val clean = value.trim()
            return if (clean.length <= maxChars) clean else clean.substring(0, maxChars)
        }
    }
}
