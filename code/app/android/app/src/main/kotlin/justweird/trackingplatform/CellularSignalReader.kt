package justweird.trackingplatform

import android.annotation.SuppressLint
import android.content.Context
import android.os.Build
import android.telephony.SignalStrength
import android.telephony.SubscriptionManager
import android.telephony.TelephonyCallback
import android.telephony.TelephonyManager
import androidx.annotation.RequiresApi
import java.util.concurrent.Executors

object CellularSignalReader {
    const val MIN_VALID_DBM = -150
    const val MAX_VALID_DBM = -1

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
    private val callbackExecutor = Executors.newSingleThreadExecutor()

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
        callbackExecutor.shutdownNow()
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
                .map { it.cellSignalStrength.dbm }
            CellularSignalReader.selectBestDbm(registered)?.also { cachedDbm = it }
        } catch (_: SecurityException) {
            null
        } catch (_: Exception) {
            null
        }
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
            manager.registerTelephonyCallback(
                TelephonyManager.INCLUDE_LOCATION_DATA_NONE,
                callbackExecutor,
                callback,
            )
            registeredTelephonyManager = manager
            telephonyCallback = callback
        } catch (_: SecurityException) {
            // Optionales Signal-Update still deaktivieren, falls Gerät es verweigert
        } catch (_: Exception) {
            // Auf WLAN-only/Emulator-Geräten ignorieren
        }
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
        }
    }
}
