package justweird.trackingplatform

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class PositionFilterTest {

    private fun sample(
        lat: Double = 48.137154,
        lon: Double = 11.576124,
        accuracy: Float = 8.0f,
        speed: Float? = 1.5f,
        fixTimeMs: Long = 1_760_000_000_000L,
        elapsedNanos: Long = 10_000_000_000L,
    ) = LocationSample(
        latitude = lat,
        longitude = lon,
        accuracyMeters = accuracy,
        speedMps = speed,
        fixTimeMs = fixTimeMs,
        elapsedRealtimeNanos = elapsedNanos,
        provider = "fused",
    )

    private fun assertRejectReason(expectedReason: String, decision: FilterDecision) {
        assertTrue("Expected Reject($expectedReason), got $decision", decision is FilterDecision.Reject)
        assertEquals(expectedReason, (decision as FilterDecision.Reject).reason)
    }

    @Test
    fun rejectsStaleCachedFixes() {
        val filter = PositionFilter(FilterSettings(maxFixAgeMs = 15_000L), sessionStartElapsedNanos = 0L)
        val stale = sample(elapsedNanos = 1_000_000_000L)
        val decision = filter.evaluate(stale, nowElapsedRealtimeNanos = 25_000_000_000L)
        assertRejectReason("stale_fix", decision)
    }

    @Test
    fun rejectsZeroAndOutOfRangeCoordinates() {
        val filter = PositionFilter(FilterSettings(), sessionStartElapsedNanos = 0L)
        assertRejectReason(
            "zero_coordinates",
            filter.evaluate(sample(lat = 0.0, lon = 0.0), nowElapsedRealtimeNanos = 11_000_000_000L),
        )
        assertRejectReason(
            "coordinates_out_of_range",
            filter.evaluate(sample(lat = 91.0, lon = 10.0), nowElapsedRealtimeNanos = 11_000_000_000L),
        )
    }

    @Test
    fun coldStartRejectsWildOutlierThenAcceptsTightCluster() {
        val filter = PositionFilter(
            FilterSettings(maxAccuracyMeters = 40, warmupSeconds = 10),
            sessionStartElapsedNanos = 0L,
        )

        val coarseOutlier = sample(accuracy = 150.0f, elapsedNanos = 1_000_000_000L, fixTimeMs = 1_760_000_001_000L)
        assertRejectReason("accuracy_too_low", filter.evaluate(coarseOutlier, 2_000_000_000L))

        val firstWarmup = sample(accuracy = 35.0f, elapsedNanos = 3_000_000_000L, fixTimeMs = 1_760_000_003_000L)
        assertRejectReason("warmup_converging", filter.evaluate(firstWarmup, 4_000_000_000L))

        val secondWarmup = sample(
            lat = 48.137200,
            lon = 11.576180,
            accuracy = 30.0f,
            elapsedNanos = 5_000_000_000L,
            fixTimeMs = 1_760_000_005_000L,
        )
        val accepted = filter.evaluate(secondWarmup, 6_000_000_000L)
        assertTrue(accepted is FilterDecision.Accept)
    }

    @Test
    fun fastSettleAcceptsHighAccuracyFirstFixImmediately() {
        val filter = PositionFilter(
            FilterSettings(maxAccuracyMeters = 40, warmupSeconds = 10),
            sessionStartElapsedNanos = 0L,
        )
        val good = sample(accuracy = 12.0f, elapsedNanos = 2_000_000_000L)
        val decision = filter.evaluate(good, 3_000_000_000L)
        assertTrue(decision is FilterDecision.Accept)
    }

    @Test
    fun enforcesNonIncreasingTimeAndIntervalDuringMovementWithoutDistanceLimit() {
        val filter = PositionFilter(
            FilterSettings(intervalSeconds = 10, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_010_000L
        val first = sample(accuracy = 6.0f, fixTimeMs = t0, elapsedNanos = 10_000_000_000L)
        assertTrue(filter.evaluate(first, 11_000_000_000L) is FilterDecision.Accept)

        // Gleicher Timestamp -> non_increasing_timestamp
        assertRejectReason(
            "non_increasing_timestamp",
            filter.evaluate(sample(fixTimeMs = t0, elapsedNanos = 20_000_000_000L), 21_000_000_000L),
        )

        // Übergang in MOVING über weiten Versatz (> 100 m bei guter Genauigkeit)
        val dep = filter.evaluate(
            sample(
                lat = 48.138150, // ~111 m nördlich
                lon = 11.576124,
                accuracy = 8.0f,
                speed = 2.0f,
                fixTimeMs = t0 + 10_000L,
                elapsedNanos = 20_000_000_000L,
            ),
            21_000_000_000L,
        )
        assertTrue(dep is FilterDecision.Accept)
        assertEquals(MotionState.MOVING, filter.motionState)

        // Zeitintervall zu kurz (4s statt >= 9s) beim Weiterbewegen -> interval_too_short
        assertRejectReason(
            "interval_too_short",
            filter.evaluate(
                sample(
                    lat = 48.138500, // +39 m nördlich -> weg vom Dwell-Cluster
                    lon = 11.576124,
                    fixTimeMs = t0 + 14_000L,
                    elapsedNanos = 24_000_000_000L,
                ),
                25_000_000_000L,
            ),
        )

        // Langsame Weiterfahrt (~20 m) nach >= 10 s -> akzeptiert
        val moved = sample(
            lat = 48.138350,
            lon = 11.576124,
            fixTimeMs = t0 + 22_000L,
            elapsedNanos = 32_000_000_000L,
        )
        assertTrue(filter.evaluate(moved, 33_000_000_000L) is FilterDecision.Accept)
    }

    @Test
    fun supportsOneSecondIntervalAndSuppressesDwellBeforeTransitioningToStationary() {
        val oneSecFilter = PositionFilter(
            FilterSettings(intervalSeconds = 1, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_000_000L
        assertTrue(oneSecFilter.evaluate(sample(fixTimeMs = t0, elapsedNanos = 1_000_000_000L), 1_100_000_000L) is FilterDecision.Accept)
        // Mit schnellem Exit in MOVING wechseln
        assertTrue(
            oneSecFilter.evaluate(
                sample(lat = 48.138150, lon = 11.576124, speed = 5.0f, fixTimeMs = t0 + 2_000L, elapsedNanos = 3_000_000_000L),
                3_100_000_000L,
            ) is FilterDecision.Accept,
        )
        assertRejectReason(
            "interval_too_short",
            oneSecFilter.evaluate(
                sample(lat = 48.138500, lon = 11.576124, speed = 5.0f, fixTimeMs = t0 + 2_500L, elapsedNanos = 3_500_000_000L),
                3_600_000_000L,
            ),
        )
        assertTrue(
            oneSecFilter.evaluate(
                sample(lat = 48.138550, lon = 11.576124, speed = 5.0f, fixTimeMs = t0 + 3_000L, elapsedNanos = 4_000_000_000L),
                4_100_000_000L,
            ) is FilterDecision.Accept,
        )

        // Start in UNKNOWN mit leichtem Rauschen vor Ort -> Dwell unterdrückt Zickzack, nach 212 s STATIONARY
        val dwellFilter = PositionFilter(
            FilterSettings(intervalSeconds = 2, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        assertTrue(dwellFilter.evaluate(sample(fixTimeMs = t0, speed = 0.0f, elapsedNanos = 10_000_000_000L), 10_100_000_000L) is FilterDecision.Accept)
        for (sec in 10..210 step 10) {
            val driftSample = sample(
                lat = 48.137154 + (sec % 20) * 0.000002,
                lon = 11.576124,
                accuracy = 8.0f,
                speed = 0.0f,
                fixTimeMs = t0 + sec * 1_000L,
                elapsedNanos = (sec + 10L) * 1_000_000_000L,
            )
            val decision = dwellFilter.evaluate(driftSample, (sec + 10L) * 1_000_000_000L + 100_000_000L)
            assertRejectReason("stationary_dwell", decision)
            assertEquals(MotionState.MOVING, dwellFilter.motionState)
        }
        val at220 = dwellFilter.evaluate(
            sample(
                lat = 48.137160,
                lon = 11.576124,
                accuracy = 8.0f,
                speed = 0.0f,
                fixTimeMs = t0 + 220_000L,
                elapsedNanos = 230_000_000_000L,
            ),
            230_100_000_000L,
        )
        assertRejectReason("stationary_hold", at220)
        assertEquals(MotionState.STATIONARY, dwellFilter.motionState)
    }

    @Test
    fun medianAnchorPreventsRoadAnchorFalseWakeupBug() {
        // Reproduziert den 18:12 -> 18:23-Bug: Letzter großer Schritt 44 m vor dem Ziel,
        // danach Ankunft vor der Haustür, 212 s Verweildauer, anschließend Indoor-Spike 22 m auf der Gegenseite.
        val filter = PositionFilter(
            FilterSettings(intervalSeconds = 2, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_000_000L
        val homeLat = 48.137154
        val homeLon = 11.576124

        // Initial-Anker ~150 m südlich -> Aufbruch
        assertTrue(filter.evaluate(sample(lat = 48.135800, lon = homeLon, speed = 0.0f, fixTimeMs = t0, elapsedNanos = 1_000_000_000L), 1_100_000_000L) is FilterDecision.Accept)
        // Fahrt bis 44 m nördlich des Hauses (~11 m acc)
        assertTrue(
            filter.evaluate(
                sample(lat = 48.137550, lon = homeLon, accuracy = 11.0f, speed = 10.0f, fixTimeMs = t0 + 20_000L, elapsedNanos = 21_000_000_000L),
                21_100_000_000L,
            ) is FilterDecision.Accept,
        )
        // Letzte 44 m bis vor das Haus (innerhalb 50 m des vorherigen motionAnchor!)
        assertTrue(
            filter.evaluate(
                sample(lat = 48.137210, lon = homeLon, accuracy = 12.0f, speed = 4.0f, fixTimeMs = t0 + 30_000L, elapsedNanos = 31_000_000_000L),
                31_100_000_000L,
            ) is FilterDecision.Accept,
        )

        // Stehen direkt am Haus (> 212 s), mehrere Fixes bilden den Dwell-Median direkt am Haus
        var elapsed = 31_000_000_000L
        for (sec in 40..250 step 10) {
            elapsed += 10_000_000_000L
            filter.evaluate(
                sample(
                    lat = homeLat + (if (sec % 20 == 0) 0.00001 else -0.00001),
                    lon = homeLon,
                    accuracy = 8.0f,
                    speed = 0.0f,
                    fixTimeMs = t0 + sec * 1_000L,
                    elapsedNanos = elapsed,
                ),
                elapsed + 100_000_000L,
            )
        }
        assertEquals(MotionState.STATIONARY, filter.motionState)

        // Jetzt Indoor-Spike 22 m südlich des Hauses (von der alten Straße 44 m wären das 66 m > 50 m!).
        // Vom korrekten Haus-Median-Anker sind es nur ~22 m (< 50 m) -> KEIN Fehl-Wake-up!
        val spikeDecision = filter.evaluate(
            sample(
                lat = 48.136956, // ca. 22 m südlich des Hauses
                lon = homeLon,
                accuracy = 19.9f,
                speed = 1.53f,
                fixTimeMs = t0 + 270_000L,
                elapsedNanos = elapsed + 20_000_000_000L,
            ),
            elapsed + 20_100_000_000L,
        )
        assertTrue("Indoor spike near house must not accept", spikeDecision is FilterDecision.Reject)
        assertEquals(MotionState.STATIONARY, filter.motionState)
    }

    @Test
    fun watchModeSurvivesBounceFixAndBackfillsStartAnchorOnFastExit() {
        // Reproduziert 15:16:37 (73 m) -> 15:16:39 (22 m Rücksprung, 5 m/s) -> 15:17:10 (200 m, 17 m/s)
        val filter = PositionFilter(
            FilterSettings(intervalSeconds = 2, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_000_000L
        assertTrue(filter.evaluate(sample(speed = 0.0f, fixTimeMs = t0, elapsedNanos = 1_000_000_000L), 1_100_000_000L) is FilterDecision.Accept)
        assertTrue(filter.checkStationaryTimeout(t0 + 215_000L))
        assertEquals(MotionState.STATIONARY, filter.motionState)

        // Naher Fix im Stand (t0 + 240s) setzt lastNearAnchorFixTimeMs
        assertRejectReason(
            "stationary_hold",
            filter.evaluate(
                sample(lat = 48.137160, lon = 11.576124, accuracy = 8.0f, speed = 0.1f, fixTimeMs = t0 + 240_000L, elapsedNanos = 241_000_000_000L),
                241_100_000_000L,
            ),
        )

        // t0 + 280s: 73 m entfernt, noch keine Bestätigung -> Watch-Modus AN
        val dep1 = sample(lat = 48.137810, lon = 11.576124, accuracy = 22.5f, speed = null, fixTimeMs = t0 + 280_000L, elapsedNanos = 281_000_000_000L)
        assertRejectReason("stationary_exit_candidate", filter.evaluate(dep1, 281_100_000_000L))
        assertTrue(filter.isWatchActive(t0 + 280_000L))

        // t0 + 282s: Rücksprung auf 22 m mit 5 m/s -> wird nicht in den Anker aufgenommen, bleibt Watch-Kandidat und landet nicht im Backfill
        val bounce = sample(lat = 48.137350, lon = 11.576124, accuracy = 20.9f, speed = 5.0f, fixTimeMs = t0 + 282_000L, elapsedNanos = 283_000_000_000L)
        assertRejectReason("stationary_exit_candidate", filter.evaluate(bounce, 283_100_000_000L))
        assertTrue(filter.isWatchActive(t0 + 282_000L))

        // t0 + 284s: 200 m entfernt, 17,1 m/s -> Fast Exit + Backfill [Start-Anker @ 240s, dep1 @ 280s, dep2 @ 284s]
        val dep2 = sample(lat = 48.138950, lon = 11.576124, accuracy = 13.3f, speed = 17.1f, fixTimeMs = t0 + 284_000L, elapsedNanos = 285_000_000_000L)
        val wakeDecision = filter.evaluate(dep2, 285_100_000_000L)
        assertTrue(wakeDecision is FilterDecision.Accept)
        val accept = wakeDecision as FilterDecision.Accept
        assertEquals(MotionState.MOVING, filter.motionState)
        assertFalse(filter.isWatchActive(t0 + 284_000L))
        assertEquals(3, accept.allSamples.size)
        assertEquals(t0 + 240_000L, accept.allSamples[0].fixTimeMs)
        assertEquals(48.137154, accept.allSamples[0].latitude, 0.00002)
        assertEquals(t0 + 280_000L, accept.allSamples[1].fixTimeMs)
        assertEquals(t0 + 284_000L, accept.allSamples[2].fixTimeMs)
    }

    @Test
    fun earlyWatchActivatesOnSpeedAndSurvivesLowAccuracyDepartureFix() {
        // Reproduziert 17:41:43 (32 m, 4,7 m/s) -> 17:42:15 (416 m, acc=43,4 > 40, 16,8 m/s) -> 17:42:17 (492 m)
        val filter = PositionFilter(
            FilterSettings(intervalSeconds = 2, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_000_000L
        assertTrue(filter.evaluate(sample(speed = 0.0f, fixTimeMs = t0, elapsedNanos = 1_000_000_000L), 1_100_000_000L) is FilterDecision.Accept)
        assertTrue(filter.checkStationaryTimeout(t0 + 215_000L))

        val earlyFast = sample(lat = 48.137440, lon = 11.576124, accuracy = 19.4f, speed = 4.74f, fixTimeMs = t0 + 250_000L, elapsedNanos = 251_000_000_000L)
        assertRejectReason("stationary_exit_candidate", filter.evaluate(earlyFast, 251_100_000_000L))
        assertTrue(filter.isWatchActive(t0 + 250_000L))

        // Fix mit acc=43,4m (>40m) bei 416m und 16,8 m/s wird für Keep abgelehnt, verlängert aber Watch-Modus!
        val badAccMoving = sample(lat = 48.140890, lon = 11.576124, accuracy = 43.4f, speed = 16.77f, fixTimeMs = t0 + 269_000L, elapsedNanos = 270_000_000_000L)
        assertRejectReason("accuracy_too_low", filter.evaluate(badAccMoving, 270_100_000_000L))
        assertTrue(filter.isWatchActive(t0 + 288_000L)) // 20s Cooldown ab 269s noch aktiv!

        val goodConfirm = sample(lat = 48.141580, lon = 11.576124, accuracy = 23.5f, speed = 19.65f, fixTimeMs = t0 + 271_000L, elapsedNanos = 272_000_000_000L)
        val decision = filter.evaluate(goodConfirm, 272_100_000_000L)
        assertTrue(decision is FilterDecision.Accept)
        val all = (decision as FilterDecision.Accept).allSamples
        assertEquals(3, all.size) // Start-Anker + earlyFast + goodConfirm
        assertEquals(t0 + 250_000L, all[1].fixTimeMs)
        assertEquals(t0 + 271_000L, all[2].fixTimeMs)
    }

    @Test
    fun walkingDepartureUsesThreeOutwardAccurateFixesWithBackfill() {
        val filter = PositionFilter(
            FilterSettings(intervalSeconds = 2, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_000_000L
        assertTrue(filter.evaluate(sample(speed = 0.0f, fixTimeMs = t0, elapsedNanos = 1_000_000_000L), 1_100_000_000L) is FilterDecision.Accept)
        assertTrue(filter.checkStationaryTimeout(t0 + 215_000L))

        // 3 genaue Spaziergang-Schritte nach Norden: ~16m, ~24m, ~31m mit 1,4 m/s
        val w1 = sample(lat = 48.137300, lon = 11.576124, accuracy = 6.0f, speed = 1.4f, fixTimeMs = t0 + 250_000L, elapsedNanos = 251_000_000_000L)
        val w2 = sample(lat = 48.137370, lon = 11.576124, accuracy = 5.5f, speed = 1.5f, fixTimeMs = t0 + 255_000L, elapsedNanos = 256_000_000_000L)
        val w3 = sample(lat = 48.137435, lon = 11.576124, accuracy = 5.0f, speed = 1.5f, fixTimeMs = t0 + 260_000L, elapsedNanos = 261_000_000_000L)

        assertRejectReason("stationary_exit_candidate", filter.evaluate(w1, 251_100_000_000L))
        assertRejectReason("stationary_exit_candidate", filter.evaluate(w2, 256_100_000_000L))
        val d3 = filter.evaluate(w3, 261_100_000_000L)
        assertTrue(d3 is FilterDecision.Accept)
        assertEquals(MotionState.MOVING, filter.motionState)
        assertEquals(4, (d3 as FilterDecision.Accept).allSamples.size) // Start-Anker + w1 + w2 + w3
    }

    @Test
    fun indoorDriftAndSingle54mSpikeDoNotWakeStationary() {
        val filter = PositionFilter(
            FilterSettings(intervalSeconds = 2, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_000_000L
        assertTrue(filter.evaluate(sample(speed = 0.0f, fixTimeMs = t0, elapsedNanos = 1_000_000_000L), 1_100_000_000L) is FilterDecision.Accept)
        assertTrue(filter.checkStationaryTimeout(t0 + 215_000L))

        // 39 m & 46 m Indoor-Drift bei mäßiger Genauigkeit und < 1 m/s
        val d1 = sample(lat = 48.137505, lon = 11.576124, accuracy = 37.2f, speed = 0.4f, fixTimeMs = t0 + 250_000L, elapsedNanos = 251_000_000_000L)
        val d2 = sample(lat = 48.137568, lon = 11.576124, accuracy = 29.1f, speed = 0.21f, fixTimeMs = t0 + 280_000L, elapsedNanos = 281_000_000_000L)
        assertRejectReason("stationary_exit_candidate", filter.evaluate(d1, 251_100_000_000L))
        assertRejectReason("stationary_exit_candidate", filter.evaluate(d2, 281_100_000_000L))
        assertEquals(MotionState.STATIONARY, filter.motionState)

        // Einzelner 54 m Spike mit acc=23.5m und 0.47 m/s, gefolgt von Rückkehr ins Haus
        val spike = sample(lat = 48.137640, lon = 11.576124, accuracy = 23.5f, speed = 0.47f, fixTimeMs = t0 + 310_000L, elapsedNanos = 311_000_000_000L)
        assertRejectReason("stationary_exit_candidate", filter.evaluate(spike, 311_100_000_000L))
        val back = sample(lat = 48.137280, lon = 11.576124, accuracy = 26.0f, speed = 0.0f, fixTimeMs = t0 + 314_000L, elapsedNanos = 315_000_000_000L)
        assertRejectReason("stationary_hold", filter.evaluate(back, 315_100_000_000L))
        assertEquals(MotionState.STATIONARY, filter.motionState)
    }

    @Test
    fun appStartedMidDriveTransitionsQuicklyToMovingWithBackfill() {
        val filter = PositionFilter(
            FilterSettings(intervalSeconds = 2, maxAccuracyMeters = 40, warmupSeconds = 0),
            sessionStartElapsedNanos = 0L,
        )
        val t0 = 1_760_000_000_000L
        assertTrue(
            filter.evaluate(sample(accuracy = 13.8f, speed = 18.8f, fixTimeMs = t0, elapsedNanos = 1_000_000_000L), 1_100_000_000L) is FilterDecision.Accept,
        )
        val f2 = filter.evaluate(
            sample(lat = 48.137840, lon = 11.576124, accuracy = 14.0f, speed = 20.0f, fixTimeMs = t0 + 4_000L, elapsedNanos = 5_000_000_000L),
            5_100_000_000L,
        )
        assertTrue(f2 is FilterDecision.Accept)
        assertEquals(MotionState.MOVING, filter.motionState)
        assertEquals(1, (f2 as FilterDecision.Accept).allSamples.size)
    }
}
