package justweird.trackingplatform

import android.annotation.SuppressLint
import android.content.Context
import android.os.Build
import android.telephony.CellInfo
import android.telephony.CellInfoCdma
import android.telephony.CellInfoGsm
import android.telephony.CellInfoLte
import android.telephony.CellInfoNr
import android.telephony.CellInfoTdscdma
import android.telephony.CellInfoWcdma
import android.telephony.SignalStrength
import android.telephony.SubscriptionManager
import android.telephony.TelephonyCallback
import android.telephony.TelephonyManager
import androidx.annotation.RequiresApi
import java.util.concurrent.ExecutorService
import java.util.concurrent.Executors

object CellularSignalReader {
    const val MIN_VALID_DBM = -150
    const val MAX_VALID_DBM = -1

    enum class CallbackApiMode {
        NONE,
        API_31_TWO_ARG,
        API_33_NO_LOCATION,
    }

    fun callbackApiModeForSdk(sdkInt: Int): CallbackApiMode = when {
        sdkInt >= Build.VERSION_CODES.TIRAMISU -> CallbackApiMode.API_33_NO_LOCATION
        sdkInt >= Build.VERSION_CODES.S -> CallbackApiMode.API_31_TWO_ARG
        else -> CallbackApiMode.NONE
    }

    fun selectBestDbm(candidates: Iterable<Int>): Int? {
        return candidates
            .filter { it in MIN_VALID_DBM..MAX_VALID_DBM }
            .maxOrNull()
    }
}

class CellularSignalMonitor(context: Context) {
    private val appContext = context.applicationContext
    private val baseTelephonyManager =
        appContext.getSystemService(Context.TELEPHONY_SERVICE) as? TelephonyManager
    private var callbackExecutor: ExecutorService? = null

    @Volatile
    private var cachedDbm: Int? = null

    private var registeredTelephonyManager: TelephonyManager? = null
    private var telephonyCallback: Any? = null

    fun start() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && telephonyCallback == null) {
            registerSignalCallbackApi31()
        }
        readSignalDbm()
    }

    fun stop() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            unregisterSignalCallbackApi31()
        }
    }

    fun shutdown() {
        stop()
        callbackExecutor?.shutdownNow()
        callbackExecutor = null
    }

    fun readSignalDbm(): Int? {
        val manager = activeTelephonyManager() ?: return cachedDbm
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            val snapshotDbm = try {
                val strengths = manager.signalStrength?.cellSignalStrengths
                if (strengths != null) {
                    CellularSignalReader.selectBestDbm(strengths.map { it.dbm })
                } else {
                    null
                }
            } catch (_: SecurityException) {
                null
            } catch (_: Exception) {
                null
            } catch (_: LinkageError) {
                null
            }
            if (snapshotDbm != null) {
                cachedDbm = snapshotDbm
                return snapshotDbm
            }
        }

        val cached = cachedDbm
        if (cached != null) {
            return cached
        }

        return readRegisteredCellInfoFallback(manager)
    }

    @SuppressLint("MissingPermission")
    private fun readRegisteredCellInfoFallback(manager: TelephonyManager): Int? {
        if (!TrackingForegroundService.hasLocationPermission(appContext)) {
            return null
        }
        return try {
            val cells = manager.allCellInfo ?: return null
            val registered = cells
                .filter { it.isRegistered }
                .mapNotNull { extractCellDbm(it) }
            CellularSignalReader.selectBestDbm(registered)?.also { cachedDbm = it }
        } catch (_: SecurityException) {
            null
        } catch (_: Exception) {
            null
        } catch (_: LinkageError) {
            null
        }
    }

    private fun extractCellDbm(cell: CellInfo): Int? {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            return extractCellDbmApi30(cell)
        }
        return when (cell) {
            is CellInfoLte -> cell.cellSignalStrength.dbm
            is CellInfoGsm -> cell.cellSignalStrength.dbm
            is CellInfoWcdma -> cell.cellSignalStrength.dbm
            is CellInfoCdma -> cell.cellSignalStrength.dbm
            else -> if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                extractCellDbmApi29(cell)
            } else {
                null
            }
        }
    }

    @RequiresApi(Build.VERSION_CODES.R)
    private fun extractCellDbmApi30(cell: CellInfo): Int = cell.cellSignalStrength.dbm

    @RequiresApi(Build.VERSION_CODES.Q)
    private fun extractCellDbmApi29(cell: CellInfo): Int? = when (cell) {
        is CellInfoNr -> cell.cellSignalStrength.dbm
        is CellInfoTdscdma -> cell.cellSignalStrength.dbm
        else -> null
    }

    private fun ensureCallbackExecutor(): ExecutorService {
        val current = callbackExecutor
        if (current != null && !current.isShutdown) {
            return current
        }
        return Executors.newSingleThreadExecutor().also { callbackExecutor = it }
    }

    private fun activeTelephonyManager(): TelephonyManager? {
        val base = baseTelephonyManager ?: return null
        return try {
            val dataSubId = SubscriptionManager.getDefaultDataSubscriptionId()
            if (dataSubId != SubscriptionManager.INVALID_SUBSCRIPTION_ID) {
                base.createForSubscriptionId(dataSubId)
            } else {
                base
            }
        } catch (_: Exception) {
            base
        }
    }

    @RequiresApi(Build.VERSION_CODES.S)
    private fun registerSignalCallbackApi31() {
        val manager = activeTelephonyManager() ?: return
        try {
            val executor = ensureCallbackExecutor()
            val callback = object : TelephonyCallback(), TelephonyCallback.SignalStrengthsListener {
                override fun onSignalStrengthsChanged(signalStrength: SignalStrength) {
                    val best = CellularSignalReader.selectBestDbm(
                        signalStrength.cellSignalStrengths.map { it.dbm },
                    )
                    if (best != null) {
                        cachedDbm = best
                    }
                }
            }
            when (CellularSignalReader.callbackApiModeForSdk(Build.VERSION.SDK_INT)) {
                CellularSignalReader.CallbackApiMode.API_33_NO_LOCATION -> {
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                        registerTelephonyCallbackApi33(manager, executor, callback)
                    }
                }
                CellularSignalReader.CallbackApiMode.API_31_TWO_ARG -> {
                    manager.registerTelephonyCallback(executor, callback)
                }
                CellularSignalReader.CallbackApiMode.NONE -> return
            }
            registeredTelephonyManager = manager
            telephonyCallback = callback
        } catch (_: SecurityException) {
            // Optionales Signal-Update still deaktivieren, falls Gerät es verweigert
        } catch (_: Exception) {
            // Auf WLAN-only/Emulator-Geräten ignorieren
        } catch (_: LinkageError) {
            // Abweichende Hersteller-Implementierung darf Tracking nicht beenden
        }
    }

    @RequiresApi(Build.VERSION_CODES.TIRAMISU)
    private fun registerTelephonyCallbackApi33(
        manager: TelephonyManager,
        executor: ExecutorService,
        callback: TelephonyCallback,
    ) {
        manager.registerTelephonyCallback(
            TelephonyManager.INCLUDE_LOCATION_DATA_NONE,
            executor,
            callback,
        )
    }

    @RequiresApi(Build.VERSION_CODES.S)
    private fun unregisterSignalCallbackApi31() {
        val callback = telephonyCallback as? TelephonyCallback ?: return
        val manager = registeredTelephonyManager
        telephonyCallback = null
        registeredTelephonyManager = null
        try {
            manager?.unregisterTelephonyCallback(callback)
        } catch (_: Exception) {
            // Ignorieren
        } catch (_: LinkageError) {
            // Ignorieren
        }
    }
}
