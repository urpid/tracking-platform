package justweird.trackingplatform

import android.content.Context
import android.os.Build

/**
 * Gemeinsame Hilfsschicht für TrackingForegroundService und TrackingPlatformChannel:
 * Hardwarebericht zusammenstellen, vorgemerkte Commandergebnisse zustellen,
 * empfangene Backend-Commands (u. a. set_operation_mode) ausführen und optional pollen.
 */
object AndroidCommandSync {

    fun buildUserAgent(context: Context): String {
        val versionName = readAppVersionName(context)
        return if (versionName.isNotEmpty()) {
            "TrackingPlatform-Android/$versionName"
        } else {
            "TrackingPlatform-Android"
        }
    }

    fun buildHardwareInfo(context: Context, configStore: TrackingConfigStore): HardwareReportInfo {
        val manufacturer = Build.MANUFACTURER?.trim().orEmpty()
        val model = Build.MODEL?.trim().orEmpty()
        val revision = listOf(manufacturer, model).filter { it.isNotEmpty() }.joinToString(" ").ifEmpty { "android" }
        val mcu = Build.HARDWARE?.trim().orEmpty().ifEmpty {
            Build.BOARD?.trim().orEmpty().ifEmpty { "unknown" }
        }
        val versionName = readAppVersionName(context).ifEmpty { "0.0.0" }
        val release = Build.VERSION.RELEASE?.trim().orEmpty().ifEmpty { "unknown" }
        val buildDesc = "Android $release (API ${Build.VERSION.SDK_INT})"

        return HardwareReportInfo(
            hardwareInstance = configStore.getOrCreateHardwareInstanceId(),
            board = "android",
            boardRevision = revision,
            mcu = mcu,
            firmwareVersion = versionName,
            firmwareBuild = buildDesc,
        )
    }

    fun retryPendingResult(
        configStore: TrackingConfigStore,
        commandClient: DeviceCommandClient,
        serverUrl: String,
        deviceToken: String,
        profileId: String,
    ) {
        val pending = configStore.loadPendingCommandResult(profileId) ?: return
        val (terminalDone, httpStatus) = commandClient.postRawCommandResult(
            serverUrl = serverUrl,
            deviceToken = deviceToken,
            commandId = pending.commandId,
            bodyJson = pending.bodyJson,
        )
        if (terminalDone) {
            configStore.clearPendingCommandResult(profileId)
            TrackingStatusBus.update {
                it.copy(
                    lastCommandType = pending.commandType,
                    lastCommandStatus = if (httpStatus == 200) "ok" else "http_${httpStatus ?: 0}",
                )
            }
        }
    }

    fun handleCommand(
        context: Context,
        configStore: TrackingConfigStore,
        commandClient: DeviceCommandClient,
        serverUrl: String,
        deviceToken: String,
        profileId: String,
        command: DeviceCommand,
        onModeApplied: ((OperationMode, String) -> Unit)? = null,
    ): CommandExecutionOutcome {
        val existingPending = configStore.loadPendingCommandResult(profileId)
        var appliedPair: Pair<OperationMode, String>? = null
        val bodyJson: String

        if (existingPending != null && existingPending.commandId == command.id) {
            bodyJson = existingPending.bodyJson
        } else {
            val hardwareInfo = buildHardwareInfo(context, configStore)
            val built = commandClient.buildCommandResultBody(command, hardwareInfo) { mode, revision ->
                configStore.saveOperationMode(profileId, mode, revision)
            }
            bodyJson = built.first
            appliedPair = built.second
            configStore.savePendingCommandResult(
                profileId,
                PendingCommandResult(
                    commandId = command.id,
                    commandType = command.type,
                    bodyJson = bodyJson,
                ),
            )
            if (appliedPair != null) {
                val (mode, revision) = appliedPair
                TrackingStatusBus.update {
                    it.copy(
                        operationMode = mode.wireName,
                        operationModeRevision = revision,
                    )
                }
                onModeApplied?.invoke(mode, revision)
            }
        }

        val (terminalDone, httpStatus) = commandClient.postRawCommandResult(
            serverUrl = serverUrl,
            deviceToken = deviceToken,
            commandId = command.id,
            bodyJson = bodyJson,
        )
        val statusLabel = when {
            terminalDone && httpStatus == 200 -> "ok"
            terminalDone -> "http_${httpStatus ?: 0}"
            httpStatus != null -> "retry_http_$httpStatus"
            else -> "retry_network"
        }
        if (terminalDone) {
            configStore.clearPendingCommandResult(profileId)
        }
        TrackingStatusBus.update {
            it.copy(
                lastCommandType = command.type,
                lastCommandStatus = statusLabel,
            )
        }
        return CommandExecutionOutcome(
            commandId = command.id,
            commandType = command.type,
            appliedMode = appliedPair?.first,
            appliedRevision = appliedPair?.second,
            reportedToServer = terminalDone && httpStatus == 200,
            httpStatus = httpStatus,
            error = if (terminalDone && httpStatus == 200) null else statusLabel,
        )
    }

    fun pollAndHandle(
        context: Context,
        configStore: TrackingConfigStore,
        commandClient: DeviceCommandClient,
        serverUrl: String,
        deviceToken: String,
        profileId: String,
        onModeApplied: ((OperationMode, String) -> Unit)? = null,
    ): CommandPollOutcome {
        val outcome = commandClient.pollCommand(serverUrl, deviceToken)
        val cmd = outcome.command
        if (cmd != null) {
            handleCommand(
                context = context,
                configStore = configStore,
                commandClient = commandClient,
                serverUrl = serverUrl,
                deviceToken = deviceToken,
                profileId = profileId,
                command = cmd,
                onModeApplied = onModeApplied,
            )
        }
        return outcome
    }

    private fun readAppVersionName(context: Context): String {
        return try {
            context.packageManager.getPackageInfo(context.packageName, 0).versionName
        } catch (_: Exception) {
            null
        }?.trim().orEmpty()
    }
}
