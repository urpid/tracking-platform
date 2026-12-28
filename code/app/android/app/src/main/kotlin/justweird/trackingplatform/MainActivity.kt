package justweird.trackingplatform

import android.content.Intent
import androidx.core.content.ContextCompat
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine

class MainActivity : FlutterActivity() {
    private var trackerChannel: TrackingPlatformChannel? = null

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        val channel = TrackingPlatformChannel(this)
        channel.register(flutterEngine)
        trackerChannel = channel
        handleBootNotificationResume(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        handleBootNotificationResume(intent)
    }

    override fun onRequestPermissionsResult(
        requestCode: Int,
        permissions: Array<out String>,
        grantResults: IntArray,
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        trackerChannel?.onRequestPermissionsResult(requestCode)
    }

    @Deprecated("Deprecated in Java")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        trackerChannel?.onActivityResult(requestCode)
    }

    override fun onDestroy() {
        trackerChannel?.dispose()
        trackerChannel = null
        super.onDestroy()
    }

    private fun handleBootNotificationResume(intent: Intent?) {
        if (intent?.getBooleanExtra(TrackingForegroundService.EXTRA_FROM_BOOT_NOTIFICATION, false) != true) {
            return
        }
        val store = TrackingConfigStore(this)
        val config = store.loadConfig() ?: return
        val token = store.loadToken()
        if (!config.trackingEnabled || token.isNullOrBlank()) {
            return
        }
        if (!TrackingForegroundService.hasLocationPermission(this)) {
            return
        }
        val serviceIntent = Intent(this, TrackingForegroundService::class.java).apply {
            action = TrackingForegroundService.ACTION_START
        }
        ContextCompat.startForegroundService(this, serviceIntent)
    }
}
