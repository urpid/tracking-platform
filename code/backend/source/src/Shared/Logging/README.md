# Logging fallback

`FileLogger` schreibt normale Ereignisse in den konfigurierten geschützten Logstore. Wenn dieser Primärwrite fehlschlägt und ein `criticalFallbackStore` konfiguriert ist, wird ein minimales, redigiertes `primary_log_write_failed`-Ereignis in `critical-YYYY-MM-DD.php` geschrieben. Beide Stores verwenden `ProtectedFileStore`; direkte PHP-Ausführung bleibt leer.

Der Fallback enthält nur Level, redigierte Eventkennung, Exceptionklasse und eine optionale Request-ID. Tokens, Rohpayloads und ursprüngliche Kontextdaten werden nicht übernommen. Wenn auch der Fallback nicht verfügbar ist, bleibt der ursprüngliche Loggingfehler bestehen; aufrufende Pfade entscheiden selbst, ob die Fachoperation davon unberührt bleibt. Der Positionskonfliktpfad behält deshalb seinen `409`-Auditablauf.
