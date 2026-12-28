package justweird.trackingplatform

import android.content.Context

object NativeNotificationStrings {
    fun normalizeLanguagePreference(raw: String?): String {
        return when (raw?.trim()?.lowercase()) {
            "de" -> "de"
            "en" -> "en"
            else -> "system"
        }
    }

    fun resolveIsGerman(languagePref: String?, systemLanguageCodes: List<String>): Boolean {
        return when (normalizeLanguagePreference(languagePref)) {
            "de" -> true
            "en" -> false
            else -> {
                for (rawCode in systemLanguageCodes) {
                    val code = rawCode.trim().lowercase()
                    if (code == "de") return true
                    if (code == "en") return false
                }
                false
            }
        }
    }

    fun isGerman(context: Context): Boolean {
        val pref = TrackingConfigStore(context).loadAppLanguage()
        val locales = context.resources.configuration.locales
        val codes = ArrayList<String>(locales.size())
        for (i in 0 until locales.size()) {
            codes.add(locales.get(i).language)
        }
        return resolveIsGerman(pref, codes)
    }

    fun activeChannelName(german: Boolean): String =
        if (german) "Aktives GPS-Tracking" else "Active GPS tracking"

    fun activeChannelDescription(german: Boolean): String =
        if (german) {
            "Zeigt den Status des laufenden Hintergrund-Trackings an."
        } else {
            "Shows the status of active background tracking."
        }

    fun alertsChannelName(german: Boolean): String =
        if (german) "Tracking-Hinweise" else "Tracking notices"

    fun alertsChannelDescription(german: Boolean): String =
        if (german) {
            "Hinweise bei Neustart-Pause oder fehlenden Berechtigungen."
        } else {
            "Notices for post-reboot pauses or missing permissions."
        }

    fun activeTitle(german: Boolean): String =
        if (german) "TrackingPlatform aktiv" else "TrackingPlatform active"

    fun motionLabel(german: Boolean, stationary: Boolean): String =
        if (german) {
            if (stationary) "Stillstand" else "Bewegung"
        } else {
            if (stationary) "Stationary" else "Moving"
        }

    fun modeSuffix(german: Boolean, mode: OperationMode): String = when (mode) {
        OperationMode.OFF -> ""
        OperationMode.HEARTBEAT -> " · Heartbeat"
        OperationMode.DEBUG -> " · Debug"
        OperationMode.DEBUG_AWAKE -> if (german) " · Debug (wach)" else " · Debug (awake)"
    }

    fun statusText(
        german: Boolean,
        stationary: Boolean,
        mode: OperationMode,
        queuedCount: Int,
    ): String {
        val motion = motionLabel(german, stationary)
        val suffix = modeSuffix(german, mode)
        return if (queuedCount > 0) {
            if (german) {
                "$motion$suffix · Warteschlange: $queuedCount"
            } else {
                "$motion$suffix · Queue: $queuedCount"
            }
        } else {
            "$motion$suffix"
        }
    }

    fun stopActionLabel(german: Boolean): String =
        if (german) "Stoppen" else "Stop"

    fun bootPausedTitle(german: Boolean): String =
        if (german) "Tracking nach Neustart pausiert" else "Tracking paused after reboot"

    fun bootPausedText(german: Boolean): String =
        if (german) "Zum Fortsetzen antippen" else "Tap to resume"
}
