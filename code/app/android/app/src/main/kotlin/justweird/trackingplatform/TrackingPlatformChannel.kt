package justweird.trackingplatform

import android.Manifest
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.PowerManager
import android.provider.Settings
import androidx.core.app.ActivityCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.EventChannel
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import java.util.concurrent.Executors

class TrackingPlatformChannel(
    private val activity: FlutterActivity,
) : MethodChannel.MethodCallHandler, EventChannel.StreamHandler {

    private var eventSink: EventChannel.EventSink? = null
    private var pendingPermissionResult: MethodChannel.Result? = null
    private val flushExecutor = Executors.newSingleThreadExecutor()

    private val statusListener: (NativeTrackerSnapshot) -> Unit = { snapshot ->
        eventSink?.success(snapshot.toChannelMap())
    }

    fun register(flutterEngine: FlutterEngine) {
        val messenger = flutterEngine.dartExecutor.binaryMessenger
        MethodChannel(messenger, METHOD_CHANNEL).setMethodCallHandler(this)
        EventChannel(messenger, EVENT_CHANNEL).setStreamHandler(this)
    }

    override fun onListen(arguments: Any?, events: EventChannel.EventSink?) {
        eventSink = events
        TrackingStatusBus.addListener(statusListener)
        events?.success(TrackingStatusBus.getSnapshot(activity).toChannelMap())
    }

    override fun onCancel(arguments: Any?) {
        TrackingStatusBus.removeListener(statusListener)
        eventSink = null
    }

    override fun onMethodCall(call: MethodCall, result: MethodChannel.Result) {
        when (call.method) {
            "startTracking" -> handleStartTracking(call, result)
            "stopTracking" -> handleStopTracking(result)
            "updateConfig" -> handleUpdateConfig(call, result)
            "setAppLanguage" -> handleSetAppLanguage(call, result)
            "flushNow" -> handleFlushNow(result)
            "getStatus" -> result.success(TrackingStatusBus.getSnapshot(activity).toChannelMap())
            "getPermissionsStatus" -> result.success(readPermissionsMap())
            "requestForegroundLocationPermission" -> handleRequestForegroundPermission(result)
            "requestBackgroundLocationPermission" -> handleRequestBackgroundPermission(result)
            "requestNotificationPermission" -> handleRequestNotificationPermission(result)
            "requestBatteryOptimizationExemption" -> handleRequestBatteryExemption(result)
            "openAppSettings" -> handleOpenAppSettings(result)
            "setWebViewCookies" -> handleSetWebViewCookies(call, result)
            else -> result.notImplemented()
        }
    }

    fun onRequestPermissionsResult(requestCode: Int) {
        if (requestCode !in REQUEST_CODES) return
        val pending = pendingPermissionResult ?: return
        pendingPermissionResult = null
        pending.success(readPermissionsMap())
    }

    fun onActivityResult(requestCode: Int) {
        if (requestCode != REQ_BATTERY_OPT && requestCode != REQ_APP_SETTINGS) return
        val pending = pendingPermissionResult ?: return
        pendingPermissionResult = null
        pending.success(readPermissionsMap())
    }

    fun dispose() {
        TrackingStatusBus.removeListener(statusListener)
        flushExecutor.shutdownNow()
    }

    private fun handleStartTracking(call: MethodCall, result: MethodChannel.Result) {
        val args = call.arguments as? Map<*, *>
        val token = (args?.get("deviceToken") as? String)?.trim().orEmpty()
        val config = TrackingConfig.fromChannelMap(args, trackingEnabled = true, pausedAfterBoot = false)
        if (config == null || token.isEmpty()) {
            result.error("MISSING_CONFIGURATION", "Profil oder Device-Token fehlt.", null)
            return
        }
        if (!TrackingForegroundService.hasLocationPermission(activity)) {
            result.error("PERMISSION_REQUIRED", "Standort-Berechtigung erforderlich.", null)
            return
        }
        val store = TrackingConfigStore(activity)
        try {
            store.saveConfig(config, token)
            val intent = Intent(activity, TrackingForegroundService::class.java).apply {
                action = TrackingForegroundService.ACTION_START
            }
            ContextCompat.startForegroundService(activity, intent)
        } catch (e: Exception) {
            result.error("START_FAILED", e.message ?: "Tracking konnte nicht gestartet werden.", null)
            return
        }
        TrackingStatusBus.update {
            it.copy(
                isRunning = true,
                isPausedAfterBoot = false,
                activeProfileId = config.profileId,
                activeProfileName = config.profileName,
            )
        }
        result.success(TrackingStatusBus.getSnapshot(activity).toChannelMap())
    }

    private fun handleStopTracking(result: MethodChannel.Result) {
        val store = TrackingConfigStore(activity)
        store.setTrackingFlags(trackingEnabled = false, pausedAfterBoot = false)
        TrackingForegroundService.cancelBootPausedNotification(activity)

        val snap = TrackingStatusBus.getSnapshot(activity)
        if (snap.isRunning) {
            val intent = Intent(activity, TrackingForegroundService::class.java).apply {
                action = TrackingForegroundService.ACTION_STOP
            }
            activity.startService(intent)
        }
        TrackingStatusBus.update { it.copy(isRunning = false, isPausedAfterBoot = false) }
        result.success(TrackingStatusBus.getSnapshot(activity).toChannelMap())
    }

    private fun handleUpdateConfig(call: MethodCall, result: MethodChannel.Result) {
        val args = call.arguments as? Map<*, *>
        val store = TrackingConfigStore(activity)
        val config = TrackingConfig.fromChannelMap(
            args,
            trackingEnabled = store.isTrackingEnabled(),
            pausedAfterBoot = store.isPausedAfterBoot(),
        )
        if (config == null) {
            result.error("INVALID_CONFIG", "Ungültige Profil-Konfiguration.", null)
            return
        }
        val token = (args?.get("deviceToken") as? String)?.trim()
        store.saveConfig(config, token)

        if (TrackingStatusBus.getSnapshot(activity).isRunning) {
            val intent = Intent(activity, TrackingForegroundService::class.java).apply {
                action = TrackingForegroundService.ACTION_UPDATE_CONFIG
            }
            activity.startService(intent)
        }
        TrackingStatusBus.update {
            it.copy(
                activeProfileId = config.profileId,
                activeProfileName = config.profileName,
            )
        }
        result.success(TrackingStatusBus.getSnapshot(activity).toChannelMap())
    }

    private fun handleSetAppLanguage(call: MethodCall, result: MethodChannel.Result) {
        val language = call.argument<String>("language") ?: "system"
        TrackingConfigStore(activity).saveAppLanguage(language)
        TrackingForegroundService.ensureNotificationChannels(activity)
        val snap = TrackingStatusBus.getSnapshot(activity)
        if (snap.isRunning) {
            val intent = Intent(activity, TrackingForegroundService::class.java).apply {
                action = TrackingForegroundService.ACTION_UPDATE_LANGUAGE
            }
            activity.startService(intent)
        } else if (snap.isPausedAfterBoot) {
            TrackingForegroundService.showBootPausedNotification(activity)
        }
        result.success(null)
    }

    private fun handleFlushNow(result: MethodChannel.Result) {
        val snap = TrackingStatusBus.getSnapshot(activity)
        if (snap.isRunning) {
            val intent = Intent(activity, TrackingForegroundService::class.java).apply {
                action = TrackingForegroundService.ACTION_FLUSH_NOW
            }
            activity.startService(intent)
            result.success(snap.toChannelMap())
            return
        }

        val store = TrackingConfigStore(activity)
        val config = store.loadConfig()
        val token = store.loadToken()
        if (config == null || token.isNullOrBlank()) {
            result.error("MISSING_CONFIGURATION", "Kein aktives Profil oder Device-Token vorhanden.", null)
            return
        }

        flushExecutor.execute {
            val queueDb = TrackingQueueDatabase.getInstance(activity)
            val transport = UrlConnectionHttpTransport(AndroidCommandSync.buildUserAgent(activity))
            val uploader = PositionUploader(queueDb, transport)
            val commandClient = DeviceCommandClient(transport)

            AndroidCommandSync.retryPendingResult(
                configStore = store,
                commandClient = commandClient,
                serverUrl = config.serverUrl,
                deviceToken = token,
                profileId = config.profileId,
            )

            val summary = uploader.flushAll(
                serverUrl = config.serverUrl,
                deviceToken = token,
                nowMs = System.currentTimeMillis(),
                profileId = config.profileId,
                forceIgnoreBackoff = true,
                onCommandReceived = { cmd ->
                    AndroidCommandSync.handleCommand(
                        context = activity,
                        configStore = store,
                        commandClient = commandClient,
                        serverUrl = config.serverUrl,
                        deviceToken = token,
                        profileId = config.profileId,
                        command = cmd,
                    )
                },
            )
            TrackingStatusBus.update {
                it.copy(
                    queuedCount = summary.remainingCount,
                    lastUploadHttpStatus = summary.lastHttpStatus ?: it.lastUploadHttpStatus,
                    lastUploadSuccessMs = summary.lastSuccessMs ?: it.lastUploadSuccessMs,
                    lastUploadError = if (summary.lastSuccessMs != null && summary.lastError == null) {
                        null
                    } else {
                        summary.lastError ?: it.lastUploadError
                    },
                    nextRetryAtMs = summary.nextRetryAtMs,
                )
            }
            if (summary.deliveredCommand == null && summary.lastError == null) {
                val pollOutcome = AndroidCommandSync.pollAndHandle(
                    context = activity,
                    configStore = store,
                    commandClient = commandClient,
                    serverUrl = config.serverUrl,
                    deviceToken = token,
                    profileId = config.profileId,
                )
                if (pollOutcome.httpStatus != null) {
                    TrackingStatusBus.update {
                        it.copy(
                            lastUploadHttpStatus = pollOutcome.httpStatus,
                            lastUploadSuccessMs = if (pollOutcome.httpStatus == 200) System.currentTimeMillis() else it.lastUploadSuccessMs,
                            lastUploadError = pollOutcome.error,
                        )
                    }
                }
            }
            val latest = TrackingStatusBus.getSnapshot(activity).toChannelMap()
            activity.runOnUiThread { result.success(latest) }
        }
    }

    private fun handleRequestForegroundPermission(result: MethodChannel.Result) {
        if (hasPermission(Manifest.permission.ACCESS_FINE_LOCATION)) {
            result.success(readPermissionsMap())
            return
        }
        if (pendingPermissionResult != null) {
            result.error("PERMISSION_BUSY", "Berechtigungsanfrage läuft bereits.", null)
            return
        }
        pendingPermissionResult = result
        ActivityCompat.requestPermissions(
            activity,
            arrayOf(
                Manifest.permission.ACCESS_FINE_LOCATION,
                Manifest.permission.ACCESS_COARSE_LOCATION,
            ),
            REQ_FOREGROUND_LOCATION,
        )
    }

    private fun handleRequestBackgroundPermission(result: MethodChannel.Result) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q ||
            hasPermission(Manifest.permission.ACCESS_BACKGROUND_LOCATION)
        ) {
            result.success(readPermissionsMap())
            return
        }
        if (!hasPermission(Manifest.permission.ACCESS_FINE_LOCATION)) {
            result.error("FOREGROUND_LOCATION_REQUIRED", "Bitte zuerst Standort bei Nutzung erlauben.", null)
            return
        }
        if (pendingPermissionResult != null) {
            result.error("PERMISSION_BUSY", "Berechtigungsanfrage läuft bereits.", null)
            return
        }
        pendingPermissionResult = result
        ActivityCompat.requestPermissions(
            activity,
            arrayOf(Manifest.permission.ACCESS_BACKGROUND_LOCATION),
            REQ_BACKGROUND_LOCATION,
        )
    }

    private fun handleRequestNotificationPermission(result: MethodChannel.Result) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            hasPermission(Manifest.permission.POST_NOTIFICATIONS)
        ) {
            result.success(readPermissionsMap())
            return
        }
        if (pendingPermissionResult != null) {
            result.error("PERMISSION_BUSY", "Berechtigungsanfrage läuft bereits.", null)
            return
        }
        pendingPermissionResult = result
        ActivityCompat.requestPermissions(
            activity,
            arrayOf(Manifest.permission.POST_NOTIFICATIONS),
            REQ_NOTIFICATIONS,
        )
    }

    private fun handleRequestBatteryExemption(result: MethodChannel.Result) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M || isIgnoringBatteryOptimizations()) {
            result.success(readPermissionsMap())
            return
        }
        if (pendingPermissionResult != null) {
            result.error("PERMISSION_BUSY", "Anfrage läuft bereits.", null)
            return
        }
        pendingPermissionResult = result
        try {
            val intent = Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS).apply {
                data = Uri.fromParts("package", activity.packageName, null)
            }
            @Suppress("DEPRECATION")
            activity.startActivityForResult(intent, REQ_BATTERY_OPT)
        } catch (_: Exception) {
            pendingPermissionResult = null
            result.success(readPermissionsMap())
        }
    }

    private fun handleOpenAppSettings(result: MethodChannel.Result) {
        val intent = Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS).apply {
            data = Uri.fromParts("package", activity.packageName, null)
        }
        activity.startActivity(intent)
        result.success(null)
    }

    private fun handleSetWebViewCookies(call: MethodCall, result: MethodChannel.Result) {
        val url = (call.argument<String>("url") ?: "").trim()
        val cookies = call.argument<List<*>>("cookies")
            ?.mapNotNull { it as? String }
            ?.filter { it.isNotBlank() }
            .orEmpty()
        if (url.isEmpty()) {
            result.error("INVALID_URL", "URL fehlt.", null)
            return
        }
        val cookieManager = android.webkit.CookieManager.getInstance()
        cookieManager.setAcceptCookie(true)
        if (cookies.isEmpty()) {
            cookieManager.flush()
            result.success(true)
            return
        }
        var remaining = cookies.size
        var allAccepted = true
        for (cookieHeader in cookies) {
            cookieManager.setCookie(url, cookieHeader) { accepted ->
                if (accepted != true) {
                    allAccepted = false
                }
                remaining -= 1
                if (remaining <= 0) {
                    cookieManager.flush()
                    result.success(allAccepted)
                }
            }
        }
    }

    private fun readPermissionsMap(): Map<String, Any> {
        val fine = hasPermission(Manifest.permission.ACCESS_FINE_LOCATION)
        val coarse = hasPermission(Manifest.permission.ACCESS_COARSE_LOCATION)
        val background = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            hasPermission(Manifest.permission.ACCESS_BACKGROUND_LOCATION)
        } else {
            fine
        }
        val notifications = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            hasPermission(Manifest.permission.POST_NOTIFICATIONS)
        } else {
            NotificationManagerCompat.from(activity).areNotificationsEnabled()
        }
        val batteryIgnored = isIgnoringBatteryOptimizations()

        return mapOf(
            "fineLocation" to fine,
            "coarseLocation" to coarse,
            "backgroundLocation" to background,
            "notifications" to notifications,
            "batteryOptimizationIgnored" to batteryIgnored,
            "androidSdkInt" to Build.VERSION.SDK_INT,
        )
    }

    private fun hasPermission(permission: String): Boolean {
        return ContextCompat.checkSelfPermission(activity, permission) == PackageManager.PERMISSION_GRANTED
    }

    private fun isIgnoringBatteryOptimizations(): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) return true
        val pm = activity.getSystemService(Context.POWER_SERVICE) as PowerManager
        return pm.isIgnoringBatteryOptimizations(activity.packageName)
    }

    companion object {
        private const val METHOD_CHANNEL = "justweird.trackingplatform/tracker"
        private const val EVENT_CHANNEL = "justweird.trackingplatform/tracker_events"

        private const val REQ_FOREGROUND_LOCATION = 4101
        private const val REQ_BACKGROUND_LOCATION = 4102
        private const val REQ_NOTIFICATIONS = 4103
        private const val REQ_BATTERY_OPT = 4104
        private const val REQ_APP_SETTINGS = 4105

        private val REQUEST_CODES = setOf(
            REQ_FOREGROUND_LOCATION,
            REQ_BACKGROUND_LOCATION,
            REQ_NOTIFICATIONS,
        )
    }
}
