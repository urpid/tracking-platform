package justweird.trackingplatform

import android.app.ForegroundServiceStartNotAllowedException
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.core.content.ContextCompat
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters

class BootResumeReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent?) {
        val action = intent?.action ?: return
        if (action != Intent.ACTION_BOOT_COMPLETED && action != Intent.ACTION_MY_PACKAGE_REPLACED) {
            return
        }
        val store = TrackingConfigStore(context)
        val config = store.loadConfig() ?: return
        val token = store.loadToken()
        if (!config.trackingEnabled || !config.autoStartOnBoot || token.isNullOrBlank()) {
            return
        }

        val work = OneTimeWorkRequestBuilder<BootResumeWorker>().build()
        WorkManager.getInstance(context.applicationContext).enqueueUniqueWork(
            UNIQUE_BOOT_WORK_NAME,
            ExistingWorkPolicy.REPLACE,
            work,
        )
    }

    companion object {
        private const val UNIQUE_BOOT_WORK_NAME = "tracking_platform_boot_resume"
    }
}

class BootResumeWorker(
    appContext: Context,
    params: WorkerParameters,
) : CoroutineWorker(appContext, params) {

    override suspend fun doWork(): Result {
        val store = TrackingConfigStore(applicationContext)
        val config = store.loadConfig() ?: return Result.success()
        val token = store.loadToken()
        if (!config.trackingEnabled || !config.autoStartOnBoot || token.isNullOrBlank()) {
            return Result.success()
        }

        val hasFine = TrackingForegroundService.hasLocationPermission(applicationContext)
        val hasBackground = TrackingForegroundService.hasBackgroundLocationPermission(applicationContext)
        if (!hasFine || !hasBackground) {
            markPausedAfterBoot(store)
            return Result.success()
        }

        val serviceIntent = Intent(applicationContext, TrackingForegroundService::class.java).apply {
            action = TrackingForegroundService.ACTION_START
        }
        return try {
            ContextCompat.startForegroundService(applicationContext, serviceIntent)
            Result.success()
        } catch (e: Exception) {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && e is ForegroundServiceStartNotAllowedException) {
                markPausedAfterBoot(store)
                Result.success()
            } else if (e is SecurityException || e is IllegalStateException) {
                markPausedAfterBoot(store)
                Result.success()
            } else {
                Result.failure()
            }
        }
    }

    private fun markPausedAfterBoot(store: TrackingConfigStore) {
        store.setTrackingFlags(trackingEnabled = true, pausedAfterBoot = true)
        TrackingStatusBus.update {
            it.copy(
                isRunning = false,
                isPausedAfterBoot = true,
            )
        }
        TrackingForegroundService.showBootPausedNotification(applicationContext)
    }
}
