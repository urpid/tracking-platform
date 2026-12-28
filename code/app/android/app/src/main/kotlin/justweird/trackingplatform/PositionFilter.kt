package justweird.trackingplatform

import kotlin.math.abs
import kotlin.math.asin
import kotlin.math.cos
import kotlin.math.max
import kotlin.math.min
import kotlin.math.pow
import kotlin.math.sin
import kotlin.math.sqrt

data class LocationSample(
    val latitude: Double,
    val longitude: Double,
    val accuracyMeters: Float,
    val speedMps: Float?,
    val fixTimeMs: Long,
    val elapsedRealtimeNanos: Long,
    val provider: String,
)

enum class MotionState(val wireName: String) {
    MOVING("moving"),
    STATIONARY("stationary"),
}

data class FilterSettings(
    val intervalSeconds: Int = 2,
    val maxAccuracyMeters: Int = 40,
    val warmupSeconds: Int = 10,
    val maxFixAgeMs: Long = 15_000L,
    val stationaryEnterSeconds: Int = 212,
    val stationaryExitRadiusMeters: Double = 50.0,
    val stationaryExitConfirmCount: Int = 2,
    val stationaryExitSpeedMps: Float = 1.5f,
)

sealed class FilterDecision {
    data class Accept(
        val sample: LocationSample,
        val motionState: MotionState = MotionState.MOVING,
        val backfillSamples: List<LocationSample> = emptyList(),
    ) : FilterDecision() {
        val allSamples: List<LocationSample>
            get() = if (backfillSamples.isEmpty()) listOf(sample) else backfillSamples + sample
    }

    data class Reject(
        val reason: String,
        val motionState: MotionState = MotionState.MOVING,
        val sample: LocationSample? = null,
    ) : FilterDecision()
}

/**
 * Filtert Roh-GNSS-Fixes anhand von Alter (elapsedRealtimeNanos), Kaltstart-Warmup,
 * Genauigkeitsgrenze, Mindest-Zeitabstand (sampleMs) sowie einer an den H707-Tracker
 * angelehnten Stillstands-/Anker-/Backfill-Zustandsmaschine (UNKNOWN -> STATIONARY <-> MOVING).
 */
class PositionFilter(
    private var settings: FilterSettings,
    private val sessionStartElapsedNanos: Long,
) {
    private enum class InternalState {
        UNKNOWN,
        STATIONARY,
        MOVING,
    }

    private data class AnchorPoint(
        val fixTimeMs: Long,
        val latitude: Double,
        val longitude: Double,
        val accuracyMeters: Float,
    )

    private data class AnchorResult(
        val latitude: Double,
        val longitude: Double,
        val sigmaMeters: Double,
    )

    private var internalState: InternalState = InternalState.UNKNOWN

    var motionState: MotionState = MotionState.MOVING
        private set

    var isExitCandidateActive: Boolean = false
        private set

    private var lastEmittedSample: LocationSample? = null
    private var pendingWarmupSample: LocationSample? = null

    private val anchorRing = ArrayList<AnchorPoint>(ANCHOR_RING_MAX)
    private var anchorLat: Double? = null
    private var anchorLon: Double? = null
    private var anchorSigmaMeters: Double = MIN_ANCHOR_SIGMA_METERS
    private var lastAnchorAdmitTimeMs: Long = Long.MIN_VALUE
    private var lastNearAnchorFixTimeMs: Long? = null
    private var initialAnchorTimeMs: Long? = null

    private val departureBuffer = ArrayList<LocationSample>()
    private var watchUntilFixTimeMs: Long = Long.MIN_VALUE

    private val dwellRing = ArrayList<AnchorPoint>(ANCHOR_RING_MAX)
    private var dwellLat: Double? = null
    private var dwellLon: Double? = null
    private var dwellStartFixTimeMs: Long? = null

    fun updateSettings(newSettings: FilterSettings) {
        settings = newSettings
    }

    fun isWatchActive(nowFixTimeMs: Long): Boolean {
        val active = internalState == InternalState.STATIONARY && nowFixTimeMs <= watchUntilFixTimeMs
        isExitCandidateActive = active
        return active
    }

    /**
     * Wechselt nach längerer Bewegungslosigkeit zeitgesteuert in STATIONARY,
     * auch wenn der Location-Provider im Stand keine neuen Fixes liefert.
     */
    fun checkStationaryTimeout(nowFixTimeMs: Long): Boolean {
        if (internalState == InternalState.STATIONARY) {
            isWatchActive(nowFixTimeMs)
            return false
        }
        val enterSeconds = settings.stationaryEnterSeconds
        if (enterSeconds <= 0) return false
        val enterMs = enterSeconds * 1_000L

        if (internalState == InternalState.MOVING) {
            val startMs = dwellStartFixTimeMs ?: return false
            if ((nowFixTimeMs - startMs) < enterMs) return false
            enterStationaryFromRing(dwellRing, nowFixTimeMs)
            return true
        }

        // InternalState.UNKNOWN
        val initMs = initialAnchorTimeMs ?: return false
        if (anchorLat == null || (nowFixTimeMs - initMs) < enterMs) return false
        enterStationaryFromRing(anchorRing, nowFixTimeMs)
        return true
    }

    fun evaluate(sample: LocationSample, nowElapsedRealtimeNanos: Long): FilterDecision {
        if (!sample.latitude.isFinite() || !sample.longitude.isFinite()) {
            return FilterDecision.Reject("invalid_coordinates", motionState, sample)
        }
        if (sample.latitude !in -90.0..90.0 || sample.longitude !in -180.0..180.0) {
            return FilterDecision.Reject("coordinates_out_of_range", motionState, sample)
        }
        if (sample.latitude == 0.0 && sample.longitude == 0.0) {
            return FilterDecision.Reject("zero_coordinates", motionState, sample)
        }
        if (sample.fixTimeMs < MIN_VALID_EPOCH_MS) {
            return FilterDecision.Reject("invalid_timestamp", motionState, sample)
        }

        val ageNanos = nowElapsedRealtimeNanos - sample.elapsedRealtimeNanos
        if (ageNanos > settings.maxFixAgeMs * 1_000_000L) {
            return FilterDecision.Reject("stale_fix", motionState, sample)
        }

        if (!sample.accuracyMeters.isFinite() || sample.accuracyMeters <= 0f || sample.accuracyMeters > settings.maxAccuracyMeters) {
            // Pre-Wake Watch-Modus auch bei schlechter Genauigkeit aktivieren, wenn klarer Versatz + Speed vorliegt
            val aLat = anchorLat
            val aLon = anchorLon
            if (internalState == InternalState.STATIONARY &&
                aLat != null &&
                aLon != null &&
                sample.accuracyMeters.isFinite() &&
                sample.accuracyMeters > 0f
            ) {
                val distBad = haversineMeters(aLat, aLon, sample.latitude, sample.longitude)
                val spd = sample.speedMps
                if (distBad >= settings.stationaryExitRadiusMeters &&
                    spd != null &&
                    spd.isFinite() &&
                    spd >= FAST_EXIT_SPEED_MPS
                ) {
                    activateWatchMode(sample.fixTimeMs)
                }
            }
            return FilterDecision.Reject("accuracy_too_low", motionState, sample)
        }

        val previousEmitted = lastEmittedSample
        if (previousEmitted != null && sample.fixTimeMs <= previousEmitted.fixTimeMs) {
            return FilterDecision.Reject("non_increasing_timestamp", motionState, sample)
        }

        // Initial-Fix + Kaltstart-Warmup (solange noch kein initialer Anker existiert)
        if (anchorLat == null || anchorLon == null) {
            val inWarmupWindow = settings.warmupSeconds > 0 &&
                (nowElapsedRealtimeNanos - sessionStartElapsedNanos) < settings.warmupSeconds * 1_000_000_000L
            if (inWarmupWindow) {
                val fastSettleLimit = min(settings.maxAccuracyMeters.toFloat(), 25.0f)
                if (sample.accuracyMeters <= fastSettleLimit) {
                    pendingWarmupSample = null
                    return initializeSessionAnchor(sample)
                }
                val prevPending = pendingWarmupSample
                if (prevPending != null && sample.fixTimeMs > prevPending.fixTimeMs) {
                    val clusterDistance = haversineMeters(
                        prevPending.latitude,
                        prevPending.longitude,
                        sample.latitude,
                        sample.longitude,
                    )
                    if (clusterDistance <= WARMUP_CONSISTENCY_METERS) {
                        pendingWarmupSample = null
                        return initializeSessionAnchor(sample)
                    }
                }
                pendingWarmupSample = sample
                return FilterDecision.Reject("warmup_converging", MotionState.MOVING, sample)
            }
            pendingWarmupSample = null
            return initializeSessionAnchor(sample)
        }

        return when (internalState) {
            InternalState.UNKNOWN -> evaluateUnknown(sample)
            InternalState.STATIONARY -> evaluateStationary(sample)
            InternalState.MOVING -> evaluateMoving(sample)
        }
    }

    private fun initializeSessionAnchor(sample: LocationSample): FilterDecision.Accept {
        internalState = InternalState.UNKNOWN
        motionState = MotionState.MOVING
        isExitCandidateActive = false
        anchorRing.clear()
        admitAnchorSample(sample, force = true)
        initialAnchorTimeMs = sample.fixTimeMs
        departureBuffer.clear()
        watchUntilFixTimeMs = Long.MIN_VALUE
        lastEmittedSample = sample
        return FilterDecision.Accept(sample, MotionState.MOVING)
    }

    private fun evaluateUnknown(sample: LocationSample): FilterDecision {
        val aLat = anchorLat!!
        val aLon = anchorLon!!
        val dAnc = haversineMeters(aLat, aLon, sample.latitude, sample.longitude)
        val coreR = max(12.0, min(25.0, sample.accuracyMeters.toDouble()))
        val lowSpeed = sample.speedMps == null || !sample.speedMps.isFinite() || sample.speedMps < 1.2f

        if (dAnc <= coreR && lowSpeed) {
            admitAnchorSample(sample)
            departureBuffer.clear()
            val initMs = initialAnchorTimeMs ?: sample.fixTimeMs
            if (settings.stationaryEnterSeconds > 0 &&
                (sample.fixTimeMs - initMs) >= settings.stationaryEnterSeconds * 1_000L
            ) {
                enterStationaryFromRing(anchorRing, sample.fixTimeMs)
                return FilterDecision.Reject("stationary_hold", MotionState.STATIONARY, sample)
            }
            return FilterDecision.Reject("stationary_dwell", MotionState.MOVING, sample)
        }

        appendToDepartureBuffer(sample, aLat, aLon, dAnc)

        if (checkDepartureConfirmation(sample, aLat, aLon, dAnc)) {
            return transitionToMovingWithBackfill(sample, fromStationary = false)
        }

        val initMs = initialAnchorTimeMs ?: sample.fixTimeMs
        if (settings.stationaryEnterSeconds > 0 &&
            (sample.fixTimeMs - initMs) >= settings.stationaryEnterSeconds * 1_000L
        ) {
            enterStationaryFromRing(anchorRing, sample.fixTimeMs)
            return FilterDecision.Reject("stationary_hold", MotionState.STATIONARY, sample)
        }
        return FilterDecision.Reject("stationary_exit_candidate", MotionState.MOVING, sample)
    }

    private fun evaluateStationary(sample: LocationSample): FilterDecision {
        val aLat = anchorLat!!
        val aLon = anchorLon!!
        val dAnc = haversineMeters(aLat, aLon, sample.latitude, sample.longitude)
        val coreR = max(15.0, min(25.0, anchorSigmaMeters * 2.5))

        val suspiciousDistance = dAnc >= max(WATCH_TRIGGER_MIN_METERS, sample.accuracyMeters * 1.2)
        val suspiciousSpeed = sample.speedMps != null &&
            sample.speedMps.isFinite() &&
            sample.speedMps >= WATCH_TRIGGER_SPEED_MPS
        if (suspiciousDistance || suspiciousSpeed) {
            activateWatchMode(sample.fixTimeMs)
        }

        val lowSpeed = sample.speedMps == null || !sample.speedMps.isFinite() || sample.speedMps < 1.5f
        if (dAnc <= coreR && lowSpeed) {
            admitAnchorSample(sample)
            if (sample.fixTimeMs > watchUntilFixTimeMs) {
                isExitCandidateActive = false
                departureBuffer.clear()
            } else {
                isExitCandidateActive = true
            }
            return FilterDecision.Reject("stationary_hold", MotionState.STATIONARY, sample)
        }

        appendToDepartureBuffer(sample, aLat, aLon, dAnc)

        if (checkDepartureConfirmation(sample, aLat, aLon, dAnc)) {
            return transitionToMovingWithBackfill(sample, fromStationary = true)
        }

        isExitCandidateActive = sample.fixTimeMs <= watchUntilFixTimeMs
        return FilterDecision.Reject("stationary_exit_candidate", MotionState.STATIONARY, sample)
    }

    private fun evaluateMoving(sample: LocationSample): FilterDecision {
        if (dwellLat == null || dwellLon == null) {
            resetDwellCluster(sample)
            if (isIntervalTooShort(sample.fixTimeMs)) {
                return FilterDecision.Reject("interval_too_short", MotionState.MOVING, sample)
            }
            lastEmittedSample = sample
            return FilterDecision.Accept(sample, MotionState.MOVING)
        }

        val curDwellLat = dwellLat!!
        val curDwellLon = dwellLon!!
        val dDwell = haversineMeters(curDwellLat, curDwellLon, sample.latitude, sample.longitude)
        val effMoveResetR = max(18.0, sample.accuracyMeters * 1.3)
        val speedValid = sample.speedMps != null && sample.speedMps.isFinite()
        val isMovingAway = (dDwell >= effMoveResetR) ||
            (speedValid && sample.speedMps!! >= 1.5f && dDwell >= max(10.0, sample.accuracyMeters * 0.8))

        if (isMovingAway) {
            resetDwellCluster(sample)
            if (isIntervalTooShort(sample.fixTimeMs)) {
                return FilterDecision.Reject("interval_too_short", MotionState.MOVING, sample)
            }
            lastEmittedSample = sample
            return FilterDecision.Accept(sample, MotionState.MOVING)
        }

        // Innerhalb lokalem Halte-Cluster
        val goodAccLimit = min(settings.maxAccuracyMeters.toFloat(), ANCHOR_GOOD_ACC_LIMIT)
        if (sample.accuracyMeters <= goodAccLimit || dwellRing.size < 3) {
            dwellRing.add(AnchorPoint(sample.fixTimeMs, sample.latitude, sample.longitude, sample.accuracyMeters))
            if (dwellRing.size > ANCHOR_RING_MAX) {
                dwellRing.removeAt(0)
            }
            val med = recomputeMedian(dwellRing)
            dwellLat = med.latitude
            dwellLon = med.longitude
        }

        val startMs = dwellStartFixTimeMs ?: sample.fixTimeMs
        val dwellElapsedMs = sample.fixTimeMs - startMs
        if (settings.stationaryEnterSeconds > 0 && dwellElapsedMs >= settings.stationaryEnterSeconds * 1_000L) {
            enterStationaryFromRing(dwellRing, sample.fixTimeMs)
            val finalAnchorLat = anchorLat!!
            val finalAnchorLon = anchorLon!!
            val prev = lastEmittedSample
            val distFromLast = if (prev != null) {
                haversineMeters(prev.latitude, prev.longitude, finalAnchorLat, finalAnchorLon)
            } else {
                Double.MAX_VALUE
            }
            if (prev == null || distFromLast >= FINAL_ANCHOR_MIN_DISTANCE_METERS) {
                val candidateTimeMs = startMs + 1_000L
                val endTimeMs = when {
                    prev == null -> min(candidateTimeMs, sample.fixTimeMs)
                    candidateTimeMs > prev.fixTimeMs && candidateTimeMs <= sample.fixTimeMs -> candidateTimeMs
                    else -> sample.fixTimeMs
                }
                val endAnchor = LocationSample(
                    latitude = finalAnchorLat,
                    longitude = finalAnchorLon,
                    accuracyMeters = anchorSigmaMeters.toFloat(),
                    speedMps = 0f,
                    fixTimeMs = endTimeMs,
                    elapsedRealtimeNanos = sample.elapsedRealtimeNanos,
                    provider = sample.provider,
                )
                lastEmittedSample = endAnchor
                return FilterDecision.Accept(endAnchor, MotionState.STATIONARY)
            }
            return FilterDecision.Reject("stationary_hold", MotionState.STATIONARY, sample)
        }

        // Während dwellElapsedMs < stationaryEnterSeconds: Rauschen im Stand unterdrücken
        val prev = lastEmittedSample
        val stepPrev = if (prev != null) {
            haversineMeters(prev.latitude, prev.longitude, sample.latitude, sample.longitude)
        } else {
            Double.MAX_VALUE
        }
        val lowSpeed = !speedValid || sample.speedMps!! < DWELL_SUPPRESS_SPEED_MPS
        val dwellSuppressRadius = max(DWELL_RADIUS_METERS, min(25.0, sample.accuracyMeters.toDouble()))
        if (lowSpeed && stepPrev < dwellSuppressRadius) {
            return FilterDecision.Reject("stationary_dwell", MotionState.MOVING, sample)
        }
        if (stepPrev < max(4.0, sample.accuracyMeters * 0.45) && (!speedValid || sample.speedMps!! < 1.3f)) {
            return FilterDecision.Reject("stationary_dwell", MotionState.MOVING, sample)
        }

        if (isIntervalTooShort(sample.fixTimeMs)) {
            return FilterDecision.Reject("interval_too_short", MotionState.MOVING, sample)
        }
        lastEmittedSample = sample
        return FilterDecision.Accept(sample, MotionState.MOVING)
    }

    private fun activateWatchMode(fixTimeMs: Long) {
        watchUntilFixTimeMs = max(watchUntilFixTimeMs, fixTimeMs + WATCH_COOLDOWN_MS)
        isExitCandidateActive = true
    }

    private fun appendToDepartureBuffer(sample: LocationSample, anchorLat: Double, anchorLon: Double, dAnc: Double) {
        departureBuffer.removeAll { (sample.fixTimeMs - it.fixTimeMs) > DEPARTURE_WINDOW_MS }
        val last = departureBuffer.lastOrNull()
        if (last == null) {
            departureBuffer.add(sample)
        } else {
            val lastDist = haversineMeters(anchorLat, anchorLon, last.latitude, last.longitude)
            if (dAnc >= lastDist * 0.65) {
                departureBuffer.add(sample)
            }
        }
    }

    private fun checkDepartureConfirmation(
        sample: LocationSample,
        anchorLat: Double,
        anchorLon: Double,
        dAnc: Double,
    ): Boolean {
        val effExit = max(settings.stationaryExitRadiusMeters, sample.accuracyMeters * 1.5)
        val spd = sample.speedMps
        // Pfad 1: Schnelle eindeutige Abfahrt
        if (dAnc >= max(settings.stationaryExitRadiusMeters, sample.accuracyMeters * 2.0) &&
            spd != null &&
            spd.isFinite() &&
            spd >= FAST_EXIT_SPEED_MPS
        ) {
            return true
        }
        // Pfad 2: Eindeutiger weiter Versatz bei ordentlicher Genauigkeit
        if (dAnc >= max(FAR_EXIT_DISTANCE_METERS, sample.accuracyMeters * 2.5) && sample.accuracyMeters <= 25.0f) {
            return true
        }
        // Pfad 3: N Fixes außerhalb des Stillstandsradius innerhalb von 90 s
        if (dAnc >= effExit) {
            val outsideCount = departureBuffer.count { cand ->
                (sample.fixTimeMs - cand.fixTimeMs) <= DEPARTURE_WINDOW_MS &&
                    haversineMeters(anchorLat, anchorLon, cand.latitude, cand.longitude) >=
                    max(settings.stationaryExitRadiusMeters, cand.accuracyMeters * 1.5)
            }
            if (outsideCount >= settings.stationaryExitConfirmCount.coerceAtLeast(1)) {
                return true
            }
        }
        // Pfad 4: Sauberes Losgehen (3 streng nach außen wachsende, genaue Fixes innerhalb 45 s)
        val recentAccurate = departureBuffer.filter { cand ->
            (sample.fixTimeMs - cand.fixTimeMs) <= WALK_WINDOW_MS && cand.accuracyMeters <= WALK_MAX_ACC_METERS
        }
        if (recentAccurate.size >= 3) {
            val c0 = recentAccurate[recentAccurate.size - 3]
            val c1 = recentAccurate[recentAccurate.size - 2]
            val c2 = recentAccurate[recentAccurate.size - 1]
            val d0 = haversineMeters(anchorLat, anchorLon, c0.latitude, c0.longitude)
            val d1 = haversineMeters(anchorLat, anchorLon, c1.latitude, c1.longitude)
            val d2 = haversineMeters(anchorLat, anchorLon, c2.latitude, c2.longitude)
            val dSeqStart = haversineMeters(anchorLat, anchorLon, recentAccurate.first().latitude, recentAccurate.first().longitude)
            val spdOk = (c1.speedMps == null || !c1.speedMps.isFinite() || c1.speedMps >= WALK_MIN_SPEED_MPS) &&
                (c2.speedMps == null || !c2.speedMps.isFinite() || c2.speedMps >= WALK_MIN_SPEED_MPS)
            if (d2 >= max(WALK_MIN_DIST_METERS, c2.accuracyMeters * 2.0) &&
                d2 > d1 &&
                d1 > d0 &&
                ((d2 - d0) >= 6.0 || (d2 - dSeqStart) >= 10.0) &&
                spdOk
            ) {
                return true
            }
        }
        return false
    }

    private fun transitionToMovingWithBackfill(sample: LocationSample, fromStationary: Boolean): FilterDecision.Accept {
        val aLat = anchorLat!!
        val aLon = anchorLon!!
        val minTimeMs = minIntervalMs()
        val backfill = ArrayList<LocationSample>()

        val firstDepTimeMs = departureBuffer.firstOrNull()?.fixTimeMs ?: sample.fixTimeMs
        val prevEmitted = lastEmittedSample
        val nearTimeMs = lastNearAnchorFixTimeMs

        if (fromStationary) {
            val anchorTimeMs = if (nearTimeMs != null && (firstDepTimeMs - nearTimeMs) in 1L..120_000L) {
                nearTimeMs
            } else {
                firstDepTimeMs - max(2_000L, settings.intervalSeconds * 1_000L)
            }
            if (prevEmitted == null || anchorTimeMs > prevEmitted.fixTimeMs) {
                val startAnchor = LocationSample(
                    latitude = aLat,
                    longitude = aLon,
                    accuracyMeters = anchorSigmaMeters.toFloat(),
                    speedMps = 0f,
                    fixTimeMs = anchorTimeMs,
                    elapsedRealtimeNanos = sample.elapsedRealtimeNanos,
                    provider = sample.provider,
                )
                backfill.add(startAnchor)
                lastEmittedSample = startAnchor
            }
        } else if (nearTimeMs != null && prevEmitted != null && (nearTimeMs - prevEmitted.fixTimeMs) >= minTimeMs) {
            val anchorTimeMs = if ((firstDepTimeMs - nearTimeMs) <= 120_000L) {
                nearTimeMs
            } else {
                firstDepTimeMs - max(2_000L, settings.intervalSeconds * 1_000L)
            }
            if (anchorTimeMs > prevEmitted.fixTimeMs && anchorTimeMs < firstDepTimeMs) {
                val updatedAnchor = LocationSample(
                    latitude = aLat,
                    longitude = aLon,
                    accuracyMeters = anchorSigmaMeters.toFloat(),
                    speedMps = 0f,
                    fixTimeMs = anchorTimeMs,
                    elapsedRealtimeNanos = sample.elapsedRealtimeNanos,
                    provider = sample.provider,
                )
                backfill.add(updatedAnchor)
                lastEmittedSample = updatedAnchor
            }
        }

        for (bf in departureBuffer) {
            if (bf.fixTimeMs >= sample.fixTimeMs) continue
            val last = lastEmittedSample
            if (last == null || (bf.fixTimeMs - last.fixTimeMs) >= minTimeMs) {
                backfill.add(bf)
                lastEmittedSample = bf
            }
        }

        internalState = InternalState.MOVING
        motionState = MotionState.MOVING
        isExitCandidateActive = false
        watchUntilFixTimeMs = Long.MIN_VALUE
        departureBuffer.clear()
        resetDwellCluster(sample)
        lastEmittedSample = sample
        return FilterDecision.Accept(
            sample = sample,
            motionState = MotionState.MOVING,
            backfillSamples = backfill,
        )
    }

    private fun enterStationaryFromRing(sourceRing: List<AnchorPoint>, fixTimeMs: Long) {
        if (sourceRing.isNotEmpty() && sourceRing !== anchorRing) {
            anchorRing.clear()
            anchorRing.addAll(sourceRing.takeLast(ANCHOR_RING_MAX))
        }
        if (anchorRing.isNotEmpty()) {
            val med = recomputeMedian(anchorRing)
            anchorLat = med.latitude
            anchorLon = med.longitude
            anchorSigmaMeters = max(med.sigmaMeters, MIN_ANCHOR_SIGMA_METERS)
            lastAnchorAdmitTimeMs = anchorRing.last().fixTimeMs
        }
        internalState = InternalState.STATIONARY
        motionState = MotionState.STATIONARY
        isExitCandidateActive = false
        watchUntilFixTimeMs = Long.MIN_VALUE
        lastNearAnchorFixTimeMs = fixTimeMs
        departureBuffer.clear()
    }

    private fun resetDwellCluster(sample: LocationSample) {
        dwellRing.clear()
        dwellRing.add(AnchorPoint(sample.fixTimeMs, sample.latitude, sample.longitude, sample.accuracyMeters))
        dwellLat = sample.latitude
        dwellLon = sample.longitude
        dwellStartFixTimeMs = sample.fixTimeMs
    }

    private fun admitAnchorSample(sample: LocationSample, force: Boolean = false) {
        lastNearAnchorFixTimeMs = sample.fixTimeMs
        if (!force && (sample.fixTimeMs - lastAnchorAdmitTimeMs) < ANCHOR_MIN_DT_MS) {
            return
        }
        val goodAccLimit = min(settings.maxAccuracyMeters.toFloat(), ANCHOR_GOOD_ACC_LIMIT)
        if (!force && sample.accuracyMeters > goodAccLimit && anchorRing.size >= 3) {
            return
        }
        anchorRing.add(AnchorPoint(sample.fixTimeMs, sample.latitude, sample.longitude, sample.accuracyMeters))
        if (anchorRing.size > ANCHOR_RING_MAX) {
            anchorRing.removeAt(0)
        }
        val med = recomputeMedian(anchorRing)
        anchorLat = med.latitude
        anchorLon = med.longitude
        anchorSigmaMeters = max(med.sigmaMeters, MIN_ANCHOR_SIGMA_METERS)
        lastAnchorAdmitTimeMs = sample.fixTimeMs
    }

    private fun recomputeMedian(ring: List<AnchorPoint>): AnchorResult {
        val newest = ring.last()
        val n = ring.size
        val easts = DoubleArray(n)
        val norths = DoubleArray(n)
        for (i in 0 until n) {
            val p = ring[i]
            val en = toLocalEastNorthMeters(newest.latitude, newest.longitude, p.latitude, p.longitude)
            easts[i] = en.first
            norths[i] = en.second
        }
        val medEast = median(easts.copyOf())
        val medNorth = median(norths.copyOf())
        val devEast = DoubleArray(n) { i -> abs(easts[i] - medEast) }
        val devNorth = DoubleArray(n) { i -> abs(norths[i] - medNorth) }
        val madEast = median(devEast)
        val madNorth = median(devNorth)
        val sigma = 0.5 * (madEast + madNorth) / NORMAL_QUARTILE
        val coords = fromLocalEastNorthMeters(newest.latitude, newest.longitude, medEast, medNorth)
        return AnchorResult(coords.first, coords.second, sigma)
    }

    private fun minIntervalMs(): Long {
        return if (settings.intervalSeconds <= 1) {
            900L
        } else {
            settings.intervalSeconds * 1_000L - 1_000L
        }
    }

    private fun isIntervalTooShort(fixTimeMs: Long): Boolean {
        val prev = lastEmittedSample ?: return false
        return (fixTimeMs - prev.fixTimeMs) < minIntervalMs()
    }

    companion object {
        private const val MIN_VALID_EPOCH_MS = 946_684_800_000L // 2000-01-01T00:00:00Z
        private const val WARMUP_CONSISTENCY_METERS = 50.0
        private const val EARTH_RADIUS_METERS = 6_371_008.8
        private const val RADIANS_PER_DEGREE = Math.PI / 180.0
        private const val NORMAL_QUARTILE = 0.6744897501960817

        private const val ANCHOR_RING_MAX = 24
        private const val ANCHOR_MIN_DT_MS = 10_000L
        private const val ANCHOR_GOOD_ACC_LIMIT = 25.0f
        private const val MIN_ANCHOR_SIGMA_METERS = 3.0
        private const val FINAL_ANCHOR_MIN_DISTANCE_METERS = 4.0

        private const val WATCH_TRIGGER_MIN_METERS = 25.0
        private const val WATCH_TRIGGER_SPEED_MPS = 2.5f
        private const val WATCH_COOLDOWN_MS = 20_000L

        private const val FAST_EXIT_SPEED_MPS = 3.0f
        private const val FAR_EXIT_DISTANCE_METERS = 100.0
        private const val DEPARTURE_WINDOW_MS = 90_000L

        private const val WALK_WINDOW_MS = 45_000L
        private const val WALK_MAX_ACC_METERS = 15.0f
        private const val WALK_MIN_SPEED_MPS = 0.8f
        private const val WALK_MIN_DIST_METERS = 25.0

        private const val DWELL_RADIUS_METERS = 15.0
        private const val DWELL_SUPPRESS_SPEED_MPS = 0.8f

        private fun median(values: DoubleArray): Double {
            if (values.isEmpty()) return 0.0
            values.sort()
            val mid = values.size / 2
            return if (values.size % 2 == 1) {
                values[mid]
            } else {
                0.5 * (values[mid - 1] + values[mid])
            }
        }

        private fun toLocalEastNorthMeters(
            refLat: Double,
            refLon: Double,
            lat: Double,
            lon: Double,
        ): Pair<Double, Double> {
            var dLon = (lon - refLon + 180.0) % 360.0
            if (dLon < 0.0) dLon += 360.0
            val east = (dLon - 180.0) * RADIANS_PER_DEGREE * EARTH_RADIUS_METERS *
                cos((lat + refLat) * 0.5 * RADIANS_PER_DEGREE)
            val north = (lat - refLat) * RADIANS_PER_DEGREE * EARTH_RADIUS_METERS
            return east to north
        }

        private fun fromLocalEastNorthMeters(
            refLat: Double,
            refLon: Double,
            eastMeters: Double,
            northMeters: Double,
        ): Pair<Double, Double> {
            val lat = refLat + northMeters / (RADIANS_PER_DEGREE * EARTH_RADIUS_METERS)
            val lon = refLon + eastMeters / (RADIANS_PER_DEGREE * EARTH_RADIUS_METERS * cos(refLat * RADIANS_PER_DEGREE))
            return lat to lon
        }

        fun haversineMeters(lat1: Double, lon1: Double, lat2: Double, lon2: Double): Double {
            val dLat = Math.toRadians(lat2 - lat1)
            val dLon = Math.toRadians(lon2 - lon1)
            val radLat1 = Math.toRadians(lat1)
            val radLat2 = Math.toRadians(lat2)
            val a = sin(dLat / 2.0).pow(2.0) +
                cos(radLat1) * cos(radLat2) * sin(dLon / 2.0).pow(2.0)
            val c = 2.0 * asin(min(1.0, sqrt(a)))
            return EARTH_RADIUS_METERS * c
        }
    }
}
