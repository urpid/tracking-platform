<?php

declare(strict_types=1);

namespace TrackingPlatform\System;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Config\StaticPhpArrayParser;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Storage\StorageException;

/**
 * Edits the four operator-editable runtime settings (session timeouts and
 * mail sender) in config/runtime.php. Every other section, comment and
 * secret in the file is preserved byte for byte: only the four scalar
 * values are replaced, the result is validated with the real config
 * loader, and only then is it atomically renamed into place.
 */
final class ConfigurationService
{
    private const SECONDS_PER_DAY = 86400;

    public function __construct(
        private readonly string $configDirectory,
        private readonly AccessPolicy $access,
        private readonly RuntimeConfigLoader $loader = new RuntimeConfigLoader(),
        private readonly StaticPhpArrayParser $parser = new StaticPhpArrayParser(),
    ) {}

    /**
     * @throws ConfigurationException
     * @return array{idle_days: float, absolute_days: float, from_address: string, from_name: string, cleanup_retention_days: int}
     */
    public function current(int $actorUserId): array
    {
        if (!$this->access->isOperator($actorUserId)) {
            throw new ConfigurationException('not_operator');
        }
        try {
            $config = $this->loader->load($this->configDirectory . '/runtime.php');
        } catch (\Throwable) {
            throw new ConfigurationException('configuration_read');
        }

        return [
            'idle_days' => (float) ($config->session->idleTimeoutSeconds / self::SECONDS_PER_DAY),
            'absolute_days' => (float) ($config->session->absoluteTimeoutSeconds / self::SECONDS_PER_DAY),
            'from_address' => $config->mail->fromAddress,
            'from_name' => $config->mail->fromName,
            'cleanup_retention_days' => $config->limits->cleanupRetentionDays,
        ];
    }

    /**
     * @throws ConfigurationException
     * @return array{
     *     terms_version: string,
     *     privacy_version: string,
     *     terms_de: string,
     *     terms_en: string,
     *     privacy_de: string,
     *     privacy_en: string,
     *     imprint_de: string,
     *     imprint_en: string,
     *     has_imprint: bool
     * }
     */
    public function currentLegal(int $actorUserId): array
    {
        if (!$this->access->isOperator($actorUserId)) {
            throw new ConfigurationException('not_operator');
        }
        try {
            $config = $this->loader->load($this->configDirectory . '/runtime.php');
        } catch (\Throwable) {
            throw new ConfigurationException('configuration_read');
        }
        $termsVersion = $config->legal->termsVersion;
        $privacyVersion = $config->legal->privacyVersion;

        return [
            'terms_version' => $termsVersion,
            'privacy_version' => $privacyVersion,
            'terms_de' => LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'de', 'terms', $termsVersion),
            'terms_en' => LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'en', 'terms', $termsVersion),
            'privacy_de' => LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'de', 'privacy', $privacyVersion),
            'privacy_en' => LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'en', 'privacy', $privacyVersion),
            'imprint_de' => LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'de', 'imprint'),
            'imprint_en' => LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'en', 'imprint'),
            'has_imprint' => LegalDocumentLoader::hasImprint($this->configDirectory),
        ];
    }

    /**
     * @throws ConfigurationException
     */
    public function updateLegal(
        int $actorUserId,
        string $termsVersion,
        string $privacyVersion,
        string $termsDe,
        string $termsEn,
        string $privacyDe,
        string $privacyEn,
        string $imprintDe,
        string $imprintEn,
    ): void {
        if (!$this->access->isOperator($actorUserId)) {
            throw new ConfigurationException('not_operator');
        }
        $termsVersion = trim($termsVersion);
        if (!LegalDocumentLoader::isValidVersion($termsVersion)) {
            throw new ConfigurationException('legal_terms_version');
        }
        $privacyVersion = trim($privacyVersion);
        if (!LegalDocumentLoader::isValidVersion($privacyVersion)) {
            throw new ConfigurationException('legal_privacy_version');
        }
        foreach ([$termsDe, $termsEn, $privacyDe, $privacyEn, $imprintDe, $imprintEn] as $document) {
            if (!mb_check_encoding($document, 'UTF-8') || str_contains($document, "\0")) {
                throw new ConfigurationException('legal_document_invalid');
            }
            if (strlen($document) > LegalDocumentLoader::MAX_DOCUMENT_BYTES) {
                throw new ConfigurationException('legal_document_too_large');
            }
        }
        if (LegalDocumentLoader::normalizeMarkdown($termsDe) === '' || LegalDocumentLoader::normalizeMarkdown($termsEn) === '') {
            throw new ConfigurationException('legal_terms_empty');
        }
        if (LegalDocumentLoader::normalizeMarkdown($privacyDe) === '' || LegalDocumentLoader::normalizeMarkdown($privacyEn) === '') {
            throw new ConfigurationException('legal_privacy_empty');
        }

        try {
            $store = new ProtectedFileStore($this->configDirectory);
            $source = $store->read('runtime.php');
        } catch (StorageException) {
            throw new ConfigurationException('configuration_read');
        }

        $updated = $source;
        $updated = $this->replaceScalar($updated, 'terms_version', var_export($termsVersion, true));
        $updated = $this->replaceScalar($updated, 'privacy_version', var_export($privacyVersion, true));

        $pending = 'runtime.php.pending.' . bin2hex(random_bytes(8)) . '.php';
        try {
            $store->write($pending, $updated);
            if (!@chmod($this->configDirectory . '/' . $pending, 0600)) {
                throw new ConfigurationException('configuration_write');
            }
            // Validate the exact bytes that would go live before touching any legal files.
            $values = $this->parser->parse($updated);
            $this->loader->fromArray($values);
            LegalDocumentLoader::saveDocument($this->configDirectory, 'de', 'terms', $termsDe, $termsVersion);
            LegalDocumentLoader::saveDocument($this->configDirectory, 'en', 'terms', $termsEn, $termsVersion);
            LegalDocumentLoader::saveDocument($this->configDirectory, 'de', 'privacy', $privacyDe, $privacyVersion);
            LegalDocumentLoader::saveDocument($this->configDirectory, 'en', 'privacy', $privacyEn, $privacyVersion);
            LegalDocumentLoader::saveDocument($this->configDirectory, 'de', 'imprint', $imprintDe);
            LegalDocumentLoader::saveDocument($this->configDirectory, 'en', 'imprint', $imprintEn);
        } catch (ConfigurationException $exception) {
            @unlink($this->configDirectory . '/' . $pending);
            throw $exception;
        } catch (\Throwable) {
            @unlink($this->configDirectory . '/' . $pending);
            throw new ConfigurationException('configuration_write');
        }

        if (!@rename($this->configDirectory . '/' . $pending, $this->configDirectory . '/runtime.php')) {
            @unlink($this->configDirectory . '/' . $pending);
            throw new ConfigurationException('configuration_write');
        }
    }

    /**
     * @throws ConfigurationException
     */
    public function update(int $actorUserId, string $idleDays, string $absoluteDays, string $fromAddress, string $fromName, ?string $cleanupRetentionDays = null): void
    {
        if (!$this->access->isOperator($actorUserId)) {
            throw new ConfigurationException('not_operator');
        }

        $idleSeconds = $this->daysToSeconds($idleDays, 'idle_days');
        $absoluteSeconds = $this->daysToSeconds($absoluteDays, 'absolute_days');
        if ($idleSeconds > $absoluteSeconds) {
            throw new ConfigurationException('idle_exceeds_absolute');
        }
        $fromAddress = trim($fromAddress);
        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw new ConfigurationException('mail_address');
        }
        $fromName = trim($fromName);
        if ($fromName === '' || str_contains($fromName, "\r") || str_contains($fromName, "\n") || str_contains($fromName, "\0")) {
            throw new ConfigurationException('mail_name');
        }
        $retentionDays = $cleanupRetentionDays === null ? null : $this->parseRetentionDays($cleanupRetentionDays);

        try {
            $store = new ProtectedFileStore($this->configDirectory);
            $source = $store->read('runtime.php');
        } catch (StorageException) {
            throw new ConfigurationException('configuration_read');
        }

        $updated = $source;
        $updated = $this->replaceScalar($updated, 'idle_timeout_seconds', (string) $idleSeconds);
        $updated = $this->replaceScalar($updated, 'absolute_timeout_seconds', (string) $absoluteSeconds);
        $updated = $this->replaceScalar($updated, 'from_address', var_export($fromAddress, true));
        $updated = $this->replaceScalar($updated, 'from_name', var_export($fromName, true));
        if ($retentionDays !== null) {
            $updated = $this->upsertLimitScalar($updated, 'cleanup_retention_days', (string) $retentionDays);
        }

        $pending = 'runtime.php.pending.' . bin2hex(random_bytes(8)) . '.php';
        try {
            $store->write($pending, $updated);
            if (!@chmod($this->configDirectory . '/' . $pending, 0600)) {
                throw new ConfigurationException('configuration_write');
            }
            // Validate the exact bytes that would go live before the rename.
            $values = $this->parser->parse($updated);
            $this->loader->fromArray($values);
        } catch (ConfigurationException $exception) {
            @unlink($this->configDirectory . '/' . $pending);
            throw $exception;
        } catch (\Throwable) {
            @unlink($this->configDirectory . '/' . $pending);
            throw new ConfigurationException('configuration_write');
        }

        if (!@rename($this->configDirectory . '/' . $pending, $this->configDirectory . '/runtime.php')) {
            @unlink($this->configDirectory . '/' . $pending);
            throw new ConfigurationException('configuration_write');
        }
    }

    /**
     * @throws ConfigurationException
     */
    private function daysToSeconds(string $days, string $reason): int
    {
        if (!is_numeric($days) || !is_finite((float) $days)) {
            throw new ConfigurationException($reason);
        }
        $floatSeconds = (float) $days * self::SECONDS_PER_DAY;
        $maximumTimeoutSeconds = (new \DateTimeImmutable('9999-12-31T23:59:59Z'))->getTimestamp() - time();
        if (!is_finite($floatSeconds) || $floatSeconds < 0.5 || $floatSeconds > $maximumTimeoutSeconds) {
            throw new ConfigurationException($reason);
        }
        $seconds = (int) round($floatSeconds);
        if ($seconds < 1 || $seconds > $maximumTimeoutSeconds) {
            throw new ConfigurationException($reason);
        }

        return $seconds;
    }

    /**
     * @throws ConfigurationException
     */
    private function parseRetentionDays(string $value): int
    {
        $trimmed = trim($value);
        if (preg_match('/\A[0-9]{1,4}\z/D', $trimmed) !== 1) {
            throw new ConfigurationException('cleanup_retention_days');
        }
        $days = (int) $trimmed;
        if ($days < 0 || $days > 3650) {
            throw new ConfigurationException('cleanup_retention_days');
        }
        return $days;
    }

    /**
     * @throws ConfigurationException
     */
    private function upsertLimitScalar(string $source, string $key, string $replacement): string
    {
        $needle = "'" . $key . "'";
        if (strpos($source, $needle) !== false) {
            return $this->replaceScalar($source, $key, $replacement);
        }
        $limitsPos = strpos($source, "'limits'");
        if ($limitsPos === false || strpos($source, "'limits'", $limitsPos + 8) !== false) {
            throw new ConfigurationException('configuration_format');
        }
        $index = $limitsPos + 8;
        while ($index < strlen($source) && ctype_space($source[$index])) {
            ++$index;
        }
        if (substr($source, $index, 2) !== '=>') {
            throw new ConfigurationException('configuration_format');
        }
        $index += 2;
        while ($index < strlen($source) && ctype_space($source[$index])) {
            ++$index;
        }
        if (($source[$index] ?? '') !== '[') {
            throw new ConfigurationException('configuration_format');
        }
        return substr($source, 0, $index + 1) . "\n        '" . $key . "' => " . $replacement . ',' . substr($source, $index + 1);
    }

    /**
     * Replaces exactly one scalar assignment `'key' => <literal>`. The
     * surrounding formatting, comments and every other key stay untouched.
     *
     * @throws ConfigurationException
     */
    private function replaceScalar(string $source, string $key, string $replacement): string
    {
        $needle = "'" . $key . "'";
        $start = strpos($source, $needle);
        if ($start === false || strpos($source, $needle, $start + strlen($needle)) !== false) {
            throw new ConfigurationException('configuration_format');
        }
        $index = $start + strlen($needle);
        while ($index < strlen($source) && ctype_space($source[$index])) {
            ++$index;
        }
        if (substr($source, $index, 2) !== '=>') {
            throw new ConfigurationException('configuration_format');
        }
        $index += 2;
        while ($index < strlen($source) && ctype_space($source[$index])) {
            ++$index;
        }
        $valueStart = $index;
        if ($index < strlen($source) && $source[$index] === "'") {
            ++$index;
            while ($index < strlen($source)) {
                if ($source[$index] === '\\') {
                    $index += 2;
                    continue;
                }
                if ($source[$index] === "'") {
                    ++$index;
                    break;
                }
                ++$index;
            }
        } else {
            // Compact phpLiteral output puts the closing bracket on the same
            // line as the last scalar ('key' => 2592000],); stop at ']' and
            // ';' too, or the replacement would swallow the bracket.
            while ($index < strlen($source) && !ctype_space($source[$index]) && $source[$index] !== ',' && $source[$index] !== ']' && $source[$index] !== ';') {
                ++$index;
            }
        }

        return substr($source, 0, $valueStart) . $replacement . substr($source, $index);
    }
}
