<?php

declare(strict_types=1);

namespace TrackingPlatform\ApnData;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Shared\Json\CanonicalJson;
use TrackingPlatform\Shared\Json\CanonicalJsonException;

final class GtapParser
{
    // GTAP v1 is the existing native 18-text/25-int32 row layout.
    private const TEXT = ['name', 'numeric', 'mcc', 'mnc', 'apn', 'user', 'server', 'password', 'proxy', 'port', 'mmsproxy', 'mmsport', 'mmsc', 'type', 'protocol', 'roaming_protocol', 'mvno_type', 'mvno_match_data'];
    private const INTEGER = ['_id', 'carrier_id', 'authtype', 'carrier_enabled', 'bearer', 'bearer_bitmask', 'network_type_bitmask', 'lingering_network_type_bitmask', 'profile_id', 'modem_cognitive', 'max_conns', 'wait_time', 'max_conns_time', 'mtu', 'mtu_v4', 'mtu_v6', 'edited', 'user_visible', 'user_editable', 'owned_by', 'apn_set_id', 'skip_464xlat', 'always_on', 'infrastructure_bitmask', 'esim_bootstrap_provisioning'];

    // Catalogs can contain packages for different firmware logic/schema pairs.
    // A device/target caller may additionally require an exact pair.
    public function parse(string $bytes, ?string $expectedLogic = null, ?int $expectedSchema = null): GtapPackage
    {
        if (strlen($bytes) < 16) {
            throw new ApnDataException('apn_package_transport');
        }
        if (substr($bytes, 0, 8) !== "GTAP\1\0\0\0") {
            throw new ApnDataException('apn_package_header');
        }
        $manifestSize = $this->uint32($bytes, 8);
        $payloadSize = $this->uint32($bytes, 12);
        if ($manifestSize < 2 || $manifestSize > 4096) {
            throw new ApnDataException('apn_package_manifest');
        }
        if ($payloadSize === 0 || strlen($bytes) !== 16 + $manifestSize + $payloadSize + 32) {
            throw new ApnDataException('apn_package_size');
        }
        $manifestJson = substr($bytes, 16, $manifestSize);
        try {
            // Match the native manifest depth and reject duplicate keys at all levels.
            json_decode($manifestJson, false, 16, JSON_THROW_ON_ERROR);
            $manifest = (new CanonicalJson(true))->decode($manifestJson);
        } catch (\JsonException|CanonicalJsonException) {
            throw new ApnDataException('apn_package_manifest');
        }
        $manifest = $this->fields($manifest, ['format_version', 'data_format', 'license', 'logic_sha256', 'provider_schema', 'carrier_version', 'apn_version', 'apn_xml_sha256', 'provider_config_sha256', 'carrier_sha256', 'apn_dataset_sha256', 'payload_sha256', 'payload_size', 'counts', 'sources']);
        $versions = [];
        foreach (['format_version', 'provider_schema', 'carrier_version', 'apn_version', 'payload_size'] as $key) {
            $versions[$key] = $this->unsigned($manifest[$key]);
        }
        if ($manifest['format_version'] !== 1 || $manifest['payload_size'] !== $payloadSize || $manifest['data_format'] !== 'aosp-provider-v1' || $manifest['license'] !== 'Apache-2.0') {
            throw new ApnDataException('apn_package_manifest');
        }
        foreach (['logic_sha256', 'apn_xml_sha256', 'provider_config_sha256', 'carrier_sha256', 'apn_dataset_sha256', 'payload_sha256'] as $key) {
            if (!is_string($manifest[$key]) || preg_match('/\A[a-f0-9]{64}\z/D', $manifest[$key]) !== 1) {
                throw new ApnDataException('apn_package_manifest');
            }
        }
        if (($expectedLogic !== null && $manifest['logic_sha256'] !== $expectedLogic) || ($expectedSchema !== null && $manifest['provider_schema'] !== $expectedSchema)) {
            throw new ApnDataException('apn_package_incompatible');
        }
        $counts = [];
        foreach ($this->fields($manifest['counts'], ['carrier_rows', 'apn_rows', 'mcc_rows', 'mnc_exceptions', 'string_bytes', 'apn_bytes']) as $key => $value) {
            $counts[$key] = $this->unsigned($value);
        }
        $this->sources($manifest['sources'], [$manifest['apn_xml_sha256'], $manifest['provider_config_sha256'], $manifest['carrier_sha256']]);
        $lengths = [$counts['string_bytes'], $counts['carrier_rows'] * 48, ($counts['apn_rows'] + 1) * 4, $counts['apn_bytes'], $counts['mcc_rows'] * 3, $counts['mnc_exceptions'] * 4];
        if (array_sum($lengths) !== $payloadSize) {
            throw new ApnDataException('apn_package_layout');
        }
        $start = 16 + $manifestSize;
        $payloadHash = hash_init('sha256');
        $containerHash = hash_init('sha256');
        hash_update($containerHash, substr($bytes, 0, $start));
        for ($at = 0; $at < $payloadSize; $at += 1024) {
            $chunk = substr($bytes, $start + $at, min(1024, $payloadSize - $at));
            hash_update($payloadHash, $chunk);
            hash_update($containerHash, $chunk);
        }
        if (!hash_equals($manifest['payload_sha256'], hash_final($payloadHash))) {
            throw new ApnDataException('apn_package_hash_mismatch');
        }
        if (!hash_equals(substr($bytes, -32), hash_final($containerHash, true))) {
            throw new ApnDataException('apn_package_container_hash_mismatch');
        }
        $bounds = [$start];
        foreach ($lengths as $length) {
            $bounds[] = $bounds[count($bounds) - 1] + $length;
        }
        $pool = substr($bytes, $start, $counts['string_bytes']);
        if (($pool !== '' && !str_ends_with($pool, "\0")) || preg_match('//u', $pool) !== 1) {
            throw new ApnDataException('apn_package_layout');
        }
        for ($row = 0; $row < $counts['carrier_rows']; ++$row) {
            for ($column = 2; $column < 12; ++$column) {
                $this->text($pool, $this->uint32($bytes, $bounds[1] + $row * 48 + $column * 4));
            }
        }
        if ($this->uint32($bytes, $bounds[2]) !== 0 || $this->uint32($bytes, $bounds[2] + $counts['apn_rows'] * 4) !== $counts['apn_bytes']) {
            throw new ApnDataException('apn_package_layout');
        }
        for ($at = $bounds[4]; $at < $bounds[5]; $at += 3) {
            $mcc = ord($bytes[$at]) | (ord($bytes[$at + 1]) << 8);
            if ($mcc > 999 || !in_array(ord($bytes[$at + 2]), [2, 3], true)) {
                throw new ApnDataException('apn_package_layout');
            }
        }
        for ($at = $bounds[5]; $at < $bounds[6]; $at += 4) {
            $value = $this->text($pool, $this->uint32($bytes, $at));
            if ($value === null || preg_match('/\A[0-9]{6}\z/D', $value) !== 1) {
                throw new ApnDataException('apn_package_layout');
            }
        }
        $fingerprint = hash_init('sha256');
        hash_update($fingerprint, '{"external_xml_sha256":' . $this->quoted($manifest['apn_xml_sha256']) . ',"provider_config_sha256":' . $this->quoted($manifest['provider_config_sha256']) . ',"rows":[');
        $names = array_merge(self::TEXT, self::INTEGER);
        $sorted = $names;
        sort($sorted, SORT_STRING);
        for ($row = 0; $row < $counts['apn_rows']; ++$row) {
            $begin = $this->uint32($bytes, $bounds[2] + $row * 4);
            $end = $this->uint32($bytes, $bounds[2] + ($row + 1) * 4);
            if ($begin > $end || $end > $counts['apn_bytes']) {
                throw new ApnDataException('apn_package_layout');
            }
            $values = $this->row($bytes, $bounds[3] + $begin, $bounds[3] + $end, $pool);
            $fields = array_combine($names, $values);
            hash_update($fingerprint, $row === 0 ? '{' : ',{');
            foreach ($sorted as $column => $name) {
                $value = $fields[$name];
                hash_update($fingerprint, ($column === 0 ? '' : ',') . '"' . $name . '":' . (is_string($value) ? $this->quoted($value) : ($value === null ? 'null' : (string) $value)));
            }
            hash_update($fingerprint, '}');
        }
        hash_update($fingerprint, '],"schema":' . $versions['provider_schema'] . '}');
        $datasetHash = hash_final($fingerprint);
        if (!hash_equals($manifest['apn_dataset_sha256'], $datasetHash)) {
            throw new ApnDataException('apn_package_fingerprint_mismatch');
        }
        return new GtapPackage($bytes, $manifestJson, $manifest['logic_sha256'], $versions['provider_schema'], $versions['apn_version'], $versions['carrier_version'], $datasetHash, hash('sha256', $bytes), $manifest['payload_sha256'], $payloadSize, $counts['apn_rows'], $counts['carrier_rows']);
    }

    /**
     * @param list<string> $names
     * @return array<string, mixed>
     */
    private function fields(mixed $value, array $names): array
    {
        if (!$value instanceof \stdClass) {
            throw new ApnDataException('apn_package_manifest');
        }
        $fields = [];
        foreach (get_object_vars($value) as $key => $item) {
            if (!is_string($key)) {
                throw new ApnDataException('apn_package_manifest');
            }
            $fields[$key] = $item;
        }
        $keys = array_keys($fields);
        sort($keys, SORT_STRING);
        sort($names, SORT_STRING);
        if ($keys !== $names) {
            throw new ApnDataException('apn_package_manifest');
        }
        return $fields;
    }

    /** @return int<0, 4294967295> */
    private function unsigned(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > 4294967295) {
            throw new ApnDataException('apn_package_manifest');
        }
        return $value;
    }

    private function uint32(string $bytes, int $offset): int
    {
        if ($offset < 0 || $offset > strlen($bytes) - 4) {
            throw new ApnDataException('apn_package_layout');
        }
        return ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8) | (ord($bytes[$offset + 2]) << 16) | (ord($bytes[$offset + 3]) << 24);
    }

    /** @param list<string> $hashes */
    private function sources(mixed $value, array $hashes): void
    {
        if (!is_array($value) || count($value) !== 3) {
            throw new ApnDataException('apn_package_manifest');
        }
        $paths = ['data/apns-full-conf.xml', 'data/provider-config.xml', 'data/carrier_list.textpb'];
        $seen = [];
        foreach ($value as $item) {
            $source = $this->fields($item, ['local_path', 'source_url', 'revision', 'bytes', 'sha256']);
            $this->unsigned($source['bytes']);
            $index = array_search($source['local_path'], $paths, true);
            if ($index === false || isset($seen[$index]) || $source['sha256'] !== $hashes[$index] || !is_string($source['revision']) || preg_match('/\A[a-f0-9]{40}\z/D', $source['revision']) !== 1 || !is_string($source['source_url']) || (!str_starts_with($source['source_url'], 'https://') && !str_starts_with($source['source_url'], 'http://')) || strlen($source['source_url']) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $source['source_url']) === 1) {
                throw new ApnDataException('apn_package_manifest');
            }
            $seen[$index] = true;
        }
    }

    private function text(string $pool, int $offset): ?string
    {
        if ($offset === 4294967295) {
            return null;
        }
        if ($offset >= strlen($pool) || ($offset !== 0 && $pool[$offset - 1] !== "\0")) {
            throw new ApnDataException('apn_package_layout');
        }
        $end = strpos($pool, "\0", $offset);
        if ($end === false) {
            throw new ApnDataException('apn_package_layout');
        }
        return substr($pool, $offset, $end - $offset);
    }

    /** @return list<string|int|null> */
    private function row(string $bytes, int $at, int $end, string $pool): array
    {
        $values = [];
        for ($field = 0; $field < 43; ++$field) {
            $value = 0;
            for ($shift = 0; ; $shift += 7) {
                if ($at === $end || $shift >= 35) {
                    throw new ApnDataException('apn_package_layout');
                }
                $byte = ord($bytes[$at++]);
                if (($shift === 28 && $byte > 15) || ($shift > 0 && $byte === 0)) {
                    throw new ApnDataException('apn_package_layout');
                }
                $value |= ($byte & 127) << $shift;
                if (($byte & 128) === 0) {
                    break;
                }
            }
            if ($field < 18) {
                $values[] = $this->text($pool, $value === 0 ? 4294967295 : $value - 1);
            } else {
                $half = intdiv($value, 2);
                $values[] = ($value & 1) !== 0 ? -$half - 1 : $half;
            }
        }
        if ($at !== $end) {
            throw new ApnDataException('apn_package_layout');
        }
        return $values;
    }

    private function quoted(string $value): string
    {
        // Python ensure_ascii escapes DEL; PHP JSON leaves it unescaped.
        return str_replace("\x7f", '\\u007f', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
