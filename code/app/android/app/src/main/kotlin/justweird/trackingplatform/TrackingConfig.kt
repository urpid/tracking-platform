package justweird.trackingplatform

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import java.net.URLEncoder
import java.security.KeyStore
import java.util.UUID
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

data class TrackingConfig(
    val profileId: String,
    val profileName: String,
    val serverUrl: String,
    val intervalSeconds: Int,
    val uploadIntervalSeconds: Int = 30,
    val maxAccuracyMeters: Int,
    val warmupSeconds: Int,
    val autoStartOnBoot: Boolean,
    val trackingEnabled: Boolean,
    val pausedAfterBoot: Boolean,
) {
    fun clamped(): TrackingConfig = copy(
        profileId = profileId.trim(),
        profileName = profileName.trim(),
        serverUrl = normalizeServerUrl(serverUrl),
        intervalSeconds = intervalSeconds.coerceIn(1, 3600),
        uploadIntervalSeconds = uploadIntervalSeconds.coerceIn(1, 86400),
        maxAccuracyMeters = maxAccuracyMeters.coerceIn(15, 100),
        warmupSeconds = warmupSeconds.coerceIn(0, 30),
    )

    val positionsEndpointUrl: String
        get() = buildPositionsEndpointUrl(serverUrl)

    companion object {
        fun normalizeServerUrl(raw: String): String {
            return raw.trim().trimEnd('/')
        }

        fun buildPositionsEndpointUrl(serverUrl: String): String {
            val clean = normalizeServerUrl(serverUrl)
            return if (clean.endsWith("/index.php")) {
                "$clean?route=api/v1/positions"
            } else {
                "$clean/index.php?route=api/v1/positions"
            }
        }

        fun buildCommandsPollUrl(serverUrl: String): String {
            val clean = normalizeServerUrl(serverUrl)
            return if (clean.endsWith("/index.php")) {
                "$clean?route=api/v1/commands/poll"
            } else {
                "$clean/index.php?route=api/v1/commands/poll"
            }
        }

        fun buildCommandResultUrl(serverUrl: String, commandId: String): String {
            val clean = normalizeServerUrl(serverUrl)
            val encodedId = URLEncoder.encode(commandId.trim(), "UTF-8").replace("+", "%20")
            return if (clean.endsWith("/index.php")) {
                "$clean?route=api/v1/commands/$encodedId/result"
            } else {
                "$clean/index.php?route=api/v1/commands/$encodedId/result"
            }
        }

        fun fromChannelMap(map: Map<*, *>?, trackingEnabled: Boolean, pausedAfterBoot: Boolean): TrackingConfig? {
            if (map == null) return null
            val profileId = (map["profileId"] as? String)?.trim().orEmpty()
            val serverUrl = normalizeServerUrl((map["serverUrl"] as? String).orEmpty())
            if (profileId.isEmpty() || serverUrl.isEmpty()) return null

            return TrackingConfig(
                profileId = profileId,
                profileName = "",
                serverUrl = serverUrl,
                intervalSeconds = (map["intervalSeconds"] as? Number)?.toInt() ?: 2,
                uploadIntervalSeconds = (map["uploadIntervalSeconds"] as? Number)?.toInt() ?: 30,
                maxAccuracyMeters = (map["maxAccuracyMeters"] as? Number)?.toInt() ?: 40,
                warmupSeconds = (map["warmupSeconds"] as? Number)?.toInt() ?: 10,
                autoStartOnBoot = (map["autoStartOnBoot"] as? Boolean) ?: true,
                trackingEnabled = trackingEnabled,
                pausedAfterBoot = pausedAfterBoot,
            ).clamped()
        }
    }
}

class TrackingConfigStore(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)

    fun loadConfig(): TrackingConfig? {
        val profileId = prefs.getString(KEY_PROFILE_ID, null)?.trim().orEmpty()
        val serverUrl = prefs.getString(KEY_SERVER_URL, null)?.trim().orEmpty()
        if (profileId.isEmpty() || serverUrl.isEmpty()) {
            return null
        }
        return TrackingConfig(
            profileId = profileId,
            profileName = "",
            serverUrl = serverUrl,
            intervalSeconds = prefs.getInt(KEY_INTERVAL_SECONDS, 2),
            uploadIntervalSeconds = prefs.getInt(KEY_UPLOAD_INTERVAL_SECONDS, 30),
            maxAccuracyMeters = prefs.getInt(KEY_MAX_ACCURACY_METERS, 40),
            warmupSeconds = prefs.getInt(KEY_WARMUP_SECONDS, 10),
            autoStartOnBoot = prefs.getBoolean(KEY_AUTO_START_ON_BOOT, true),
            trackingEnabled = prefs.getBoolean(KEY_TRACKING_ENABLED, false),
            pausedAfterBoot = prefs.getBoolean(KEY_PAUSED_AFTER_BOOT, false),
        ).clamped()
    }

    fun saveConfig(config: TrackingConfig, deviceToken: String? = null) {
        val normalized = config.clamped()
        prefs.edit()
            .putString(KEY_PROFILE_ID, normalized.profileId)
            .putString(KEY_PROFILE_NAME, "")
            .putString(KEY_SERVER_URL, normalized.serverUrl)
            .putInt(KEY_INTERVAL_SECONDS, normalized.intervalSeconds)
            .putInt(KEY_UPLOAD_INTERVAL_SECONDS, normalized.uploadIntervalSeconds)
            .putInt(KEY_MAX_ACCURACY_METERS, normalized.maxAccuracyMeters)
            .putInt(KEY_WARMUP_SECONDS, normalized.warmupSeconds)
            .putBoolean(KEY_AUTO_START_ON_BOOT, normalized.autoStartOnBoot)
            .putBoolean(KEY_TRACKING_ENABLED, normalized.trackingEnabled)
            .putBoolean(KEY_PAUSED_AFTER_BOOT, normalized.pausedAfterBoot)
            .apply()

        if (!deviceToken.isNullOrBlank()) {
            saveEncryptedToken(deviceToken.trim())
        }
    }

    fun setTrackingFlags(trackingEnabled: Boolean, pausedAfterBoot: Boolean) {
        prefs.edit()
            .putBoolean(KEY_TRACKING_ENABLED, trackingEnabled)
            .putBoolean(KEY_PAUSED_AFTER_BOOT, pausedAfterBoot)
            .apply()
    }

    fun isTrackingEnabled(): Boolean = prefs.getBoolean(KEY_TRACKING_ENABLED, false)

    fun isPausedAfterBoot(): Boolean = prefs.getBoolean(KEY_PAUSED_AFTER_BOOT, false)

    fun loadAppLanguage(): String =
        NativeNotificationStrings.normalizeLanguagePreference(prefs.getString(KEY_APP_LANGUAGE, "system"))

    fun saveAppLanguage(language: String) {
        prefs.edit()
            .putString(KEY_APP_LANGUAGE, NativeNotificationStrings.normalizeLanguagePreference(language))
            .apply()
    }

    fun loadOperationMode(profileId: String): OperationMode {
        val cleanId = profileId.trim()
        if (cleanId.isEmpty()) return OperationMode.OFF
        return OperationMode.fromWireName(prefs.getString("$KEY_OP_MODE_PREFIX$cleanId", null))
            ?: OperationMode.OFF
    }

    fun loadOperationModeRevision(profileId: String): String? {
        val cleanId = profileId.trim()
        if (cleanId.isEmpty()) return null
        return prefs.getString("$KEY_OP_REV_PREFIX$cleanId", null)?.trim()?.ifEmpty { null }
    }

    fun saveOperationMode(profileId: String, mode: OperationMode, revision: String): Boolean {
        val cleanId = profileId.trim()
        val cleanRev = revision.trim()
        if (cleanId.isEmpty() || !DeviceCommandClient.isValidOperationRevision(cleanRev)) {
            return false
        }
        val existingRev = loadOperationModeRevision(cleanId)?.toBigIntegerOrNull()
        val incomingRev = cleanRev.toBigIntegerOrNull() ?: return false
        if (existingRev != null && incomingRev < existingRev) {
            return false
        }
        prefs.edit()
            .putString("$KEY_OP_MODE_PREFIX$cleanId", mode.wireName)
            .putString("$KEY_OP_REV_PREFIX$cleanId", cleanRev)
            .apply()
        return true
    }

    fun loadPendingCommandResult(profileId: String): PendingCommandResult? {
        val cleanId = profileId.trim()
        if (cleanId.isEmpty()) return null
        val cmdId = prefs.getString("$KEY_PENDING_CMD_ID_PREFIX$cleanId", null)?.trim().orEmpty()
        val cmdType = prefs.getString("$KEY_PENDING_CMD_TYPE_PREFIX$cleanId", null)?.trim().orEmpty()
        val body = prefs.getString("$KEY_PENDING_CMD_BODY_PREFIX$cleanId", null)?.trim().orEmpty()
        if (cmdId.isEmpty() || cmdType.isEmpty() || body.isEmpty()) return null
        return PendingCommandResult(commandId = cmdId, commandType = cmdType, bodyJson = body)
    }

    fun savePendingCommandResult(profileId: String, pending: PendingCommandResult) {
        val cleanId = profileId.trim()
        if (cleanId.isEmpty()) return
        prefs.edit()
            .putString("$KEY_PENDING_CMD_ID_PREFIX$cleanId", pending.commandId)
            .putString("$KEY_PENDING_CMD_TYPE_PREFIX$cleanId", pending.commandType)
            .putString("$KEY_PENDING_CMD_BODY_PREFIX$cleanId", pending.bodyJson)
            .apply()
    }

    fun clearPendingCommandResult(profileId: String) {
        val cleanId = profileId.trim()
        if (cleanId.isEmpty()) return
        prefs.edit()
            .remove("$KEY_PENDING_CMD_ID_PREFIX$cleanId")
            .remove("$KEY_PENDING_CMD_TYPE_PREFIX$cleanId")
            .remove("$KEY_PENDING_CMD_BODY_PREFIX$cleanId")
            .apply()
    }

    fun getOrCreateHardwareInstanceId(): String {
        val existing = prefs.getString(KEY_HARDWARE_INSTANCE_ID, null)?.trim()
        if (!existing.isNullOrEmpty()) return existing
        val created = "android_" + UUID.randomUUID().toString().replace("-", "")
        prefs.edit().putString(KEY_HARDWARE_INSTANCE_ID, created).apply()
        return created
    }

    fun loadToken(): String? {
        val ivB64 = prefs.getString(KEY_TOKEN_IV, null) ?: return null
        val cipherB64 = prefs.getString(KEY_TOKEN_CIPHERTEXT, null) ?: return null
        return try {
            val iv = Base64.decode(ivB64, Base64.NO_WRAP)
            val cipherBytes = Base64.decode(cipherB64, Base64.NO_WRAP)
            val key = getOrCreateKey()
            val cipher = Cipher.getInstance(TRANSFORMATION)
            cipher.init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(GCM_TAG_BITS, iv))
            val plain = String(cipher.doFinal(cipherBytes), Charsets.UTF_8).trim()
            plain.ifEmpty { null }
        } catch (_: Exception) {
            null
        }
    }

    private fun saveEncryptedToken(token: String) {
        val encryptedPair = try {
            encryptTokenWithKey(token, getOrCreateKey())
        } catch (_: Exception) {
            deleteKeySafely()
            encryptTokenWithKey(token, getOrCreateKey())
        }
        prefs.edit()
            .putString(KEY_TOKEN_IV, encryptedPair.first)
            .putString(KEY_TOKEN_CIPHERTEXT, encryptedPair.second)
            .apply()
    }

    private fun encryptTokenWithKey(token: String, key: SecretKey): Pair<String, String> {
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(Cipher.ENCRYPT_MODE, key)
        val encrypted = cipher.doFinal(token.toByteArray(Charsets.UTF_8))
        val ivB64 = Base64.encodeToString(cipher.iv, Base64.NO_WRAP)
        val cipherB64 = Base64.encodeToString(encrypted, Base64.NO_WRAP)
        return ivB64 to cipherB64
    }

    private fun deleteKeySafely() {
        try {
            val keyStore = KeyStore.getInstance(ANDROID_KEYSTORE).apply { load(null) }
            if (keyStore.containsAlias(KEY_ALIAS)) {
                keyStore.deleteEntry(KEY_ALIAS)
            }
        } catch (_: Exception) {
            // Ignorieren; anschließende Neuerzeugung versucht den normalen Weg
        }
    }

    private fun getOrCreateKey(): SecretKey {
        val keyStore = KeyStore.getInstance(ANDROID_KEYSTORE).apply { load(null) }
        val existing = keyStore.getKey(KEY_ALIAS, null) as? SecretKey
        if (existing != null) {
            return existing
        }
        val generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, ANDROID_KEYSTORE)
        val spec = KeyGenParameterSpec.Builder(
            KEY_ALIAS,
            KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT,
        )
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
            .setKeySize(256)
            .build()
        generator.init(spec)
        return generator.generateKey()
    }

    companion object {
        private const val PREFS_NAME = "tracking_platform_native_prefs"
        private const val ANDROID_KEYSTORE = "AndroidKeyStore"
        private const val KEY_ALIAS = "tracking_platform_token_v1"
        private const val TRANSFORMATION = "AES/GCM/NoPadding"
        private const val GCM_TAG_BITS = 128

        private const val KEY_PROFILE_ID = "profile_id"
        private const val KEY_PROFILE_NAME = "profile_name"
        private const val KEY_SERVER_URL = "server_url"
        private const val KEY_INTERVAL_SECONDS = "interval_seconds"
        private const val KEY_UPLOAD_INTERVAL_SECONDS = "upload_interval_seconds"
        private const val KEY_MAX_ACCURACY_METERS = "max_accuracy_meters"
        private const val KEY_WARMUP_SECONDS = "warmup_seconds"
        private const val KEY_AUTO_START_ON_BOOT = "auto_start_on_boot"
        private const val KEY_TRACKING_ENABLED = "tracking_enabled"
        private const val KEY_PAUSED_AFTER_BOOT = "paused_after_boot"
        private const val KEY_TOKEN_IV = "token_iv"
        private const val KEY_TOKEN_CIPHERTEXT = "token_ciphertext"
        private const val KEY_OP_MODE_PREFIX = "op_mode_"
        private const val KEY_OP_REV_PREFIX = "op_rev_"
        private const val KEY_PENDING_CMD_ID_PREFIX = "pending_cmd_id_"
        private const val KEY_PENDING_CMD_TYPE_PREFIX = "pending_cmd_type_"
        private const val KEY_PENDING_CMD_BODY_PREFIX = "pending_cmd_body_"
        private const val KEY_HARDWARE_INSTANCE_ID = "hardware_instance_id"
        private const val KEY_APP_LANGUAGE = "app_language"
    }
}
