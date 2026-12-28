package justweird.trackingplatform

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper

class TrackingQueueDatabase private constructor(context: Context) :
    SQLiteOpenHelper(context.applicationContext, DATABASE_NAME, null, DATABASE_VERSION),
    PositionQueueStore {

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL(
            """
            CREATE TABLE $TABLE_NAME (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                profile_id TEXT NOT NULL DEFAULT '',
                timestamp_utc TEXT NOT NULL UNIQUE,
                latitude REAL NOT NULL,
                longitude REAL NOT NULL,
                accuracy_m REAL,
                speed_mps REAL,
                tracker_voltage REAL,
                created_at_ms INTEGER NOT NULL,
                debug_telemetry TEXT,
                is_debug_only INTEGER NOT NULL DEFAULT 0,
                filter_status TEXT NOT NULL DEFAULT 'keep',
                filter_reason TEXT,
                send_status TEXT NOT NULL DEFAULT 'pending',
                sent_at_ms INTEGER,
                signal_dbm INTEGER
            )
            """.trimIndent(),
        )
        db.execSQL("CREATE INDEX idx_queue_profile_id ON $TABLE_NAME (profile_id, id ASC)")
        db.execSQL("CREATE INDEX idx_queue_profile_status_id ON $TABLE_NAME (profile_id, send_status, id ASC)")
        db.execSQL("CREATE INDEX idx_queue_profile_keep_id ON $TABLE_NAME (profile_id, filter_status, id DESC)")
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {
        if (oldVersion < 2) {
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN profile_id TEXT NOT NULL DEFAULT ''")
            db.execSQL("CREATE INDEX IF NOT EXISTS idx_queue_profile_id ON $TABLE_NAME (profile_id, id ASC)")
        }
        if (oldVersion < 3) {
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN debug_telemetry TEXT")
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN is_debug_only INTEGER NOT NULL DEFAULT 0")
        }
        if (oldVersion < 4) {
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN filter_status TEXT NOT NULL DEFAULT 'keep'")
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN filter_reason TEXT")
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN send_status TEXT NOT NULL DEFAULT 'pending'")
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN sent_at_ms INTEGER")
            db.execSQL("UPDATE $TABLE_NAME SET filter_status = 'exclude' WHERE is_debug_only = 1")
            db.execSQL("CREATE INDEX IF NOT EXISTS idx_queue_profile_status_id ON $TABLE_NAME (profile_id, send_status, id ASC)")
            db.execSQL("CREATE INDEX IF NOT EXISTS idx_queue_profile_keep_id ON $TABLE_NAME (profile_id, filter_status, id DESC)")
        }
        if (oldVersion < 5) {
            db.execSQL("ALTER TABLE $TABLE_NAME ADD COLUMN signal_dbm INTEGER")
        }
    }

    @Synchronized
    override fun enqueue(input: QueuedPositionInput): Boolean {
        val db = writableDatabase
        val rowId = db.insertWithOnConflict(TABLE_NAME, null, toContentValues(input), SQLiteDatabase.CONFLICT_IGNORE)
        trimExcessRowsLocked(db)
        return rowId > 0L
    }

    /**
     * Fügt eine Position ein oder stuft einen bereits gespeicherten Exclude-Eintrag
     * mit identischem timestamp_utc für den Backfill-Upload auf keep/pending hoch.
     */
    @Synchronized
    override fun promoteOrEnqueue(input: QueuedPositionInput): Boolean {
        if (input.filterStatus != QueueRecordStatus.FILTER_KEEP) {
            return enqueue(input)
        }
        val db = writableDatabase
        db.beginTransaction()
        try {
            val values = toContentValues(input)
            val rowId = db.insertWithOnConflict(TABLE_NAME, null, values, SQLiteDatabase.CONFLICT_IGNORE)
            val changed = if (rowId > 0L) {
                true
            } else {
                val updated = db.update(
                    TABLE_NAME,
                    values,
                    "timestamp_utc = ? AND send_status NOT IN (?, ?)",
                    arrayOf(
                        input.timestampUtc,
                        QueueRecordStatus.SEND_SENT,
                        QueueRecordStatus.SEND_CONFLICT,
                    ),
                )
                updated > 0
            }
            trimExcessRowsLocked(db)
            db.setTransactionSuccessful()
            return changed
        } finally {
            db.endTransaction()
        }
    }

    private fun toContentValues(input: QueuedPositionInput): ContentValues {
        return ContentValues().apply {
            put("profile_id", input.profileId)
            put("timestamp_utc", input.timestampUtc)
            put("latitude", input.latitude)
            put("longitude", input.longitude)
            if (input.accuracyMeters != null) {
                put("accuracy_m", input.accuracyMeters.toDouble())
            } else {
                putNull("accuracy_m")
            }
            if (input.speedMps != null) {
                put("speed_mps", input.speedMps.toDouble())
            } else {
                putNull("speed_mps")
            }
            if (input.trackerVoltage != null) {
                put("tracker_voltage", input.trackerVoltage)
            } else {
                putNull("tracker_voltage")
            }
            put("created_at_ms", input.createdAtMs)
            if (!input.debugTelemetryJson.isNullOrBlank()) {
                put("debug_telemetry", input.debugTelemetryJson)
            } else {
                putNull("debug_telemetry")
            }
            put("is_debug_only", if (input.isDebugOnly) 1 else 0)
            put("filter_status", input.filterStatus)
            if (!input.filterReason.isNullOrBlank()) {
                put("filter_reason", input.filterReason)
            } else {
                putNull("filter_reason")
            }
            put("send_status", input.sendStatus)
            if (input.sentAtMs != null) {
                put("sent_at_ms", input.sentAtMs)
            } else {
                putNull("sent_at_ms")
            }
            if (input.signalDbm != null) {
                put("signal_dbm", input.signalDbm)
            } else {
                putNull("signal_dbm")
            }
        }
    }

    @Synchronized
    override fun peekBatch(profileId: String, limit: Int): List<QueuedPosition> {
        val bounded = limit.coerceIn(1, 100)
        val result = ArrayList<QueuedPosition>(bounded)
        val cursor = readableDatabase.rawQuery(
            """
            SELECT $SELECT_COLUMNS
            FROM $TABLE_NAME
            WHERE profile_id = ? AND send_status = ?
            ORDER BY timestamp_utc ASC, id ASC
            LIMIT ?
            """.trimIndent(),
            arrayOf(profileId, QueueRecordStatus.SEND_PENDING, bounded.toString()),
        )
        cursor.use { c ->
            while (c.moveToNext()) {
                result.add(readRow(c))
            }
        }
        return result
    }

    @Synchronized
    override fun markAcknowledged(ids: Collection<Long>, sentAtMs: Long): Int {
        return updateSendStatusLocked(ids, QueueRecordStatus.SEND_SENT, sentAtMs)
    }

    @Synchronized
    override fun markConflict(ids: Collection<Long>, handledAtMs: Long): Int {
        return updateSendStatusLocked(ids, QueueRecordStatus.SEND_CONFLICT, handledAtMs)
    }

    private fun updateSendStatusLocked(ids: Collection<Long>, targetStatus: String, timestampMs: Long): Int {
        if (ids.isEmpty()) return 0
        val idList = ids.distinct()
        var updatedTotal = 0
        val db = writableDatabase
        val values = ContentValues().apply {
            put("send_status", targetStatus)
            put("sent_at_ms", timestampMs)
        }
        db.beginTransaction()
        try {
            for (chunk in idList.chunked(200)) {
                val placeholders = chunk.joinToString(",") { "?" }
                val args = Array(chunk.size + 1) { idx ->
                    if (idx < chunk.size) chunk[idx].toString() else QueueRecordStatus.SEND_PENDING
                }
                updatedTotal += db.update(
                    TABLE_NAME,
                    values,
                    "id IN ($placeholders) AND send_status = ?",
                    args,
                )
            }
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return updatedTotal
    }

    @Synchronized
    override fun count(profileId: String): Int {
        val cursor = readableDatabase.rawQuery(
            "SELECT COUNT(*) FROM $TABLE_NAME WHERE profile_id = ? AND send_status = ?",
            arrayOf(profileId, QueueRecordStatus.SEND_PENDING),
        )
        cursor.use { c ->
            return if (c.moveToFirst()) c.getInt(0) else 0
        }
    }

    @Synchronized
    override fun totalCount(profileId: String): Int {
        val cursor = readableDatabase.rawQuery(
            "SELECT COUNT(*) FROM $TABLE_NAME WHERE profile_id = ?",
            arrayOf(profileId),
        )
        cursor.use { c ->
            return if (c.moveToFirst()) c.getInt(0) else 0
        }
    }

    @Synchronized
    override fun latestKeep(profileId: String): QueuedPosition? {
        val cursor = readableDatabase.rawQuery(
            """
            SELECT $SELECT_COLUMNS
            FROM $TABLE_NAME
            WHERE profile_id = ? AND filter_status = ? AND is_debug_only = 0
            ORDER BY timestamp_utc DESC, id DESC
            LIMIT 1
            """.trimIndent(),
            arrayOf(profileId, QueueRecordStatus.FILTER_KEEP),
        )
        cursor.use { c ->
            return if (c.moveToFirst()) readRow(c) else null
        }
    }

    private fun readRow(c: android.database.Cursor): QueuedPosition {
        return QueuedPosition(
            id = c.getLong(0),
            profileId = c.getString(1),
            timestampUtc = c.getString(2),
            latitude = c.getDouble(3),
            longitude = c.getDouble(4),
            accuracyMeters = if (c.isNull(5)) null else c.getFloat(5),
            speedMps = if (c.isNull(6)) null else c.getFloat(6),
            trackerVoltage = if (c.isNull(7)) null else c.getDouble(7),
            createdAtMs = c.getLong(8),
            debugTelemetryJson = if (c.isNull(9)) null else c.getString(9),
            isDebugOnly = !c.isNull(10) && c.getInt(10) != 0,
            filterStatus = if (c.isNull(11)) QueueRecordStatus.FILTER_KEEP else c.getString(11),
            filterReason = if (c.isNull(12)) null else c.getString(12),
            sendStatus = if (c.isNull(13)) QueueRecordStatus.SEND_PENDING else c.getString(13),
            sentAtMs = if (c.isNull(14)) null else c.getLong(14),
            signalDbm = if (c.isNull(15)) null else c.getInt(15),
        )
    }

    private fun trimExcessRowsLocked(db: SQLiteDatabase) {
        val cursor = db.rawQuery("SELECT COUNT(*) FROM $TABLE_NAME", null)
        val total = cursor.use { c -> if (c.moveToFirst()) c.getInt(0) else 0 }
        val excess = total - MAX_QUEUE_ROWS
        if (excess > 0) {
            db.execSQL(
                """
                DELETE FROM $TABLE_NAME
                WHERE id IN (
                    SELECT id FROM $TABLE_NAME ORDER BY id ASC LIMIT ?
                )
                """.trimIndent(),
                arrayOf(excess),
            )
        }
    }

    companion object {
        private const val DATABASE_NAME = "tracking_platform_queue.db"
        private const val DATABASE_VERSION = 5
        private const val TABLE_NAME = "queued_positions"
        private const val MAX_QUEUE_ROWS = 60_000
        private const val SELECT_COLUMNS =
            "id, profile_id, timestamp_utc, latitude, longitude, accuracy_m, speed_mps, tracker_voltage, created_at_ms, debug_telemetry, is_debug_only, filter_status, filter_reason, send_status, sent_at_ms, signal_dbm"

        @Volatile
        private var instance: TrackingQueueDatabase? = null

        fun getInstance(context: Context): TrackingQueueDatabase {
            return instance ?: synchronized(this) {
                instance ?: TrackingQueueDatabase(context.applicationContext).also { instance = it }
            }
        }
    }
}
