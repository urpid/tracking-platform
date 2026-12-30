package justweird.trackingplatform

import android.Manifest
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.os.BatteryManager
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.SystemClock
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import com.google.android.gms.common.ConnectionResult
import com.google.android.gms.common.GoogleApiAvailability
import com.google.android.gms.location.FusedLocationProviderClient
import com.google.android.gms.location.LocationCallback
import com.google.android.gms.location.LocationRequest
import com.google.android.gms.location.LocationResult
import com.google.android.gms.location.LocationServices
import com.google.android.gms.location.Priority
import org.json.JSONObject
import java.util.concurrent.Executors
import kotlin.math.min
import kotlin.math.roundToLong

class TrackingForegroundService : Service() {
    private lateinit var configStore: TrackingConfigStore
    private lateinit var queueDb: TrackingQueueDatabase
    private lateinit var uploader: PositionUploader
    private lateinit var commandClient: DeviceCommandClient
    private lateinit var cellularSignalMonitor: CellularSignalMonitor

    private val ioExecutor = Executors.newSingleThreadExecutor()
    private val mainHandler = Handler(Looper.getMainLooper())

    private var activeConfig: TrackingConfig? = null
    private var activeToken: String? = null
    private var positionFilter: PositionFilter? = null

    @Volatile
    private var currentOperationMode: OperationMode = OperationMode.OFF

    @Volatile
    private var currentOperationRevision: String? = null

    private var currentRegisteredIntervalMs: Long = -1L
    private var currentScheduledUploadIntervalMs: Long = -1L
    private var lastDebugEnqueueFixMs: Long = 0L

    private var fusedClient: FusedLocationProviderClient? = null
    private var fusedCallback: LocationCallback? = null
    private var locationManager: LocationManager? = null
    private var legacyListener: LocationListener? = null
    private var isLocationRegistered = false

    private val stationaryTickRunnable = object : Runnable {
        override fun run() {
            val filter = positionFilter
            val config = activeConfig
            if (filter != null && config != null) {
                val transitioned = filter.checkStationaryTimeout(System.currentTimeMillis())
                reconfigureLocationIntervalIfNeeded()
                if (transitioned) {
                    TrackingStatusBus.update { it.copy(motionState = filter.motionState.wireName) }
                    updateNotification()
                }
            }
            scheduleHeartbeatPollIfIdle()
            if (isLocationRegistered) {
                mainHandler.postDelayed(this, STATIONARY_TICK_MS)
            }
        }
    }

    private val uploadFlushRunnable = object : Runnable {
        override fun run() {
            scheduleUploadTick()
            if (isLocationRegistered) {
                val nextDelayMs = (activeConfig?.uploadIntervalSeconds?.times(1_000L) ?: DEFAULT_UPLOAD_INTERVAL_MS)
                    .coerceAtLeast(1_000L)
                currentScheduledUploadIntervalMs = nextDelayMs
                mainHandler.postDelayed(this, nextDelayMs)
            }
        }
    }

    override fun onCreate() {
        super.onCreate()
        configStore = TrackingConfigStore(this)
        queueDb = TrackingQueueDatabase.getInstance(this)
        val transport = UrlConnectionHttpTransport(AndroidCommandSync.buildUserAgent(this))
        uploader = PositionUploader(queueDb, transport)
        commandClient = DeviceCommandClient(transport)
        cellularSignalMonitor = CellularSignalMonitor(this)
        ensureNotificationChannels(this)
    }

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            ACTION_STOP -> {
                handleStopRequest()
                return START_NOT_STICKY
            }

            ACTION_FLUSH_NOW -> {
                scheduleFlush(forceIgnoreBackoff = true, pollIfIdle = true)
                return START_STICKY
            }

            ACTION_UPDATE_CONFIG -> {
                reloadConfigAndReconfigure()
                return START_STICKY
            }

            ACTION_UPDATE_LANGUAGE -> {
                ensureNotificationChannels(this)
                updateNotification()
                return START_STICKY
            }

            else -> {
                startOrResumeTracking()
                return START_STICKY
            }
        }
    }

    override fun onDestroy() {
        mainHandler.removeCallbacksAndMessages(null)
        currentScheduledUploadIntervalMs = -1L
        unregisterLocationUpdates()
        cellularSignalMonitor.shutdown()
        ioExecutor.shutdownNow()
        TrackingStatusBus.update { it.copy(isRunning = false) }
        super.onDestroy()
    }

    private fun startOrResumeTracking() {
        val config = configStore.loadConfig()
        val token = configStore.loadToken()
        if (config == null || token.isNullOrBlank()) {
            if (hasLocationPermission(this)) {
                promoteToForeground(buildStatusNotification(0))
            }
            stopSelfCleanly(disablePersistence = true, error = "missing_configuration")
            return
        }
        if (!hasLocationPermission(this)) {
            stopSelfCleanly(disablePersistence = false, error = "missing_permission")
            return
        }

        configStore.setTrackingFlags(trackingEnabled = true, pausedAfterBoot = false)
        activeConfig = config
        activeToken = token
        currentOperationMode = configStore.loadOperationMode(config.profileId)
        currentOperationRevision = configStore.loadOperationModeRevision(config.profileId)

        if (positionFilter == null) {
            positionFilter = PositionFilter(
                settings = config.toFilterSettings(),
                sessionStartElapsedNanos = SystemClock.elapsedRealtimeNanos(),
            )
        } else {
            positionFilter?.updateSettings(config.toFilterSettings())
        }

        cancelBootPausedNotification(this)
        if (!promoteToForeground(buildStatusNotification(queueDb.count(config.profileId)))) {
            stopSelfCleanly(disablePersistence = false, error = "foreground_service_denied")
            return
        }

        if (!isLocationRegistered) {
            cellularSignalMonitor.start()
            registerLocationUpdates(computeDesiredIntervalMs(config))
            mainHandler.removeCallbacks(stationaryTickRunnable)
            mainHandler.postDelayed(stationaryTickRunnable, STATIONARY_TICK_MS)
            rescheduleUploadTimerIfNeeded(forceRestart = true)
        } else {
            reconfigureLocationIntervalIfNeeded()
            rescheduleUploadTimerIfNeeded(forceRestart = false)
        }

        val voltage = readBatteryVoltageVolts()
        val signalDbm = cellularSignalMonitor.readSignalDbm()
        TrackingStatusBus.update {
            it.copy(
                isRunning = true,
                isPausedAfterBoot = false,
                activeProfileId = config.profileId,
                activeProfileName = config.profileName,
                batteryVoltage = voltage ?: it.batteryVoltage,
                signalDbm = signalDbm,
                queuedCount = queueDb.count(config.profileId),
                motionState = positionFilter?.motionState?.wireName ?: MotionState.MOVING.wireName,
                operationMode = currentOperationMode.wireName,
                operationModeRevision = currentOperationRevision,
                lastUploadError = if (it.lastUploadError == "missing_permission") null else it.lastUploadError,
            )
        }
        scheduleFlush(forceIgnoreBackoff = false, pollIfIdle = false)
    }

    private fun reloadConfigAndReconfigure() {
        val config = configStore.loadConfig()
        val token = configStore.loadToken()
        if (config == null || token.isNullOrBlank()) {
            handleStopRequest()
            return
        }
        activeConfig = config
        activeToken = token
        currentOperationMode = configStore.loadOperationMode(config.profileId)
        currentOperationRevision = configStore.loadOperationModeRevision(config.profileId)
        positionFilter?.updateSettings(config.toFilterSettings())

        if (isLocationRegistered) {
            reconfigureLocationIntervalIfNeeded()
            rescheduleUploadTimerIfNeeded(forceRestart = false)
            updateNotification()
        } else {
            startOrResumeTracking()
            return
        }

        TrackingStatusBus.update {
            it.copy(
                activeProfileId = config.profileId,
                activeProfileName = config.profileName,
                motionState = positionFilter?.motionState?.wireName ?: MotionState.MOVING.wireName,
                operationMode = currentOperationMode.wireName,
                operationModeRevision = currentOperationRevision,
            )
        }
    }

    private fun handleStopRequest() {
        stopSelfCleanly(disablePersistence = true, error = null)
    }

    private fun stopSelfCleanly(disablePersistence: Boolean, error: String?) {
        if (disablePersistence) {
            configStore.setTrackingFlags(trackingEnabled = false, pausedAfterBoot = false)
        }
        mainHandler.removeCallbacks(stationaryTickRunnable)
        mainHandler.removeCallbacks(uploadFlushRunnable)
        currentScheduledUploadIntervalMs = -1L
        unregisterLocationUpdates()
        cellularSignalMonitor.stop()
        val activeId = activeConfig?.profileId ?: configStore.loadConfig()?.profileId.orEmpty()
        TrackingStatusBus.update {
            it.copy(
                isRunning = false,
                isPausedAfterBoot = configStore.isPausedAfterBoot(),
                queuedCount = queueDb.count(activeId),
                lastUploadError = error ?: it.lastUploadError,
            )
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.N) {
            stopForeground(STOP_FOREGROUND_REMOVE)
        } else {
            @Suppress("DEPRECATION")
            stopForeground(true)
        }
        stopSelf()
    }

    private fun promoteToForeground(notification: Notification): Boolean {
        return try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                startForeground(
                    NOTIFICATION_ID_ACTIVE,
                    notification,
                    ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION,
                )
            } else {
                startForeground(NOTIFICATION_ID_ACTIVE, notification)
            }
            true
        } catch (_: Exception) {
            false
        } catch (_: LinkageError) {
            false
        }
    }

    private fun computeDesiredIntervalMs(config: TrackingConfig): Long {
        val activeMs = config.intervalSeconds * 1_000L
        if (currentOperationMode == OperationMode.DEBUG_AWAKE) {
            return activeMs
        }
        val filter = positionFilter
        val watchActive = filter?.isWatchActive(System.currentTimeMillis()) == true
        return if (filter != null && filter.motionState == MotionState.STATIONARY && !watchActive) {
            STATIONARY_INTERVAL_MS
        } else {
            activeMs
        }
    }

    private fun rescheduleUploadTimerIfNeeded(forceRestart: Boolean = false) {
        val config = activeConfig ?: return
        val desiredMs = (config.uploadIntervalSeconds * 1_000L).coerceAtLeast(1_000L)
        if (!forceRestart && desiredMs == currentScheduledUploadIntervalMs) return
        mainHandler.removeCallbacks(uploadFlushRunnable)
        currentScheduledUploadIntervalMs = desiredMs
        if (isLocationRegistered) {
            mainHandler.postDelayed(uploadFlushRunnable, desiredMs)
        }
    }

    private fun reconfigureLocationIntervalIfNeeded() {
        val config = activeConfig ?: return
        if (!isLocationRegistered) return
        val desiredMs = computeDesiredIntervalMs(config)
        if (desiredMs == currentRegisteredIntervalMs) return
        unregisterLocationUpdates()
        registerLocationUpdates(desiredMs)
    }

    private fun registerLocationUpdates(intervalMs: Long) {
        if (isGooglePlayServicesAvailable() && tryRegisterFused(intervalMs)) {
            isLocationRegistered = true
            currentRegisteredIntervalMs = intervalMs
            TrackingStatusBus.update { it.copy(locationProvider = "fused") }
            return
        }
        if (tryRegisterLocationManager(intervalMs)) {
            isLocationRegistered = true
            currentRegisteredIntervalMs = intervalMs
            TrackingStatusBus.update { it.copy(locationProvider = "gps") }
            return
        }
        currentRegisteredIntervalMs = -1L
        stopSelfCleanly(disablePersistence = false, error = "location_provider_unavailable")
    }

    private fun isGooglePlayServicesAvailable(): Boolean {
        return try {
            GoogleApiAvailability.getInstance().isGooglePlayServicesAvailable(this) == ConnectionResult.SUCCESS
        } catch (_: Exception) {
            false
        }
    }

    @Suppress("MissingPermission")
    private fun tryRegisterFused(intervalMs: Long): Boolean {
        return try {
            val client = LocationServices.getFusedLocationProviderClient(this)
            val minIntervalMs = min(intervalMs, 5_000L)
            val request = LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, intervalMs)
                .setWaitForAccurateLocation(false)
                .setMinUpdateIntervalMillis(minIntervalMs)
                .setMaxUpdateDelayMillis(intervalMs)
                .setMaxUpdateAgeMillis(15_000L)
                .setMinUpdateDistanceMeters(0f)
                .build()

            val callback = object : LocationCallback() {
                override fun onLocationResult(result: LocationResult) {
                    for (loc in result.locations) {
                        handleIncomingLocation(loc, "fused")
                    }
                }
            }
            client.requestLocationUpdates(request, callback, Looper.getMainLooper())
            fusedClient = client
            fusedCallback = callback
            true
        } catch (_: SecurityException) {
            false
        } catch (_: Exception) {
            false
        }
    }

    @Suppress("MissingPermission")
    private fun tryRegisterLocationManager(intervalMs: Long): Boolean {
        return try {
            val manager = getSystemService(Context.LOCATION_SERVICE) as LocationManager
            val provider = when {
                manager.isProviderEnabled(LocationManager.GPS_PROVIDER) -> LocationManager.GPS_PROVIDER
                manager.allProviders.contains(LocationManager.GPS_PROVIDER) -> LocationManager.GPS_PROVIDER
                else -> return false
            }
            val listener = object : LocationListener {
                override fun onLocationChanged(location: Location) {
                    handleIncomingLocation(location, "gps")
                }

                @Deprecated("Deprecated in API 29")
                override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) {}
                override fun onProviderEnabled(provider: String) {}
                override fun onProviderDisabled(provider: String) {}
            }
            manager.requestLocationUpdates(provider, intervalMs, 0f, listener, Looper.getMainLooper())
            locationManager = manager
            legacyListener = listener
            true
        } catch (_: Exception) {
            false
        }
    }

    private fun unregisterLocationUpdates() {
        val callback = fusedCallback
        val client = fusedClient
        if (callback != null && client != null) {
            try {
                client.removeLocationUpdates(callback)
            } catch (_: Exception) {
            }
        }
        fusedCallback = null
        fusedClient = null

        val listener = legacyListener
        val manager = locationManager
        if (listener != null && manager != null) {
            try {
                manager.removeUpdates(listener)
            } catch (_: Exception) {
            }
        }
        legacyListener = null
        locationManager = null
        isLocationRegistered = false
        currentRegisteredIntervalMs = -1L
    }

    private fun buildDebugTelemetryJson(
        mode: OperationMode,
        motionState: MotionState,
        sample: LocationSample,
        sourceName: String,
        accepted: Boolean,
        rejectReason: String?,
    ): String {
        return JSONObject().apply {
            put("operation_mode", mode.wireName)
            put("motion_state", motionState.wireName)
            put("filter_decision", if (accepted) "keep" else "exclude")
            if (rejectReason != null) {
                put("filter_reason", rejectReason)
            }
            if (sample.accuracyMeters.isFinite()) {
                put("accuracy_m", (sample.accuracyMeters.toDouble() * 100.0).roundToLong() / 100.0)
            }
            val speed = sample.speedMps
            if (speed != null && speed.isFinite()) {
                put("speed_mps", (speed.toDouble() * 100.0).roundToLong() / 100.0)
            }
            put("provider", sourceName)
        }.toString()
    }

    private fun hasValidDebugCoordinates(sample: LocationSample): Boolean {
        if (!sample.latitude.isFinite() || !sample.longitude.isFinite()) return false
        if (sample.latitude !in -90.0..90.0 || sample.longitude !in -180.0..180.0) return false
        if (sample.latitude == 0.0 && sample.longitude == 0.0) return false
        return sample.fixTimeMs >= MIN_VALID_DEBUG_EPOCH_MS
    }

    private fun handleIncomingLocation(location: Location, sourceName: String) {
        val filter = positionFilter ?: return
        val speedMps = if (location.hasSpeed()) location.speed else null
        val sample = LocationSample(
            latitude = location.latitude,
            longitude = location.longitude,
            accuracyMeters = if (location.hasAccuracy()) location.accuracy else 9999f,
            speedMps = speedMps,
            fixTimeMs = location.time,
            elapsedRealtimeNanos = location.elapsedRealtimeNanos,
            provider = location.provider ?: sourceName,
        )
        val decision = filter.evaluate(sample, SystemClock.elapsedRealtimeNanos())
        reconfigureLocationIntervalIfNeeded()

        val voltage = readBatteryVoltageVolts()
        val signalDbm = cellularSignalMonitor.readSignalDbm()
        val mode = currentOperationMode
        val isDebugMode = mode.isDebug
        val config = activeConfig ?: configStore.loadConfig()
        val profileId = config?.profileId.orEmpty()

        when (decision) {
            is FilterDecision.Reject -> {
                val enqueueDebugOnly = isDebugMode &&
                    config != null &&
                    hasValidDebugCoordinates(sample) &&
                    (sample.fixTimeMs - lastDebugEnqueueFixMs) >= maxOf(1_000L, computeDesiredIntervalMs(config) - 1_000L)

                if (enqueueDebugOnly) {
                    lastDebugEnqueueFixMs = sample.fixTimeMs
                    val debugJson = buildDebugTelemetryJson(
                        mode = mode,
                        motionState = filter.motionState,
                        sample = sample,
                        sourceName = sourceName,
                        accepted = false,
                        rejectReason = decision.reason,
                    )
                    ioExecutor.execute {
                        queueDb.enqueue(
                            QueuedPositionInput(
                                profileId = profileId,
                                timestampUtc = TimestampFormatter.formatUtcMillis(sample.fixTimeMs),
                                latitude = sample.latitude,
                                longitude = sample.longitude,
                                accuracyMeters = sample.accuracyMeters,
                                speedMps = sample.speedMps,
                                trackerVoltage = voltage,
                                createdAtMs = System.currentTimeMillis(),
                                debugTelemetryJson = debugJson,
                                isDebugOnly = true,
                                filterStatus = QueueRecordStatus.FILTER_EXCLUDE,
                                filterReason = decision.reason,
                                sendStatus = QueueRecordStatus.SEND_PENDING,
                                signalDbm = signalDbm,
                            ),
                        )
                        val qCount = queueDb.count(profileId)
                        TrackingStatusBus.update {
                            it.copy(
                                filteredCount = it.filteredCount + 1,
                                batteryVoltage = voltage ?: it.batteryVoltage,
                                signalDbm = signalDbm,
                                queuedCount = qCount,
                                motionState = filter.motionState.wireName,
                                locationProvider = sourceName,
                            )
                        }
                        updateNotification()
                    }
                } else if (sample.latitude.isFinite() &&
                    sample.longitude.isFinite() &&
                    sample.fixTimeMs >= MIN_VALID_DEBUG_EPOCH_MS
                ) {
                    ioExecutor.execute {
                        queueDb.enqueue(
                            QueuedPositionInput(
                                profileId = profileId,
                                timestampUtc = TimestampFormatter.formatUtcMillis(sample.fixTimeMs),
                                latitude = sample.latitude,
                                longitude = sample.longitude,
                                accuracyMeters = sample.accuracyMeters,
                                speedMps = sample.speedMps,
                                trackerVoltage = voltage,
                                createdAtMs = System.currentTimeMillis(),
                                isDebugOnly = false,
                                filterStatus = QueueRecordStatus.FILTER_EXCLUDE,
                                filterReason = decision.reason,
                                sendStatus = QueueRecordStatus.SEND_NOT_QUEUED,
                                signalDbm = signalDbm,
                            ),
                        )
                        TrackingStatusBus.update {
                            it.copy(
                                filteredCount = it.filteredCount + 1,
                                batteryVoltage = voltage ?: it.batteryVoltage,
                                signalDbm = signalDbm,
                                motionState = filter.motionState.wireName,
                                locationProvider = sourceName,
                            )
                        }
                        updateNotification()
                    }
                } else {
                    TrackingStatusBus.update {
                        it.copy(
                            filteredCount = it.filteredCount + 1,
                            batteryVoltage = voltage ?: it.batteryVoltage,
                            signalDbm = signalDbm,
                            motionState = filter.motionState.wireName,
                            locationProvider = sourceName,
                        )
                    }
                    updateNotification()
                }
            }

            is FilterDecision.Accept -> {
                val samplesToStore = decision.allSamples
                val primarySample = decision.sample
                if (isDebugMode) {
                    lastDebugEnqueueFixMs = primarySample.fixTimeMs
                }
                val createdAtBaseMs = System.currentTimeMillis()
                ioExecutor.execute {
                    var insertedCount = 0
                    for (entry in samplesToStore) {
                        val debugJson = if (isDebugMode) {
                            buildDebugTelemetryJson(
                                mode = mode,
                                motionState = decision.motionState,
                                sample = entry,
                                sourceName = sourceName,
                                accepted = true,
                                rejectReason = null,
                            )
                        } else {
                            null
                        }
                        val stored = queueDb.promoteOrEnqueue(
                            QueuedPositionInput(
                                profileId = profileId,
                                timestampUtc = TimestampFormatter.formatUtcMillis(entry.fixTimeMs),
                                latitude = entry.latitude,
                                longitude = entry.longitude,
                                accuracyMeters = entry.accuracyMeters,
                                speedMps = entry.speedMps,
                                trackerVoltage = voltage,
                                createdAtMs = createdAtBaseMs,
                                debugTelemetryJson = debugJson,
                                isDebugOnly = false,
                                filterStatus = QueueRecordStatus.FILTER_KEEP,
                                filterReason = null,
                                sendStatus = QueueRecordStatus.SEND_PENDING,
                                signalDbm = signalDbm,
                            ),
                        )
                        if (stored) {
                            insertedCount++
                        }
                    }
                    val qCount = queueDb.count(profileId)
                    TrackingStatusBus.update {
                        it.copy(
                            lastFixTimeMs = primarySample.fixTimeMs,
                            lastAccuracyMeters = primarySample.accuracyMeters.toDouble(),
                            lastSpeedMps = primarySample.speedMps?.toDouble(),
                            batteryVoltage = voltage ?: it.batteryVoltage,
                            signalDbm = signalDbm,
                            queuedCount = qCount,
                            acceptedCount = it.acceptedCount + insertedCount,
                            motionState = decision.motionState.wireName,
                            locationProvider = sourceName,
                        )
                    }
                    updateNotification()
                }
            }
        }
    }

    private fun scheduleUploadTick() {
        if (ioExecutor.isShutdown) return
        ioExecutor.execute {
            val config = activeConfig ?: configStore.loadConfig() ?: return@execute
            val token = activeToken ?: configStore.loadToken() ?: return@execute
            AndroidCommandSync.retryPendingResult(
                configStore = configStore,
                commandClient = commandClient,
                serverUrl = config.serverUrl,
                deviceToken = token,
                profileId = config.profileId,
            )
            if (queueDb.count(config.profileId) > 0) {
                flushOnExecutor(forceIgnoreBackoff = false, pollIfIdle = false)
            }
        }
    }

    private fun scheduleHeartbeatPollIfIdle() {
        if (ioExecutor.isShutdown) return
        ioExecutor.execute {
            val config = activeConfig ?: configStore.loadConfig() ?: return@execute
            val token = activeToken ?: configStore.loadToken() ?: return@execute
            AndroidCommandSync.retryPendingResult(
                configStore = configStore,
                commandClient = commandClient,
                serverUrl = config.serverUrl,
                deviceToken = token,
                profileId = config.profileId,
            )
            if (queueDb.count(config.profileId) == 0 && currentOperationMode == OperationMode.HEARTBEAT) {
                AndroidCommandSync.pollAndHandle(
                    context = this,
                    configStore = configStore,
                    commandClient = commandClient,
                    serverUrl = config.serverUrl,
                    deviceToken = token,
                    profileId = config.profileId,
                    onModeApplied = ::onOperationModeChangedFromBackend,
                )
            }
        }
    }

    private fun scheduleFlush(forceIgnoreBackoff: Boolean, pollIfIdle: Boolean) {
        if (ioExecutor.isShutdown) return
        ioExecutor.execute {
            flushOnExecutor(forceIgnoreBackoff = forceIgnoreBackoff, pollIfIdle = pollIfIdle)
        }
    }

    private fun onOperationModeChangedFromBackend(mode: OperationMode, revision: String) {
        currentOperationMode = mode
        currentOperationRevision = revision
        mainHandler.post {
            reconfigureLocationIntervalIfNeeded()
            updateNotification()
        }
    }

    private fun flushOnExecutor(forceIgnoreBackoff: Boolean, pollIfIdle: Boolean) {
        val config = activeConfig ?: configStore.loadConfig() ?: return
        val token = activeToken ?: configStore.loadToken() ?: return

        AndroidCommandSync.retryPendingResult(
            configStore = configStore,
            commandClient = commandClient,
            serverUrl = config.serverUrl,
            deviceToken = token,
            profileId = config.profileId,
        )

        val nowMs = System.currentTimeMillis()
        val currentNextRetry = TrackingStatusBus.getSnapshot(this).nextRetryAtMs

        val summary = uploader.flushAll(
            serverUrl = config.serverUrl,
            deviceToken = token,
            nowMs = nowMs,
            profileId = config.profileId,
            forceIgnoreBackoff = forceIgnoreBackoff,
            currentNextRetryAtMs = currentNextRetry,
            onCommandReceived = { cmd ->
                AndroidCommandSync.handleCommand(
                    context = this,
                    configStore = configStore,
                    commandClient = commandClient,
                    serverUrl = config.serverUrl,
                    deviceToken = token,
                    profileId = config.profileId,
                    command = cmd,
                    onModeApplied = ::onOperationModeChangedFromBackend,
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

        if (pollIfIdle && summary.deliveredCommand == null && summary.lastError == null) {
            val pollOutcome = AndroidCommandSync.pollAndHandle(
                context = this,
                configStore = configStore,
                commandClient = commandClient,
                serverUrl = config.serverUrl,
                deviceToken = token,
                profileId = config.profileId,
                onModeApplied = ::onOperationModeChangedFromBackend,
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
        updateNotification()
    }

    private fun readBatteryVoltageVolts(): Double? {
        return try {
            val batteryIntent = registerReceiver(null, IntentFilter(Intent.ACTION_BATTERY_CHANGED))
            val mv = batteryIntent?.getIntExtra(BatteryManager.EXTRA_VOLTAGE, -1) ?: -1
            if (mv <= 0) null else ((mv / 1000.0) * 100.0).roundToLong() / 100.0
        } catch (_: Exception) {
            null
        }
    }

    private fun updateNotification() {
        val config = activeConfig ?: return
        try {
            val manager = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            manager.notify(NOTIFICATION_ID_ACTIVE, buildStatusNotification(queueDb.count(config.profileId)))
        } catch (_: Exception) {
            // Ignorieren, falls das System die Benachrichtigung vorübergehend ablehnt
        }
    }

    private fun buildStatusNotification(queuedCount: Int): Notification {
        val openIntent = Intent(this, MainActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
        }
        val openPending = PendingIntent.getActivity(
            this,
            100,
            openIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )

        val stopIntent = Intent(this, TrackingForegroundService::class.java).apply {
            action = ACTION_STOP
        }
        val stopPending = PendingIntent.getService(
            this,
            101,
            stopIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )

        val german = NativeNotificationStrings.isGerman(this)
        val statusText = NativeNotificationStrings.statusText(
            german = german,
            stationary = positionFilter?.motionState == MotionState.STATIONARY,
            mode = currentOperationMode,
            queuedCount = queuedCount,
        )

        return NotificationCompat.Builder(this, CHANNEL_ACTIVE_ID)
            .setSmallIcon(android.R.drawable.ic_menu_mylocation)
            .setContentTitle(NativeNotificationStrings.activeTitle(german))
            .setContentText(statusText)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setContentIntent(openPending)
            .addAction(android.R.drawable.ic_media_pause, NativeNotificationStrings.stopActionLabel(german), stopPending)
            .build()
    }

    private fun TrackingConfig.toFilterSettings(): FilterSettings = FilterSettings(
        intervalSeconds = intervalSeconds,
        maxAccuracyMeters = maxAccuracyMeters,
        warmupSeconds = warmupSeconds,
    )

    companion object {
        const val ACTION_START = "justweird.trackingplatform.action.START"
        const val ACTION_STOP = "justweird.trackingplatform.action.STOP"
        const val ACTION_UPDATE_CONFIG = "justweird.trackingplatform.action.UPDATE_CONFIG"
        const val ACTION_UPDATE_LANGUAGE = "justweird.trackingplatform.action.UPDATE_LANGUAGE"
        const val ACTION_FLUSH_NOW = "justweird.trackingplatform.action.FLUSH_NOW"

        const val EXTRA_FROM_BOOT_NOTIFICATION = "from_boot_notification"

        const val CHANNEL_ACTIVE_ID = "tracking_active"
        const val CHANNEL_ALERTS_ID = "tracking_alerts"
        private const val NOTIFICATION_ID_ACTIVE = 2001
        const val NOTIFICATION_ID_BOOT_PAUSED = 2002
        private const val STATIONARY_TICK_MS = 30_000L
        private const val DEFAULT_UPLOAD_INTERVAL_MS = 30_000L
        private const val STATIONARY_INTERVAL_MS = 30_000L
        private const val MIN_VALID_DEBUG_EPOCH_MS = 946_684_800_000L

        fun hasLocationPermission(context: Context): Boolean {
            return ContextCompat.checkSelfPermission(
                context,
                Manifest.permission.ACCESS_FINE_LOCATION,
            ) == PackageManager.PERMISSION_GRANTED
        }

        fun hasBackgroundLocationPermission(context: Context): Boolean {
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) return true
            return ContextCompat.checkSelfPermission(
                context,
                Manifest.permission.ACCESS_BACKGROUND_LOCATION,
            ) == PackageManager.PERMISSION_GRANTED
        }

        fun ensureNotificationChannels(context: Context) {
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
            val manager = context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            val german = NativeNotificationStrings.isGerman(context)

            val activeChannel = NotificationChannel(
                CHANNEL_ACTIVE_ID,
                NativeNotificationStrings.activeChannelName(german),
                NotificationManager.IMPORTANCE_LOW,
            ).apply {
                description = NativeNotificationStrings.activeChannelDescription(german)
            }
            val alertsChannel = NotificationChannel(
                CHANNEL_ALERTS_ID,
                NativeNotificationStrings.alertsChannelName(german),
                NotificationManager.IMPORTANCE_DEFAULT,
            ).apply {
                description = NativeNotificationStrings.alertsChannelDescription(german)
            }
            manager.createNotificationChannel(activeChannel)
            manager.createNotificationChannel(alertsChannel)
        }

        fun showBootPausedNotification(context: Context) {
            ensureNotificationChannels(context)
            val german = NativeNotificationStrings.isGerman(context)
            val intent = Intent(context, MainActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
                putExtra(EXTRA_FROM_BOOT_NOTIFICATION, true)
            }
            val pending = PendingIntent.getActivity(
                context,
                102,
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            )
            val notification = NotificationCompat.Builder(context, CHANNEL_ALERTS_ID)
                .setSmallIcon(android.R.drawable.ic_menu_mylocation)
                .setContentTitle(NativeNotificationStrings.bootPausedTitle(german))
                .setContentText(NativeNotificationStrings.bootPausedText(german))
                .setAutoCancel(true)
                .setContentIntent(pending)
                .build()
            val manager = context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            manager.notify(NOTIFICATION_ID_BOOT_PAUSED, notification)
        }

        fun cancelBootPausedNotification(context: Context) {
            val manager = context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            manager.cancel(NOTIFICATION_ID_BOOT_PAUSED)
        }
    }
}
